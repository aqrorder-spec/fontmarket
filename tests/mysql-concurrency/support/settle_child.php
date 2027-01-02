#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * MySQL 8.4 concurrency child worker (session-19, F-10) — test
 * infrastructure ONLY (never shipped, never registered in module
 * bindings). One standalone CI4-booted PHP PROCESS per worker, its OWN
 * MySQL connection, driving the REAL application commands
 * (ReconcilePayments / ProcessWebhook / SettlePaymentSucceeded) over the
 * REAL migrated MySQL schema — genuine independent-process concurrency
 * evidence, never a mock.
 *
 * Usage (single JSON arg, all fields optional per mode):
 *   php settle_child.php reconcile  '{"reference":"...","providerTxnId":"...","amountMinor":4500,"currency":"USD"}'
 *   php settle_child.php webhook    '{"providerEventId":"...","providerTxnId":"...","eventKind":"payment_succeeded","orderReference":"FM-...","amountMinor":4500,"currency":"USD",
 *                                    "findHoldMarker":"/tmp/...","findHoldMs":1200,"markHoldMarker":"/tmp/...","markHoldMs":5000}'
 *   php settle_child.php settle     '{"attemptId":9,"providerTxnId":"...","providerEventId":"...","holdMarker":"/tmp/...","holdMs":900}'
 *
 * Output: ONE JSON line on stdout — the outcome the parent asserts on.
 * Timing knobs (markers/holds) are the deterministic race coordinators:
 *   findHoldMarker — the intake find deliberately returns its STALE null
 *     after touching the marker + sleeping, so a concurrently inserted
 *     row forces the duplicate-key branch in ProcessWebhook::handle();
 *   markHoldMarker — markProcessed (inside the settlement transaction,
 *     under the attempt-row lock) touches the marker + sleeps BEFORE
 *     delegating: the worker observably HOLDS the lock mid-settlement;
 *   settle holdMarker — the direct settlement's in-transaction callback
 *     touches the marker + sleeps, holding the attempt-row lock.
 *
 * Boot: the spark path's sequence (Paths + Boot.php + composer autoload
 * + DotEnv) then Boot::bootConsole() with CI_ENVIRONMENT=development,
 * so the default DB group resolves from the environment (the CI job's
 * .env / FONTMARKET_MYSQL_*); MysqlLane::repoint() pins it explicitly.
 */

use CodeIgniter\Boot;
use Config\Paths;
use Modules\Identity\Config\Services as IdentityServices;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;
use Modules\Payment\Application\Commands\ProcessWebhook;
use Modules\Payment\Application\Commands\ReconcilePayments;
use Modules\Payment\Application\Commands\SettlePaymentSucceeded;
use Modules\Payment\Domain\Contracts\Gateway\IncomingWebhook;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayResult;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResult;
use Modules\Payment\Domain\Contracts\Gateway\VerifiedPaymentEvent;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Contracts\PaymentWebhookEventRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentWebhookEvent;
use Modules\Payment\Infrastructure\DatabaseProvider;
use Modules\Payment\Infrastructure\OrderSeamProvider;
use Tests\Support\Mysql\MysqlLane;

error_reporting(E_ALL);
ini_set('display_errors', '1');

$repoRoot = dirname(__DIR__, 3); // tests/mysql-concurrency/support -> repo root

if (str_starts_with(PHP_SAPI, 'cgi')) {
    exit("settle_child.php requires php-cli.\n");
}

define('FCPATH', $repoRoot . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR);
chdir($repoRoot);

require $repoRoot . '/app/Config/Paths.php';
$paths = new Paths();
require $paths->systemDirectory . '/Boot.php';
require $repoRoot . '/vendor/autoload.php';

(new CodeIgniter\Config\DotEnv($repoRoot))->load();

// Development env (never 'testing'): the default group must build from
// the repointed MySQL settings, not the SQLite test alias.
if (! defined('ENVIRONMENT')) {
    define('ENVIRONMENT', $_ENV['CI_ENVIRONMENT'] ?? 'development');
}

Boot::bootConsole($paths);

// The module service registries fire at pre_system in the web/spark
// entries; bootConsole does not run the kernel loop, so the Payment/
// Order seams the settlement drives must be registered explicitly
// (same registrar the kernel's pre_system uses).
\Config\Services::registerModules();

MysqlLane::repoint();

// ----------------------------------------------------------------------
// Doubles (scripted gateway + optionally-holding webhook-events repo)
// ----------------------------------------------------------------------

/**
 * Scripted gateway: statusFor answers one canned status (reconcile mode);
 * verifyWebhook answers one canned verified event (webhook mode); the
 * unused operations throw (wrong-command reach = test bug).
 */
final class ChildScriptedGateway implements PaymentGatewayInterface
{
    /** P1-RF-02: the refund operation request the child actually sent. */
    public ?RefundGatewayRequest $lastRefundRequest = null;

    /** P1-RF-02: scripted refund-resource answer (webhook mode fallback). */
    public ?RefundGatewayResource $refundResource = null;

    /** P1-RF-02 follow-up: scripted transport FAILURE of the refund POST (the lost-response posture). */
    public bool $failRefundCall = false;

    /** P1-RF-02: hold INSIDE the scripted provider refund call (marker + ms). */
    public ?string $refundHoldMarker = null;

    /** P1-RF-02: hold duration inside the provider call. */
    public int $refundHoldMs = 0;

    public function __construct(
        private readonly string $providerId,
        private readonly ?PaymentGatewayStatus $status,
        private readonly ?VerifiedPaymentEvent $event,
        private readonly ?RefundGatewayResult $refundResult = null,
    ) {
    }

    public function provider(): string
    {
        return $this->providerId;
    }

    public function statusFor(string $providerReference): ?PaymentGatewayStatus
    {
        return $this->status;
    }

    public function capture(string $providerReference, string $idempotencyKey): PaymentGatewayStatus
    {
        // PAY-005 (wave 4): the interface gained capture(); the concurrency
        // child only settles scripted webhook/status deliveries — a capture
        // call reaching this gateway is a lane bug, never a verdict.
        throw new LogicException('settle_child.php never captures.');
    }

    public function verifyWebhook(IncomingWebhook $webhook): VerifiedPaymentEvent
    {
        if ($this->event === null) {
            throw new LogicException('webhook mode requires a scripted event.');
        }

        return $this->event;
    }

    public function createPayment(PaymentGatewayRequest $request): PaymentGatewayResult
    {
        throw new LogicException('settle_child.php never initiates payments.');
    }

    public function refund(RefundGatewayRequest $request): RefundGatewayResult
    {
        // F-04 (financial P0 wave): the refund mode's scripted provider
        // verdict; every other mode never reaches a refund call. P1-RF-02:
        // the request is JOURNALED so the parent can assert the operation
        // identity (refundRef + providerRequestId) the command carried,
        // and an optional HOLD keeps the child observably mid-provider-call
        // (reservation committed, settle not yet run) for the
        // webhook-before-response races.
        $this->lastRefundRequest = $request;

        if ($this->failRefundCall) {
            // The R6 posture: the provider-side movement may or may not
            // exist — the RESPONSE is lost. Fail-closed ambiguity.
            throw GatewayUnavailable::forFailure('fake', 'refund response lost in transit (scripted)');
        }

        if ($this->refundHoldMarker !== null) {
            touch($this->refundHoldMarker);
            usleep($this->refundHoldMs * 1000);
        }

        return $this->refundResult
            ?? throw new LogicException('settle_child.php has no scripted refund result.');
    }

    public function refundResource(string $providerRefundId): ?RefundGatewayResource
    {
        return $this->refundResource;
    }
}

/**
 * Optional-hold webhook event repository: wraps the REAL repository and
 * coordinates the deterministic races (marker + sleep) while counting
 * duplicate-key insert attempts for the parent's assertions.
 */
final class HoldingWebhookEventRepository implements PaymentWebhookEventRepositoryInterface
{
    public int $intakeDuplicateKeys = 0;

    public function __construct(
        private readonly PaymentWebhookEventRepositoryInterface $inner,
        private readonly ?string $findHoldMarker,
        private readonly int $findHoldMs,
        private readonly ?string $markHoldMarker,
        private readonly int $markHoldMs,
    ) {
    }

    public function insert(PaymentWebhookEvent $event): int
    {
        try {
            return $this->inner->insert($event);
        } catch (Throwable $failure) {
            $this->intakeDuplicateKeys++;

            throw $failure;
        }
    }

    public function find(int $webhookEventId): ?PaymentWebhookEvent
    {
        return $this->inner->find($webhookEventId);
    }

    public function findByProviderEventId(string $provider, string $providerEventId): ?PaymentWebhookEvent
    {
        $row = $this->inner->findByProviderEventId($provider, $providerEventId);

        // Deterministic intake race: return the STALE (pre-insert) null
        // after announcing + holding, so a concurrently inserted row
        // forces the duplicate-key branch in ProcessWebhook::handle().
        if ($row === null && $this->findHoldMarker !== null) {
            touch($this->findHoldMarker);
            usleep($this->findHoldMs * 1000);
        }

        return $row;
    }

    public function markProcessed(int $webhookEventId, string $processedAt): void
    {
        // Deterministic lock-hold: markProcessed runs INSIDE the
        // settlement transaction (under the attempt-row lock) —
        // announcing + holding here keeps the worker observably
        // mid-settlement for the parent to race or kill.
        if ($this->markHoldMarker !== null) {
            touch($this->markHoldMarker);
            usleep($this->markHoldMs * 1000);
        }

        $this->inner->markProcessed($webhookEventId, $processedAt);
    }

    public function lockForUpdate(int $webhookEventId): ?PaymentWebhookEvent
    {
        // Wave-3 interface seam (PAY-006): the webhook-row lock. The
        // settlement lane stamps processed_at through the settle()
        // callback (markProcessed holds), so this wrapper delegates the
        // lock straight through — the child's webhook lane never wraps a
        // webhook-effect lock-hold (the failed/refund lanes do not run
        // in this suite).
        return $this->inner->lockForUpdate($webhookEventId);
    }
}

// ----------------------------------------------------------------------
// Run the requested mode; print ONE JSON line.
// ----------------------------------------------------------------------

$mode = (string) ($argv[1] ?? '');
$args = json_decode((string) ($argv[2] ?? '{}'), true) ?: [];

/** @param array<string, mixed> $payload */
function emit(array $payload, int $exitCode): never
{
    echo json_encode($payload, JSON_UNESCAPED_SLASHES) . "\n";
    exit($exitCode);
}

try {
    match ($mode) {
        'reconcile' => (static function () use ($args): void {
            $status = new PaymentGatewayStatus(
                providerTxnId: (string) ($args['providerTxnId'] ?? 'CAPTURE-CHILD'),
                status: 'succeeded',
                amountMinor: (int) ($args['amountMinor'] ?? 0),
                currency: (string) ($args['currency'] ?? 'USD'),
            );

            $gateway    = new ChildScriptedGateway('fake', $status, null);
            $reconcile = new ReconcilePayments(
                $gateway,
                DatabaseProvider::settlePaymentSucceeded(),
                DatabaseProvider::paymentAttemptRepository(),
                DatabaseProvider::paymentTransactionRepository(),
                service('auditWriter'),
                service('clock'),
            );

            $result = $reconcile->reconcile();

            emit([
                'ok'             => true,
                'mode'           => 'reconcile',
                'scanned'        => $result->scanned,
                'committed'      => $result->committed,
                'alreadySettled' => $result->alreadySettled,
                'unresolved'     => $result->unresolved,
                'failed'         => $result->failed,
            ], 0);
        })(),
        'webhook' => (static function () use ($args): void {
            // P1-RF-02 (financial P1 follow-up, Batch B): the refund
            // identity rides the scripted event explicitly — providerRefundId
            // (movement), providerCaptureId (original capture), customId
            // (the marketplace refundRef) — plus the optional scripted
            // refund-resource answer for the missing-custom_id fallback.
            $customId = isset($args['refundRef']) && $args['refundRef'] !== '' ? (string) $args['refundRef'] : null;
            $captureId = isset($args['providerCaptureId']) && $args['providerCaptureId'] !== '' ? (string) $args['providerCaptureId'] : null;
            $refundMovement = isset($args['providerRefundId']) && $args['providerRefundId'] !== '' ? (string) $args['providerRefundId'] : null;

            $event = new VerifiedPaymentEvent(
                providerEventId: (string) ($args['providerEventId'] ?? ''),
                providerTxnId: (string) ($args['providerTxnId'] ?? ''),
                eventKind: (string) ($args['eventKind'] ?? 'payment_succeeded'),
                amountMinor: (int) ($args['amountMinor'] ?? 0),
                currency: (string) ($args['currency'] ?? 'USD'),
                orderReference: (string) ($args['orderReference'] ?? ''),
                rawRedactedPayload: '{"child":"webhook"}',
                providerRefundId: $refundMovement,
                providerCaptureId: $captureId,
                customId: $customId,
            );

            $gateway = new ChildScriptedGateway('fake', null, $event);

            if (isset($args['resourceCustomId'])) {
                $gateway->refundResource = new RefundGatewayResource(
                    refundId: (string) ($args['providerRefundId'] ?? ''),
                    customId: (string) $args['resourceCustomId'] !== '' ? (string) $args['resourceCustomId'] : null,
                    captureId: $captureId,
                    amountMinor: (int) ($args['amountMinor'] ?? 0),
                    currency: (string) ($args['currency'] ?? 'USD'),
                    status: 'processed',
                    rawStatus: 'COMPLETED',
                );
            }

            $webhookEvents = new HoldingWebhookEventRepository(
                DatabaseProvider::paymentWebhookEventRepository(),
                isset($args['findHoldMarker']) ? (string) $args['findHoldMarker'] : null,
                (int) ($args['findHoldMs'] ?? 0),
                isset($args['markHoldMarker']) ? (string) $args['markHoldMarker'] : null,
                (int) ($args['markHoldMs'] ?? 0),
            );

            $processWebhook = new ProcessWebhook(
                $gateway,
                DatabaseProvider::settlePaymentSucceeded(),
                OrderSeamProvider::orderSnapshotQuery(),
                OrderSeamProvider::orderStatusMutation(),
                DatabaseProvider::paymentAttemptRepository(),
                DatabaseProvider::paymentTransactionRepository(),
                $webhookEvents,
                DatabaseProvider::refundRepository(),
                new \Modules\Payment\Application\Commands\FinalizeRefundOperation(
                    DatabaseProvider::paymentTransactionRepository(),
                    $webhookEvents,
                    DatabaseProvider::refundRepository(),
                    DatabaseProvider::refundRecoveryCaseRepository(),
                    OrderSeamProvider::orderStatusMutation(),
                    service('outbox'),
                    service('auditWriter'),
                    service('clock'),
                ),
                service('outbox'),
                service('auditWriter'),
                service('clock'),
            );

            $outcome = $processWebhook->handle('fake', [], '{}');

            emit([
                'ok'                 => true,
                'mode'               => 'webhook',
                'processed'          => $outcome->processed,
                'duplicate'          => $outcome->duplicate,
                'intakeDuplicateKeys' => $webhookEvents->intakeDuplicateKeys,
            ], 0);
        })(),
        'payout-request' => (static function () use ($args): void {
            // F-05 (financial P0 wave): the REAL payout request command on
            // this child's own MySQL connection — the serialized
            // availability boundary is what the parent races two of
            // these against one (creator, currency) pair.
            $creatorId = (int) ($args['creatorId'] ?? 0);
            $actor     = new \Common\Authorization\ActorContext(
                $creatorId,
                'child-' . $creatorId . '@concurrency.test',
                ['creator'],
                ['finance.payouts.request'],
                'payout-child-' . uniqid('', true),
            );

            $request = \Modules\Finance\Infrastructure\DatabaseProvider::requestPayout();

            try {
                $view = $request->handle(
                    $actor,
                    $creatorId,
                    (int) ($args['amountMinor'] ?? 0),
                    (string) ($args['currency'] ?? 'USD'),
                    'concurrency child',
                );

                emit([
                    'ok'         => true,
                    'mode'       => 'payout-request',
                    'status'     => $view->status,
                    'payoutRef'  => $view->payoutRef,
                    'amount'     => $view->amountMinor,
                ], 0);
            } catch (\Modules\Finance\Domain\Exceptions\PayoutExceedsPayable $refused) {
                emit([
                    'ok'     => true,
                    'mode'   => 'payout-request',
                    'status' => 'refused',
                    'reason' => $refused->getMessage(),
                ], 0);
            } catch (Throwable $payoutFailure) {
                emit([
                    'ok'     => false,
                    'mode'   => 'payout-request',
                    'status' => 'error',
                    'error'  => $payoutFailure->getMessage(),
                    'class'  => $payoutFailure::class,
                ], 1);
            }
        })(),
        'refund' => (static function () use ($args): void {
            // F-04 (financial P0 wave): the REAL manual refund command
            // driven on this child's own MySQL connection — the
            // serialized reservation boundary is the thing the parent
            // races two of these against.
            //
            // F-06 (run 51428563098 feedback): actorId is REQUIRED. The
            // lane used to default it to 9 — no users row 9 exists, so
            // the refunds.actor_id FK failed INSIDE the open
            // AtomicTransaction where CI4 only flags transStatus
            // (silent) — every refund child died as a TransactionFailure
            // on InnoDB while SQLite (FKs off) stayed green. A missing
            // actorId now fails LOUDLY here instead of silently there.
            if (! isset($args['actorId'])) {
                emit([
                    'ok'    => false,
                    'mode'  => 'refund',
                    'error' => 'refund mode requires an explicit actorId (a real users row — refunds.actor_id is FK-bound).',
                ], 2);
            }

            $gateway = new ChildScriptedGateway(
                'fake',
                null,
                null,
                new RefundGatewayResult(
                    refundId: (string) ($args['providerRefundId'] ?? ('RFK-CHILD-' . uniqid('', true))),
                    status: (string) ($args['gatewayStatus'] ?? 'processed'),
                    rawStatus: 'processed',
                ),
            );

            // P1-RF-02 (Batch B): the webhook-before-response race knob —
            // hold INSIDE the scripted provider call so the parent can
            // spawn the webhook child between the reservation commit and
            // the settle.
            $gateway->refundHoldMarker = isset($args['providerHoldMarker']) ? (string) $args['providerHoldMarker'] : null;
            $gateway->refundHoldMs = (int) ($args['providerHoldMs'] ?? 0);

            // P2-RR-07 (M-R4): the lost-response posture for the INITIAL
            // attempt — the scripted transport failure leaves the
            // reservation open with its lease CAS-released.
            if (! empty($args['failRefund'])) {
                $gateway->failRefundCall = true;
            }

            $refund = new \Modules\Payment\Application\Commands\ProcessRefund(
                OrderSeamProvider::orderSnapshotQuery(),
                $gateway,
                DatabaseProvider::paymentTransactionRepository(),
                DatabaseProvider::refundRepository(),
                new \Modules\Payment\Application\Commands\FinalizeRefundOperation(
                    DatabaseProvider::paymentTransactionRepository(),
                    DatabaseProvider::paymentWebhookEventRepository(),
                    DatabaseProvider::refundRepository(),
                    DatabaseProvider::refundRecoveryCaseRepository(),
                    OrderSeamProvider::orderStatusMutation(),
                    service('outbox'),
                    service('auditWriter'),
                    service('clock'),
                ),
                service('outbox'),
                service('auditWriter'),
                service('clock'),
            );

            try {
                $view = $refund->handle(
                    (int) ($args['actorId']),
                    (int) ($args['orderId'] ?? 0),
                    (int) ($args['amountMinor'] ?? 0),
                    (string) ($args['reason'] ?? 'concurrency child'),
                );

                emit([
                    'ok'               => true,
                    'mode'             => 'refund',
                    'status'           => $view->status,
                    'refundRef'       => $view->refundRef,
                    // P1-RF-02: the operation identity the REAL command
                    // actually carried to the provider — the parent
                    // asserts distinct keys across distinct operations.
                    'providerRequestId' => $gateway->lastRefundRequest?->providerRequestId,
                ], 0);
            } catch (\Modules\Payment\Domain\Exceptions\RefundNotPossible $refused) {
                emit([
                    'ok'       => true,
                    'mode'     => 'refund',
                    'status'   => 'refused',
                    'reason'   => $refused->getMessage(),
                ], 0);
            } catch (\Modules\Payment\Domain\Exceptions\GatewayUnavailable $unavailable) {
                emit([
                    'ok'       => false,
                    'mode'     => 'refund',
                    'status'   => 'unavailable',
                    'error'    => $unavailable->getMessage(),
                    // P2-RR-07 (M-R4): the operation identity the FAILED
                    // initial attempt actually carried — the parent asserts
                    // the retry re-derives the SAME key.
                    'providerRequestId' => $gateway->lastRefundRequest?->providerRequestId,
                    'refundRef'         => $gateway->lastRefundRequest?->refundRef,
                ], 1);
            }
        })(),
        'retry-refund' => (static function () use ($args): void {
            // P1-RF-02 follow-up (retry & recovery): the REAL same-operation
            // retry command driven on this child's own MySQL connection —
            // the lease/fenced claim, the §3.2 state table, the canonical
            // finalizer, and the manual-case lane all run for real.
            //
            // The scripted provider models PayPal's request-idempotency
            // contract EXACTLY like the fake HTTP server: the movement id
            // is DERIVED deterministically from the PayPal-Request-Id
            // operation key (same key -> the SAME movement id across ANY
            // child process — the R6 lost-response proof).
            $refundRef = (string) ($args['refundRef'] ?? '');

            if ($refundRef === '') {
                emit([
                    'ok'    => false,
                    'mode'  => 'retry-refund',
                    'error' => 'retry-refund mode requires a refundRef (the existing operation reference).',
                ], 2);
            }

            $providerRequestId = 'refund-' . $refundRef;
            $movementId = (string) ($args['providerRefundId'] ?? ('RFK-' . strtoupper(substr(sha1($providerRequestId), 0, 17))));

            $gateway = new ChildScriptedGateway(
                'fake',
                null,
                null,
                new RefundGatewayResult(
                    refundId: $movementId,
                    status: (string) ($args['gatewayStatus'] ?? 'processed'),
                    rawStatus: (string) ($args['rawStatus'] ?? 'COMPLETED'),
                ),
            );

            if (! empty($args['failRefund'])) {
                $gateway->failRefundCall = true;
            }

            if (isset($args['providerHoldMarker'])) {
                $gateway->refundHoldMarker = (string) $args['providerHoldMarker'];
                $gateway->refundHoldMs = (int) ($args['providerHoldMs'] ?? 0);
            }

            if (isset($args['resourceCustomId']) || isset($args['resourceStatus'])) {
                $gateway->refundResource = new RefundGatewayResource(
                    refundId: (string) ($args['resourceProviderRefundId'] ?? $movementId),
                    customId: (string) ($args['resourceCustomId'] ?? $refundRef),
                    captureId: (string) ($args['resourceCaptureId'] ?? 'ftxn-RX'),
                    amountMinor: (int) ($args['resourceAmount'] ?? 0),
                    currency: (string) ($args['resourceCurrency'] ?? 'USD'),
                    status: (string) ($args['resourceStatus'] ?? 'processed'),
                    rawStatus: (string) ($args['resourceRawStatus'] ?? 'COMPLETED'),
                );
            }

            $finalizer = new \Modules\Payment\Application\Commands\FinalizeRefundOperation(
                DatabaseProvider::paymentTransactionRepository(),
                DatabaseProvider::paymentWebhookEventRepository(),
                DatabaseProvider::refundRepository(),
                DatabaseProvider::refundRecoveryCaseRepository(),
                OrderSeamProvider::orderStatusMutation(),
                service('outbox'),
                service('auditWriter'),
                service('clock'),
            );

            $retry = new \Modules\Payment\Application\Commands\RetryRefundOperation(
                $gateway,
                DatabaseProvider::paymentTransactionRepository(),
                DatabaseProvider::refundRepository(),
                $finalizer,
                DatabaseProvider::refundRecoveryCaseRepository(),
                \Modules\Payment\Domain\Services\RefundRetryPolicy::forProvider((string) ($args['policy'] ?? 'paypal')),
                service('auditWriter'),
                service('clock'),
            );

            try {
                $outcome = $retry->handle($refundRef);

                emit([
                    'ok'               => true,
                    'mode'             => 'retry-refund',
                    'outcome'          => $outcome->outcome,
                    'status'           => $outcome->view?->status,
                    'refundRef'       => $outcome->view?->refundRef ?? $refundRef,
                    'reason'           => $outcome->reason,
                    // P1-RF-02: the operation identity the retry actually
                    // carried to the provider — the parent asserts the SAME
                    // derived key across attempts of one operation.
                    'providerRequestId' => $gateway->lastRefundRequest?->providerRequestId,
                ], 0);
            } catch (\Modules\Payment\Domain\Exceptions\GatewayUnavailable $unavailable) {
                emit([
                    'ok'      => false,
                    'mode'    => 'retry-refund',
                    'outcome' => 'unavailable',
                    'error'   => $unavailable->getMessage(),
                    // The operation key the attempt actually carried — the
                    // R6 proof that a lost response replays the SAME key.
                    'providerRequestId' => $gateway->lastRefundRequest?->providerRequestId,
                ], 1);
            }
        })(),
        'stale-lease-op' => (static function () use ($args): void {
            // P1-FIN-RR-01 (financial P1 remediation — lease fencing): the
            // R11 lane's stale-worker operations, driven on this child's
            // own MySQL connection through the REAL seams:
            //   op=release — RetryRefundOperation::releaseLease()'s
            //     compare-and-set repository call with a STALE token
            //     (releaseLeaseIfOwned): zero affected rows must leave
            //     the newer worker's lease + attempt metadata standing;
            //   op=anchor  — FinalizeRefundOperation::anchorUnresolved()
            //     with a STALE lease token: the fencing refusal must
            //     fire BEFORE any movement anchor, audit row, or lease
            //     mutation (typed RetryClaimStale, nothing written).
            $refundRef = (string) ($args['refundRef'] ?? '');
            $refundId  = (int) ($args['refundId'] ?? 0);
            $token     = (string) ($args['token'] ?? '');
            $op        = (string) ($args['op'] ?? 'release');

            if ($refundRef === '' || $refundId <= 0 || $token === '') {
                emit([
                    'ok'    => false,
                    'mode'  => 'stale-lease-op',
                    'error' => 'stale-lease-op requires refundRef, refundId, and token.',
                ], 2);
            }

            if ($op === 'release') {
                $released = DatabaseProvider::refundRepository()->releaseLeaseIfOwned($refundId, $token);

                emit([
                    'ok'       => true,
                    'mode'     => 'stale-lease-op',
                    'op'       => 'release',
                    'released' => $released,
                ], 0);
            }

            if ($op === 'anchor') {
                $row = DatabaseProvider::refundRepository()->findByReference($refundRef);

                if ($row === null) {
                    emit([
                        'ok'    => false,
                        'mode'  => 'stale-lease-op',
                        'error' => 'the refund row vanished before the stale anchor.',
                    ], 2);
                }

                $finalizer = new \Modules\Payment\Application\Commands\FinalizeRefundOperation(
                    DatabaseProvider::paymentTransactionRepository(),
                    DatabaseProvider::paymentWebhookEventRepository(),
                    DatabaseProvider::refundRepository(),
                    DatabaseProvider::refundRecoveryCaseRepository(),
                    OrderSeamProvider::orderStatusMutation(),
                    service('outbox'),
                    service('auditWriter'),
                    service('clock'),
                );

                try {
                    $finalizer->anchorUnresolved(new \Modules\Payment\Application\DTO\FinalizeRefund(
                        refundRef: $refundRef,
                        paymentTransactionId: (int) $row->paymentTransactionId,
                        providerRefundId: (string) ($args['movement'] ?? ''),
                        to: \Modules\Payment\Domain\Enums\RefundStatus::REQUESTED,
                        leaseToken: $token,
                        origin: 'retry',
                    ));

                    emit([
                        'ok'      => true,
                        'mode'    => 'stale-lease-op',
                        'op'      => 'anchor',
                        'refused' => false,
                    ], 0);
                } catch (\Modules\Payment\Domain\Exceptions\RetryClaimStale $stale) {
                    emit([
                        'ok'      => true,
                        'mode'    => 'stale-lease-op',
                        'op'      => 'anchor',
                        'refused' => true,
                        'reason'  => $stale->getMessage(),
                    ], 0);
                } catch (Throwable $failure) {
                    emit([
                        'ok'     => false,
                        'mode'   => 'stale-lease-op',
                        'op'     => 'anchor',
                        'status' => 'error',
                        'error'  => $failure->getMessage(),
                        'class'  => $failure::class,
                    ], 1);
                }
            }

            emit([
                'ok'    => false,
                'mode'  => 'stale-lease-op',
                'error' => sprintf('unknown op "%s" (release|anchor)', $op),
            ], 2);
        })(),
        'resolve-manual' => (static function () use ($args): void {
            // P1-FIN-RR-03 (financial P1 remediation — case lifecycle): the
            // REAL manual-resolution command on this child's own MySQL
            // connection — the lock order (payment transaction -> refund ->
            // case), the re-read-under-lock, the conditional resolve-if-open
            // CAS, and the terminal decision policy all run for real. The
            // R12 lane races two of these with conflicting decisions.
            $refundRef = (string) ($args['refundRef'] ?? '');

            if ($refundRef === '') {
                emit([
                    'ok'    => false,
                    'mode'  => 'resolve-manual',
                    'error' => 'resolve-manual requires a refundRef.',
                ], 2);
            }

            $command = new \Modules\Payment\Application\Commands\ResolveRefundManually(
                DatabaseProvider::paymentTransactionRepository(),
                DatabaseProvider::refundRepository(),
                DatabaseProvider::refundRecoveryCaseRepository(),
                new \Modules\Payment\Application\Commands\FinalizeRefundOperation(
                    DatabaseProvider::paymentTransactionRepository(),
                    DatabaseProvider::paymentWebhookEventRepository(),
                    DatabaseProvider::refundRepository(),
                    DatabaseProvider::refundRecoveryCaseRepository(),
                    OrderSeamProvider::orderStatusMutation(),
                    service('outbox'),
                    service('auditWriter'),
                    service('clock'),
                ),
                service('auditWriter'),
                service('clock'),
            );

            try {
                $view = $command->handle(
                    $refundRef,
                    (int) ($args['actorId'] ?? 0),
                    (string) ($args['decision'] ?? ''),
                    (string) ($args['evidence'] ?? ''),
                );

                emit([
                    'ok'     => true,
                    'mode'   => 'resolve-manual',
                    'status' => $view->status,
                ], 0);
            } catch (\Modules\Payment\Domain\Exceptions\RefundCorrelationMismatch $conflict) {
                emit([
                    'ok'      => true,
                    'mode'    => 'resolve-manual',
                    'status'  => 'conflict',
                    'reason'  => $conflict->getMessage(),
                ], 0);
            } catch (Throwable $failure) {
                emit([
                    'ok'     => false,
                    'mode'   => 'resolve-manual',
                    'status' => 'error',
                    'error'  => $failure->getMessage(),
                    'class'  => $failure::class,
                ], 1);
            }
        })(),
        'finance-refund' => (static function () use ($args): void {
            // P1-RF-01 (financial P1 follow-up): the REAL Finance refund
            // adjustment command on this child's own MySQL connection —
            // the cumulative allocation anchor is the serialization point
            // the parent races two of these against one couponed order.
            //
            // The driver is the same subscription contract
            // Modules\Finance\Config\Services wires for the
            // finance.refund_processed outbox event; the ONE bounded retry
            // below mirrors outbox redelivery on the cold-anchor unique
            // collision (a concurrent winner created the anchor inside
            // its own boundary — this child re-reads and books only its
            // cumulative delta).
            $refundRef   = (string) ($args['refundRef'] ?? ('RF-CHILD-' . uniqid('', true)));
            $orderId     = (int) ($args['orderId'] ?? 0);
            $amountMinor = (int) ($args['amountMinor'] ?? 0);
            $currency    = (string) ($args['currency'] ?? 'USD');

            $command = \Modules\Finance\Infrastructure\DatabaseProvider::recordRefundAdjustment();

            $attempt = static function () use ($command, $refundRef, $orderId, $amountMinor, $currency): int {
                return $command->handle($refundRef, $orderId, $amountMinor, $currency);
            };

            try {
                try {
                    $creators = $attempt();
                } catch (\RuntimeException $collision) {
                    // One redelivery retry: a transient boundary failure
                    // (the cold-anchor collision the command's own bounded
                    // retry somehow could not absorb) is re-delivered once —
                    // the same replay semantics an outbox relay provides.
                    $creators = $attempt();
                }

                emit([
                    'ok'       => true,
                    'mode'     => 'finance-refund',
                    'ref'      => $refundRef,
                    'creators' => $creators,
                ], 0);
            } catch (Throwable $failure) {
                emit([
                    'ok'     => false,
                    'mode'   => 'finance-refund',
                    'ref'    => $refundRef,
                    'status' => 'error',
                    'error'  => $failure->getMessage(),
                    'class'  => $failure::class,
                ], 1);
            }
        })(),
        'expire' => (static function () use ($args): void {
            // F-02 (financial P0 wave): the order-expiry sweep's two
            // halves in ONE child — markExpired (order row, own
            // transaction) then ExpireAttempts (attempt row, own
            // transaction) — racing a concurrent settlement on the
            // same order/attempt.
            $orderId = (int) ($args['orderId'] ?? 0);

            $expired = false;

            try {
                OrderSeamProvider::orderStatusMutation()->markExpired($orderId);
                $expired = true;
            } catch (\Common\State\InvalidTransitionException) {
                // The sweep lost the pending_payment window to a
                // concurrent settlement/payment — the guard rejects the
                // move; skip, never crash.
            }

            $attemptExpired = false;

            try {
                $attemptExpired = DatabaseProvider::expireAttempts()->expireForOrder($orderId);
            } catch (Throwable $attemptFailure) {
                emit([
                    'ok'             => false,
                    'mode'           => 'expire',
                    'error'          => $attemptFailure->getMessage(),
                    'class'          => $attemptFailure::class,
                ], 1);
            }

            emit([
                'ok'             => true,
                'mode'           => 'expire',
                'expired'        => $expired,
                'attemptExpired' => $attemptExpired,
            ], 0);
        })(),
        'settle' => (static function () use ($args): void {
            $holder = isset($args['holdMarker']) ? (string) $args['holdMarker'] : null;
            $holdMs = (int) ($args['holdMs'] ?? 0);

            $result = DatabaseProvider::settlePaymentSucceeded()->settle(
                attemptId: (int) ($args['attemptId'] ?? 0),
                providerTxnId: (string) ($args['providerTxnId'] ?? ''),
                providerEventId: $args['providerEventId'] ?? null,
                auditAction: 'payment.reconciled',
                auditContext: ['source' => 'concurrency-child'],
                withinTransaction: $holder === null
                    ? null
                    : static function () use ($holder, $holdMs): void {
                        // Observably hold the attempt-row lock mid-settlement
                        // (inside the transaction, after the effects).
                        touch($holder);
                        usleep($holdMs * 1000);
                    },
            );

            emit([
                'ok'     => true,
                'mode'   => 'settle',
                'status' => strtolower($result->status->name),
            ], 0);
        })(),
        'reset' => (static function () use ($args): void {
            $email       = (string) ($args['email'] ?? '');
            $rawToken    = (string) ($args['token'] ?? '');
            $newPassword = (string) ($args['newPassword'] ?? '');

            if ($email === '' || $rawToken === '' || $newPassword === '') {
                emit([
                    'ok'    => false,
                    'mode'  => 'reset',
                    'error' => 'email, token and newPassword are required',
                ], 1);
            }

            // FM-ST-03 (storefront re-audit 2026-12-26): the REAL ResetPassword
            // command — its serialized claim+change+sweep transaction runs on
            // THIS process's own MySQL connection; no doubles.
            $changed = IdentityServices::resetPassword()->handle($email, $rawToken, $newPassword);

            emit([
                'ok'      => true,
                'mode'    => 'reset',
                'changed' => $changed,
            ], 0);
        })(),
        'verify' => (static function () use ($args): void {
            $rawToken = (string) ($args['token'] ?? '');

            if ($rawToken === '') {
                emit([
                    'ok'    => false,
                    'mode'  => 'verify',
                    'error' => 'token is required',
                ], 1);
            }

            // FM-ST-15 (STOREFRONT Batch F, work order 2026-12-26): the
            // REAL VerifyEmail command — the claim+sweep+profile+audit
            // sequence runs on THIS process's own MySQL connection; no
            // doubles, no HTTP (the command seam is the lane's subject).
            $verified = IdentityServices::verifyEmail()->handle($rawToken);

            emit([
                'ok'       => true,
                'mode'     => 'verify',
                'verified' => $verified,
            ], 0);
        })(),
        'cart-add' => (static function () use ($args): void {
            // PM1-REM-01 (PM-AUD-01 PM1-CART-01, 2026-12-28): the REAL
            // AddItemToCart command on THIS process's own MySQL connection —
            // the upsert race lane's driver. The buyer actor is resolved
            // from the real DB without a session (ActorContextFactory::
            // forUserId + Services::injectMock — the payout-request child
            // precedent; the cart lane needs ownership only).
            $userId = (int) ($args['userId'] ?? 0);

            $actor = \Common\Authorization\ActorContextFactory::forUserId($userId);

            if ($actor === null) {
                emit(['ok' => false, 'mode' => 'cart-add', 'error' => 'unknown buyer id'], 1);
            }

            \Config\Services::injectMock('actorContext', $actor);

            $itemId = \Modules\Cart\Config\Services::addItemToCart()->handle(
                $userId,
                (string) ($args['productSlug'] ?? ''),
                (int) ($args['licenseOptionId'] ?? 0),
                (int) ($args['quantity'] ?? 0),
            );

            emit([
                'ok'     => true,
                'mode'   => 'cart-add',
                'itemId' => $itemId,
            ], 0);
        })(),
        'place-order' => (static function () use ($args): void {
            // PM1-REM-01 (PM-AUD-01 PM1-ORD-01): the REAL PlaceOrder seam on
            // THIS process's own MySQL connection — the placement race lane's
            // driver (same actorContext injectMock pattern as cart-add).
            $buyerId = (int) ($args['buyerId'] ?? 0);

            $actor = \Common\Authorization\ActorContextFactory::forUserId($buyerId);

            if ($actor === null) {
                emit(['ok' => false, 'mode' => 'place-order', 'error' => 'unknown buyer id'], 1);
            }

            \Config\Services::injectMock('actorContext', $actor);

            $quantity    = (int) ($args['quantity'] ?? 1);
            $unitMinor   = (int) ($args['unitPriceMinor'] ?? 0);
            $lineTotal   = $unitMinor * $quantity;
            $totalMinor  = $lineTotal;

            $item = new \Modules\Order\Application\DTO\PlaceOrderItemRequest(
                (int) ($args['productId'] ?? 0),
                (string) ($args['productSlug'] ?? ''),
                (string) ($args['productDisplayName'] ?? ''),
                (int) ($args['creatorId'] ?? 0),
                (string) ($args['creatorDisplayName'] ?? ''),
                (int) ($args['licenseOptionId'] ?? 0),
                (array) ($args['licenseSnapshot'] ?? []),
                null,
                $unitMinor,
                0,
                0,
                $lineTotal,
                $quantity,
            );

            $request = new \Modules\Order\Application\DTO\PlaceOrderRequest(
                $buyerId,
                (string) ($args['idempotencyKey'] ?? ''),
                'USD',
                $totalMinor,
                0,
                0,
                0,
                $totalMinor,
                [$item],
            );

            $result = \Modules\Order\Config\Services::placeOrder()->place($request);

            emit([
                'ok'          => true,
                'mode'        => 'place-order',
                'orderId'     => $result->orderId,
                'orderNumber' => $result->orderNumber,
                'status'      => $result->status,
                'replayed'    => $result->replayed,
            ], 0);
        })(),
        'checkout-expire' => (static function () use ($args): void {
            // PM1-REM-01 (PM-AUD-01 PM1-COV-01(a)): the checkout expiry
            // sweep — the loop body of ExpireCheckoutSessionsCommand::run
            // mirrored 1:1 over the REAL repository seams (the sweep has no
            // application seam to drive: the command is a CLI BaseCommand).
            // Two deliberate lane restrictions (documented divergences from
            // the command's own counters/behavior): `moved` counts the
            // updateStatus VERDICT (affected rows — the honest "how many
            // rows did THIS sweep move" number), and rows whose SCANNED
            // status is not 'initiated' are SKIPPED — the lane races the
            // initiated transition specifically (the expiry-sweep ×
            // concurrent-confirm subject); a confirmed-at-scan row is a
            // post-confirm sequential case, never the raced one.
            $repository = \Modules\Checkout\Config\Services::checkoutSessionRepository();

            $sessions = $repository->listExpired(
                new DateTimeImmutable('now', new DateTimeZone('UTC')),
                100,
            );

            $moved   = 0;
            $skipped = 0;

            foreach ($sessions as $session) {
                if ($session->status() !== \Modules\Checkout\Domain\Enums\CheckoutSessionStatus::INITIATED) {
                    $skipped++;

                    continue;
                }

                try {
                    \Common\State\TransitionGuard::assert(
                        $session->status(),
                        \Modules\Checkout\Domain\Enums\CheckoutSessionStatus::ABANDONED,
                        \Modules\Checkout\Domain\Enums\CheckoutSessionStatus::MAP,
                        'checkout.expire',
                    );

                    if ($repository->updateStatus(
                        (int) $session->id,
                        $session->status(),
                        \Modules\Checkout\Domain\Enums\CheckoutSessionStatus::ABANDONED,
                    )) {
                        $moved++;
                    } else {
                        // The conditional write moved 0 rows: the row raced
                        // past the scanned state between selection and write.
                        $skipped++;
                    }
                } catch (\Common\State\InvalidTransitionException) {
                    $skipped++;
                } catch (Throwable $failure) {
                    $skipped++;
                }
            }

            emit([
                'ok'      => true,
                'mode'    => 'checkout-expire',
                'moved'   => $moved,
                'skipped' => $skipped,
            ], 0);
        })(),
        'checkout-confirm' => (static function () use ($args): void {
            // PM1-REM-01 (PM1-COV-01(a) X2): the REAL ConfirmCheckout money
            // machine on THIS process's own MySQL connection — live
            // re-pricing, placement, payment initiation and the conditional
            // session move all through the module's own factory (real
            // repositories, real fake-provider gateway, real outbox/audit).
            $userId = (int) ($args['userId'] ?? 0);

            $actor = \Common\Authorization\ActorContextFactory::forUserId($userId);

            if ($actor === null) {
                emit(['ok' => false, 'mode' => 'checkout-confirm', 'error' => 'unknown buyer id'], 1);
            }

            \Config\Services::injectMock('actorContext', $actor);

            try {
                $result = \Modules\Checkout\Config\Services::confirmCheckout()->handle(
                    $userId,
                    (string) ($args['sessionRef'] ?? ''),
                );

                emit([
                    'ok'          => true,
                    'mode'        => 'checkout-confirm',
                    'confirmed'   => true,
                    'orderId'     => $result->orderId,
                    'orderNumber' => $result->orderNumber,
                    'replayed'    => $result->replayed,
                ], 0);
            } catch (\Common\State\InvalidTransitionException $raced) {
                // The sweep (or another confirm) won the row: the typed
                // transition failure IS the losing writer's clean outcome.
                emit([
                    'ok'        => true,
                    'mode'      => 'checkout-confirm',
                    'confirmed' => false,
                    'raced'     => true,
                    'from'      => $raced->from,
                ], 0);
            }
        })(),
        'license-issue' => (static function () use ($args): void {
            // PM2-REM-01 (PM-AUD-02 PM2-LIC-01, 2026-12-28): the REAL
            // IssueEntitlementsForOrder on THIS process's own MySQL
            // connection — the issuance race lane's driver. Two drivers can
            // race the same order (the outbox replay and the manual spark
            // retry — claim-with-lease protects event-vs-event ONLY), so
            // the lane spawns two of these children on one paid order: the
            // loser must TRANSLATE its raced duplicate (both CI4 shapes)
            // into the skip semantics and exit CLEANLY, never a raw
            // unique-key death. No actor seam: the command is an
            // application-level fulfillment machine.
            $orderId = (int) ($args['orderId'] ?? 0);

            if ($orderId <= 0) {
                emit(['ok' => false, 'mode' => 'license-issue', 'error' => 'orderId is required'], 1);
            }

            // Pre-read diagnostic (the lane's first CI round showed both
            // children clean with zero inserts — the child's own view of
            // the staged order rides the outcome so the parent's failure
            // message names the exact read the losing diagnosis needs).
            $before = \Modules\Order\Config\Services::orderSnapshotQuery()->orderWithItems($orderId);

            $granted = \Modules\License\Config\Services::issueEntitlements()->issue($orderId);

            emit([
                'ok'          => true,
                'mode'        => 'license-issue',
                'granted'     => $granted,
                'replayed'    => $granted === 0,
                'orderStatus' => $before?->order['status'] ?? null,
                'itemCount'   => $before === null ? 0 : count($before->items),
            ], 0);
        })(),
        'engagement-moderate' => (static function () use ($args): void {
            // PM4-REM-01 (PM-AUD-04 PM4-ENG-01, 2026-12-28): the REAL
            // ModerateReview on THIS process's own MySQL connection — the
            // review race lanes' driver (approve × reject on one pending
            // review; owner-edit × approve). A stale writer must answer the
            // TYPED refusal (the state-machine verdict for the committed
            // row, or the "changed since it was loaded" refusal); both
            // writers reporting success is the lane's RED.
            $reviewId = (int) ($args['reviewId'] ?? 0);
            $userId   = (int) ($args['userId'] ?? 0);
            $to       = (string) ($args['to'] ?? 'approved');

            $actor = \Common\Authorization\ActorContextFactory::forUserId($userId);

            if ($actor === null) {
                emit(['ok' => false, 'mode' => 'engagement-moderate', 'error' => 'unknown moderator id'], 1);
            }

            \Config\Services::injectMock('actorContext', $actor);

            $reviews = \Modules\Engagement\Config\Services::reviewRepository();

            // Deterministic race: when markers are supplied, both children
            // hold the SAME stale read (find) until the peer has read too.
            if (isset($args['ownMarker'], $args['peerMarker'])) {
                $reviews = new \Tests\Support\Mysql\HoldingReviewRepository(
                    $reviews,
                    'find',
                    (string) $args['ownMarker'],
                    (string) $args['peerMarker'],
                );
            }

            $moderate = new \Modules\Engagement\Application\Commands\ModerateReview(
                $reviews,
                service('auditWriter'),
                new \Common\Time\SystemClock(),
            );

            try {
                $moderate->handle(
                    $actor,
                    $reviewId,
                    \Modules\Engagement\Domain\Enums\ReviewStatus::from($to),
                    'concurrency child',
                );

                emit([
                    'ok'      => true,
                    'mode'    => 'engagement-moderate',
                    'decided' => true,
                    'status'  => $to,
                ], 0);
            } catch (\Common\State\InvalidTransitionException | \Modules\Engagement\Domain\Exceptions\InvalidReviewStatus $raced) {
                emit([
                    'ok'      => true,
                    'mode'    => 'engagement-moderate',
                    'decided' => false,
                    'raced'   => true,
                    'class'   => $raced::class,
                    'reason'  => $raced->getMessage(),
                ], 0);
            }
        })(),
        'engagement-edit' => (static function () use ($args): void {
            // PM4-REM-01 (PM4-ENG-01): the owner's UpdateOwnReview — the
            // other writer of the owner-edit × approve race lane.
            $reviewId = (int) ($args['reviewId'] ?? 0);
            $userId   = (int) ($args['userId'] ?? 0);

            $actor = \Common\Authorization\ActorContextFactory::forUserId($userId);

            if ($actor === null) {
                emit(['ok' => false, 'mode' => 'engagement-edit', 'error' => 'unknown owner id'], 1);
            }

            \Config\Services::injectMock('actorContext', $actor);

            $reviews = \Modules\Engagement\Config\Services::reviewRepository();

            if (isset($args['ownMarker'], $args['peerMarker'])) {
                $reviews = new \Tests\Support\Mysql\HoldingReviewRepository(
                    $reviews,
                    'find',
                    (string) $args['ownMarker'],
                    (string) $args['peerMarker'],
                );
            }

            $update = new \Modules\Engagement\Application\Commands\UpdateOwnReview($reviews, service('auditWriter'));

            try {
                $update->handle($actor, $reviewId, 5, 'Edited title', (string) ($args['body'] ?? 'Edited by the owner child.'));

                emit(['ok' => true, 'mode' => 'engagement-edit', 'updated' => true], 0);
            } catch (\Modules\Engagement\Domain\Exceptions\InvalidReviewStatus $raced) {
                emit([
                    'ok'      => true,
                    'mode'    => 'engagement-edit',
                    'updated' => false,
                    'raced'   => true,
                    'class'   => $raced::class,
                    'reason'  => $raced->getMessage(),
                ], 0);
            }
        })(),
        'engagement-submit-review' => (static function () use ($args): void {
            // PM4-REM-01 (PM4-COV-01 e): two SubmitReview for ONE (buyer,
            // product) — the SILENT arm of reviews UNIQUE(buyer_id,
            // product_id) on the real engine. The hold sits on the advisory
            // pre-check (findByBuyerProduct), so both children pass it.
            // Eligibility rides the lane's fake: the race under test is the
            // UNIQUE anchor, not the License seam.
            $productId = (int) ($args['productId'] ?? 0);
            $userId    = (int) ($args['userId'] ?? 0);

            $actor = \Common\Authorization\ActorContextFactory::forUserId($userId);

            if ($actor === null) {
                emit(['ok' => false, 'mode' => 'engagement-submit-review', 'error' => 'unknown buyer id'], 1);
            }

            \Config\Services::injectMock('actorContext', $actor);

            $reviews = \Modules\Engagement\Config\Services::reviewRepository();

            if (isset($args['ownMarker'], $args['peerMarker'])) {
                $reviews = new \Tests\Support\Mysql\HoldingReviewRepository(
                    $reviews,
                    'findByBuyerProduct',
                    (string) $args['ownMarker'],
                    (string) $args['peerMarker'],
                );
            }

            $submit = new \Modules\Engagement\Application\Commands\SubmitReview(
                $reviews,
                new \Tests\Support\Engagement\FakeReviewEligibilityQuery([$userId => [$productId]]),
                service('auditWriter'),
            );

            try {
                $reviewId = $submit->handle($actor, $productId, 5, 'Racing submission', 'Submitted by the racing child buyer.');

                emit(['ok' => true, 'mode' => 'engagement-submit-review', 'submitted' => true, 'reviewId' => $reviewId], 0);
            } catch (\Modules\Engagement\Domain\Exceptions\DuplicateReview $raced) {
                emit([
                    'ok'        => true,
                    'mode'      => 'engagement-submit-review',
                    'submitted' => false,
                    'raced'     => true,
                    'class'     => $raced::class,
                    'reason'    => $raced->getMessage(),
                ], 0);
            }
        })(),
        'catalog-decide' => (static function () use ($args): void {
            // PM3-REM-01 (PM-AUD-03 PM3-CAT-01, 2026-12-28): the REAL
            // DecideProduct on THIS process's own MySQL connection — the
            // moderation race lane's driver (approve × reject on one
            // under_review product). A stale-version writer must answer the
            // TYPED refusal; the raw shape (the versions UNIQUE death, or
            // the default posture's silent rollback-with-success) is the
            // lane's RED. The moderator actor is resolved from the real DB
            // (ActorContextFactory::forUserId + the moderator group — the
            // cart-add child precedent).
            $productId = (int) ($args['productId'] ?? 0);
            $userId    = (int) ($args['userId'] ?? 0);
            $to        = (string) ($args['to'] ?? 'approved');

            $actor = \Common\Authorization\ActorContextFactory::forUserId($userId);

            if ($actor === null) {
                emit(['ok' => false, 'mode' => 'catalog-decide', 'error' => 'unknown moderator id'], 1);
            }

            \Config\Services::injectMock('actorContext', $actor);

            // Deterministic race: when markers are supplied, both children hold
            // the SAME stale read (findById) until the peer has read too.
            $decide = \Modules\Catalog\Config\Services::decideProduct();

            if (isset($args['ownMarker'], $args['peerMarker'])) {
                $decide = new \Modules\Catalog\Application\Commands\DecideProduct(
                    new \Tests\Support\Mysql\HoldingProductRepository(
                        \Modules\Catalog\Infrastructure\DatabaseProvider::productRepository(),
                        'findById',
                        (string) $args['ownMarker'],
                        (string) $args['peerMarker'],
                    ),
                    \Modules\Catalog\Config\Services::recordProductVersion(),
                    service('outbox'),
                    service('auditWriter'),
                );
            }

            try {
                $product = $decide->handle(
                    $actor,
                    $productId,
                    \Modules\Catalog\Domain\Enums\ProductStatus::from($to),
                    'concurrency child',
                );

                emit([
                    'ok'      => true,
                    'mode'    => 'catalog-decide',
                    'decided' => true,
                    'status'  => $product->statusValue(),
                    'version' => $product->version,
                ], 0);
            } catch (\Modules\Catalog\Domain\Exceptions\InvalidProductState $raced) {
                emit([
                    'ok'      => true,
                    'mode'    => 'catalog-decide',
                    'decided' => false,
                    'raced'   => true,
                    'reason'  => $raced->getMessage(),
                ], 0);
            }
        })(),
        'catalog-create' => (static function () use ($args): void {
            // PM3-REM-01 (PM-AUD-03 PM3-CAT-02, 2026-12-28): the REAL
            // CreateProduct on THIS process's own MySQL connection — the
            // product-create race lane's driver (two creators double-submitting
            // one slug). In the default posture the loser's INSERT dies
            // SILENTLY (insertID 0); the repository's guard + verify-by-re-read
            // must answer the TYPED ProductSlugTaken — never a phantom id 0.
            $userId = (int) ($args['userId'] ?? 0);

            $actor = \Common\Authorization\ActorContextFactory::forUserId($userId);

            if ($actor === null) {
                emit(['ok' => false, 'mode' => 'catalog-create', 'error' => 'unknown creator id'], 1);
            }

            \Config\Services::injectMock('actorContext', $actor);

            // Deterministic race: both children hold the FREE slug answer
            // (slugExists false) until the peer has read too.
            $create = \Modules\Catalog\Config\Services::createProduct();

            if (isset($args['ownMarker'], $args['peerMarker'])) {
                $create = new \Modules\Catalog\Application\Commands\CreateProduct(
                    new \Tests\Support\Mysql\HoldingProductRepository(
                        \Modules\Catalog\Infrastructure\DatabaseProvider::productRepository(),
                        'slugExists',
                        (string) $args['ownMarker'],
                        (string) $args['peerMarker'],
                    ),
                    \Modules\Catalog\Infrastructure\DatabaseProvider::fontFamilyRepository(),
                    \Modules\Catalog\Config\Services::recordProductVersion(),
                    service('auditWriter'),
                );
            }

            try {
                $productId = $create->handle($actor, [
                    'slug'        => (string) ($args['slug'] ?? ''),
                    'displayName' => (string) ($args['displayName'] ?? 'Race Product'),
                    'familyName'  => (string) ($args['familyName'] ?? 'Race Family'),
                ]);

                emit([
                    'ok'      => true,
                    'mode'    => 'catalog-create',
                    'created' => $productId > 0,
                    'id'      => $productId,
                ], 0);
            } catch (\Modules\Catalog\Domain\Exceptions\ProductSlugTaken $raced) {
                emit([
                    'ok'      => true,
                    'mode'    => 'catalog-create',
                    'created' => false,
                    'raced'   => true,
                    'reason'  => $raced->getMessage(),
                ], 0);
            }
        })(),
        'delivery-redeem' => (static function () use ($args): void {
            // PM2-REM-01 (PM-AUD-02 PM2-DEL-02(a), 2026-12-28): the REAL
            // RedeemGrant command on THIS process's own MySQL connection —
            // the DEL-001 conditional-CAS redemption race lane's driver.
            // The buyer actor is resolved from the real DB without a
            // session (ActorContextFactory::forUserId + the buyer group's
            // DOWNLOADS_REQUEST matrix row — the cart-add child precedent).
            $userId   = (int) ($args['userId'] ?? 0);
            $grantRef = (string) ($args['grantRef'] ?? '');

            if ($userId <= 0 || $grantRef === '') {
                emit(['ok' => false, 'mode' => 'delivery-redeem', 'error' => 'userId and grantRef are required'], 1);
            }

            $actor = \Common\Authorization\ActorContextFactory::forUserId($userId);

            if ($actor === null) {
                emit(['ok' => false, 'mode' => 'delivery-redeem', 'error' => 'unknown buyer id'], 1);
            }

            try {
                \Modules\Delivery\Config\Services::redeemGrant()->handle($actor, $grantRef);

                emit([
                    'ok'      => true,
                    'mode'    => 'delivery-redeem',
                    'redeemed' => true,
                ], 0);
            } catch (\Common\State\InvalidTransitionException $raced) {
                // The conditional redemption moved nothing: the parallel
                // writer (another redeem, or the expiry sweep) won the row —
                // the typed transition failure IS the losing writer's clean
                // outcome (the DEL-001 discipline).
                emit([
                    'ok'       => true,
                    'mode'     => 'delivery-redeem',
                    'redeemed' => false,
                    'raced'    => true,
                    'from'     => $raced->from,
                ], 0);
            } catch (\Modules\Delivery\Domain\Exceptions\GrantExpired $lazyExpiry) {
                // This redeem's OWN lazy-expiry branch won the issued→expired
                // move (the row was TTL-elapsed and still issued at read).
                emit([
                    'ok'      => true,
                    'mode'    => 'delivery-redeem',
                    'redeemed' => false,
                    'expired' => true,
                ], 0);
            }
        })(),
        'delivery-sweep' => (static function () use ($args): void {
            // PM2-REM-01 (PM-AUD-02 PM2-DEL-01 + PM2-DEL-02(b), 2026-12-28):
            // the download-grant TTL sweep — the loop body of
            // ExpireGrantsCommand::run mirrored 1:1 over the REAL repository
            // seams (the sweep has no application seam to drive: the command
            // is a CLI BaseCommand — the checkout-expire child precedent),
            // carrying the SAME verdict-checked discipline the command body
            // gains this batch: the expired download_events row is appended
            // ONLY on markExpired's TRUE verdict — a redemption that landed
            // between selection and write leaves the row 'redeemed' while
            // the event log must NOT over-record 'expired/ttl_swept'.
            $repository = \Modules\Delivery\Config\Services::downloadGrantRepository();
            $events     = \Modules\Delivery\Config\Services::downloadEventRepository();

            // The checkout-expire child's clock posture: a direct UTC now
            // (never service('clock') — the child has no web/spark kernel
            // loop to guarantee the shared registration).
            $now    = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $grants = $repository->listExpired($now, 100);

            $moved   = 0;
            $skipped = 0;

            foreach ($grants as $grant) {
                if (! $repository->markExpired((int) $grant->id, $now)) {
                    // The conditional write moved 0 rows: the row raced past
                    // 'issued' between selection and write — the row state
                    // is authoritative and the event log does not over-record.
                    $skipped++;

                    continue;
                }

                $events->append(\Modules\Delivery\Domain\Entities\DownloadEvent::record(
                    $grant->id,
                    $grant->entitlementId,
                    $grant->buyerId,
                    $grant->assetVersionId,
                    \Modules\Delivery\Domain\Entities\DownloadEvent::RESULT_EXPIRED,
                    'ttl_swept',
                    null,
                ));

                $moved++;
            }

            emit([
                'ok'      => true,
                'mode'    => 'delivery-sweep',
                'moved'   => $moved,
                'skipped' => $skipped,
            ], 0);
        })(),
        'coupon-claim' => (static function () use ($args): void {
            // PM5-REM-01 (PM-AUD-05 PM5-PRO-01): the REAL RecordCouponRedemption
            // on THIS process's own MySQL connection, inside the production
            // boundary shape (a transaction holds the coupon-row lock) — the
            // coupon race lane's driver. A claimant that finds the last slot
            // gone answers the TYPED CouponExhausted.
            $couponId  = (int) ($args['couponId'] ?? 0);
            $orderId   = (int) ($args['orderId'] ?? 0);
            $buyerId   = (int) ($args['buyerId'] ?? 0);
            $evaluation = new \Modules\Promotion\Application\DTO\CouponEvaluation(
                $couponId,
                (string) ($args['code'] ?? 'PM5-LAST-SLOT'),
                450,
                ['coupon_id' => $couponId],
                'percentage',
                10,
            );

            try {
                \Common\Tx\AtomicTransaction::run(
                    'coupon_claim#' . $orderId,
                    static fn () => \Modules\Promotion\Config\Services::couponRedemptionRecorder()
                        ->record($evaluation, $orderId, $buyerId),
                );

                emit(['ok' => true, 'mode' => 'coupon-claim', 'recorded' => true], 0);
            } catch (\Modules\Promotion\Domain\Exceptions\CouponExhausted $exhausted) {
                emit([
                    'ok'       => true,
                    'mode'     => 'coupon-claim',
                    'recorded' => false,
                    'raced'    => true,
                    'class'    => $exhausted::class,
                    'reason'   => $exhausted->getMessage(),
                ], 0);
            }
        })(),
        'creator-submit' => (static function () use ($args): void {
            // PM5-REM-02 (PM-AUD-05 PM5-CRE-01): the REAL SubmitApplication
            // on THIS process's own MySQL connection — the duplicate-open-
            // application race lane's driver. Two children submitting for
            // the same user with NO prior row: the anchor leaves exactly
            // one row; the loser answers the typed pending refusal.
            //
            // startGate: an optional barrier file — both children wait for
            // it before running the command so their check-then-insert
            // windows overlap deterministically (without the gate the
            // children's pre-checks land seconds apart and the race never
            // materializes).
            $userId      = (int) ($args['userId'] ?? 0);
            $displayName = (string) ($args['displayName'] ?? 'Race Foundry');
            $portfolio   = ($args['portfolioUrl'] ?? null) !== null ? (string) $args['portfolioUrl'] : null;
            $motivation  = ($args['motivation'] ?? null) !== null ? (string) $args['motivation'] : null;

            $startGate = (string) ($args['startGate'] ?? '');
            if ($startGate !== '') {
                $deadline = time() + 30;

                while (! is_file($startGate)) {
                    if (time() >= $deadline) {
                        emit(['ok' => false, 'mode' => 'creator-submit', 'error' => 'start gate timeout'], 4);
                    }
                    clearstatcache();
                    usleep(2_000);
                }

                // Align the two children's arrivals INTO the check-then-
                // insert window (~ms): both children wake within one 2 ms
                // poll tick of the gate, then run after the same fixed
                // delay — the arrival skew stays under the window width.
                usleep(100_000);
            }

            $actor = \Common\Authorization\ActorContextFactory::forUserId($userId);

            try {
                $application = \Modules\Creator\Config\Services::submitApplication()
                    ->handle($actor, $displayName, $portfolio, $motivation);

                emit([
                    'ok'     => true,
                    'mode'   => 'creator-submit',
                    'stored' => true,
                    'id'     => $application->id,
                    'status' => $application->status->value,
                ], 0);
            } catch (\RuntimeException $pending) {
                emit([
                    'ok'      => true,
                    'mode'    => 'creator-submit',
                    'stored'  => false,
                    'raced'   => true,
                    'class'   => $pending::class,
                    'reason'  => $pending->getMessage(),
                ], 0);
            }
        })(),
        'creator-decide' => (static function () use ($args): void {
            // PM5-REM-02 (PM-AUD-05 PM5-CRE-02): the REAL DecideApplication
            // on THIS process's own MySQL connection — the two-decider race
            // lane's driver. Two children deciding the SAME application:
            // exactly one decision; the loser answers the typed CAS refusal.
            //
            // lockWaitTimeout: an optional SESSION-level
            // innodb_lock_wait_timeout (the lock-hold lane's probing child
            // sets 2 s so it dies fast on the held row lock; the server
            // keeps the CI-default 50 s so the OTHER lanes' legitimate
            // multi-second holds keep working).
            $deciderId      = (int) ($args['deciderId'] ?? 0);
            $applicationId  = (int) ($args['applicationId'] ?? 0);
            $to             = (string) ($args['to'] ?? 'approve');
            $note           = (string) ($args['note'] ?? '');
            $lockWait       = (int) ($args['lockWaitTimeout'] ?? 0);

            if ($lockWait > 0) {
                db()->query(sprintf('SET SESSION innodb_lock_wait_timeout = %d', $lockWait));
            }

            $status = match ($to) {
                'approve' => \Modules\Creator\Domain\Enums\ApplicationStatus::APPROVED,
                'reject'  => \Modules\Creator\Domain\Enums\ApplicationStatus::REJECTED,
                default   => \Modules\Creator\Domain\Enums\ApplicationStatus::UNDER_REVIEW,
            };

            $actor = \Common\Authorization\ActorContextFactory::forUserId($deciderId);

            try {
                $decided = \Modules\Creator\Config\Services::decideApplication()
                    ->handle($actor, $applicationId, $status, $note);

                emit([
                    'ok'     => true,
                    'mode'   => 'creator-decide',
                    'decided' => true,
                    'to'     => $decided->status->value,
                ], 0);
            } catch (\Modules\Creator\Domain\Exceptions\InvalidApplicationState $raced) {
                emit([
                    'ok'      => true,
                    'mode'    => 'creator-decide',
                    'decided' => false,
                    'raced'   => true,
                    'class'   => $raced::class,
                    'reason'  => $raced->getMessage(),
                ], 0);
            }
        })(),
        'creator-hold' => (static function () use ($args): void {
            // PM5-REM-02 (PM-AUD-05 PM5-CRE-02a): hold the application row
            // lock (the REAL lockForUpdate inside the REAL transaction
            // boundary), touch the marker, sleep — the InnoDB row lock the
            // second connection's decision must block on.
            $applicationId = (int) ($args['applicationId'] ?? 0);
            $seconds        = (int) ($args['seconds'] ?? 3);
            $markerPath     = (string) ($args['markerPath'] ?? '');

            \Common\Tx\AtomicTransaction::run(
                'creator_hold#' . $applicationId,
                static function () use ($applicationId, $seconds, $markerPath): void {
                    $locked = \Modules\Creator\Config\Services::creatorApplicationRepository()
                        ->lockForUpdate($applicationId);

                    if ($locked === null) {
                        emit(['ok' => false, 'mode' => 'creator-hold', 'error' => 'application not found'], 3);
                    }

                    if ($markerPath !== '') {
                        file_put_contents($markerPath, (string) $applicationId);
                    }

                    sleep($seconds);
                },
            );

            emit(['ok' => true, 'mode' => 'creator-hold', 'held' => $seconds], 0);
        })(),
        'content-create-article' => (static function () use ($args): void {
            // D05-BUILD-01 (CNT-001): two racing CreateArticle commands for
            // ONE slug on THIS process's own MySQL connection. Both pass
            // any advisory pre-read, both inserts race on UNIQUE(slug) —
            // the anchor leaves exactly one row and the loser answers the
            // typed DuplicateArticleSlug (the A7 classification arms,
            // never a raw 1062 nor a 500).
            $userId = (int) ($args['userId'] ?? 0);
            $slug   = (string) ($args['slug'] ?? 'racing-post');

            $startGate = (string) ($args['startGate'] ?? '');
            if ($startGate !== '') {
                $deadline = time() + 30;

                while (! is_file($startGate)) {
                    if (time() >= $deadline) {
                        emit(['ok' => false, 'mode' => 'content-create-article', 'error' => 'start gate timeout'], 4);
                    }
                    clearstatcache();
                    usleep(2_000);
                }

                usleep(100_000);
            }

            // The repository DIRECTLY (the creator-save-payout recipe):
            // the race under test is the UNIQUE(slug) classification in
            // DatabaseArticleRepository::insert, not the command's RBAC
            // gate — no actor staging, the row's author_id rides the lane.
            $repository = new \Modules\Content\Infrastructure\Repositories\DatabaseArticleRepository();

            $article = new \Modules\Content\Domain\Entities\Article(
                $slug,
                'Racing post',
                '<p>racing</p>',
                'draft',
                null,
                null,
                $userId,
                date('Y-m-d H:i:s'),
                date('Y-m-d H:i:s'),
            );

            try {
                $stored = $repository->insert($article);

                emit(['ok' => true, 'mode' => 'content-create-article', 'stored' => true, 'slug' => $stored->slug], 0);
            } catch (\Modules\Content\Domain\Exceptions\DuplicateArticleSlug $raced) {
                emit([
                    'ok'     => true,
                    'mode'   => 'content-create-article',
                    'stored' => false,
                    'raced'  => true,
                    'class'  => $raced::class,
                    'reason' => $raced->getMessage(),
                ], 0);
            }
        })(),
        'creator-save-payout' => (static function () use ($args): void {
            // PM-RIDER-03 (PM-AUD-05 PM5-CRE-04a): the REAL
            // CreatorPayoutProfileRepository::save on THIS process's own
            // MySQL connection — the select-then-upsert race lane's driver.
            // Two children with NO existing profile row, released by the
            // startGate together: both pre-reads answer null, both inserts
            // race on UNIQUE(user_id) — the anchor leaves exactly one row
            // and the loser answers the typed DuplicatePayoutProfile (the
            // CRE-01 classification arms, never a raw 1062 nor a 500).
            //
            // The encrypter is the lane's own passthrough double: the race
            // under test is the UNIQUE anchor, not the crypto seam (which
            // has its own lanes). The profile fields are lane constants.
            $userId = (int) ($args['userId'] ?? 0);

            $startGate = (string) ($args['startGate'] ?? '');
            if ($startGate !== '') {
                $deadline = time() + 30;

                while (! is_file($startGate)) {
                    if (time() >= $deadline) {
                        emit(['ok' => false, 'mode' => 'creator-save-payout', 'error' => 'start gate timeout'], 4);
                    }
                    clearstatcache();
                    usleep(2_000);
                }

                usleep(100_000);
            }

            $repository = new \Modules\Creator\Infrastructure\Repositories\CreatorPayoutProfileRepository(
                new class () implements \CodeIgniter\Encryption\EncrypterInterface {
                    public function encrypt(#[\SensitiveParameter] $data, #[\SensitiveParameter] $params = null)
                    {
                        return $data;
                    }

                    public function decrypt(#[\SensitiveParameter] $data, #[\SensitiveParameter] $params = null)
                    {
                        return $data;
                    }
                },
            );

            $profile = new \Modules\Creator\Domain\Entities\CreatorPayoutProfile(
                null,
                $userId,
                'bank',
                'Race Holder',
                '000123456789',
                null,
                null,
                null,
            );

            try {
                $stored = $repository->save($profile);

                emit(['ok' => true, 'mode' => 'creator-save-payout', 'stored' => true, 'userId' => (int) $stored->userId], 0);
            } catch (\Modules\Creator\Domain\Exceptions\DuplicatePayoutProfile $raced) {
                emit([
                    'ok'      => true,
                    'mode'    => 'creator-save-payout',
                    'stored'  => false,
                    'raced'   => true,
                    'class'   => $raced::class,
                    'reason'  => $raced->getMessage(),
                ], 0);
            }
        })(),
        'engagement-add-wishlist' => (static function () use ($args): void {
            // PM-RIDER-03 (PM4-COV-01 f): two AddWishlistItem for ONE
            // (wishlist, product) — the SILENT arm of wishlist_items
            // UNIQUE(wishlist_id, product_id) on the real engine. The hold
            // sits on the advisory pre-check (findItem), so both children
            // pass it while it answers FREE. The product floor rides the
            // lane's fake: the race under test is the UNIQUE anchor, not
            // the published-product seam.
            $wishlistId = (int) ($args['wishlistId'] ?? 0);
            $productId  = (int) ($args['productId'] ?? 0);
            $userId     = (int) ($args['userId'] ?? 0);

            $actor = \Common\Authorization\ActorContextFactory::forUserId($userId);

            if ($actor === null) {
                emit(['ok' => false, 'mode' => 'engagement-add-wishlist', 'error' => 'unknown owner id'], 1);
            }

            \Config\Services::injectMock('actorContext', $actor);

            $wishlists = \Modules\Engagement\Config\Services::wishlistRepository();

            if (isset($args['ownMarker'], $args['peerMarker'])) {
                $wishlists = new \Tests\Support\Mysql\HoldingWishlistRepository(
                    $wishlists,
                    (string) $args['ownMarker'],
                    (string) $args['peerMarker'],
                );
            }

            $add = new \Modules\Engagement\Application\Commands\AddWishlistItem(
                $wishlists,
                new \Tests\Support\Engagement\FakePublishedProductQuery([$productId]),
                service('auditWriter'),
            );

            try {
                $add->handle($actor, $wishlistId, $productId);

                emit(['ok' => true, 'mode' => 'engagement-add-wishlist', 'added' => true], 0);
            } catch (\Modules\Engagement\Domain\Exceptions\DuplicateWishlistItem $raced) {
                emit([
                    'ok'    => true,
                    'mode'  => 'engagement-add-wishlist',
                    'added' => false,
                    'raced' => true,
                    'class' => $raced::class,
                    'reason' => $raced->getMessage(),
                ], 0);
            }
        })(),
        'engagement-report-review' => (static function () use ($args): void {
            // PM-RIDER-03 (PM4-COV-01 f): two ReportReview for ONE
            // (review, reporter) — the SILENT arm of review_reports
            // UNIQUE(review_id, reporter_id) on the real engine. The hold
            // sits on the advisory pre-check (findByReviewReporter), so
            // both children pass it while it answers FREE.
            $reviewId = (int) ($args['reviewId'] ?? 0);
            $userId   = (int) ($args['userId'] ?? 0);

            $actor = \Common\Authorization\ActorContextFactory::forUserId($userId);

            if ($actor === null) {
                emit(['ok' => false, 'mode' => 'engagement-report-review', 'error' => 'unknown reporter id'], 1);
            }

            \Config\Services::injectMock('actorContext', $actor);

            $reports = \Modules\Engagement\Config\Services::reviewReportRepository();

            if (isset($args['ownMarker'], $args['peerMarker'])) {
                $reports = new \Tests\Support\Mysql\HoldingReviewReportRepository(
                    $reports,
                    (string) $args['ownMarker'],
                    (string) $args['peerMarker'],
                );
            }

            $report = new \Modules\Engagement\Application\Commands\ReportReview(
                \Modules\Engagement\Config\Services::reviewRepository(),
                $reports,
                service('auditWriter'),
            );

            try {
                $reportId = $report->handle($actor, $reviewId, 'spam', 'Racing report by child.');

                emit(['ok' => true, 'mode' => 'engagement-report-review', 'reported' => true, 'reportId' => $reportId], 0);
            } catch (\Modules\Engagement\Domain\Exceptions\DuplicateReviewReport $raced) {
                emit([
                    'ok'       => true,
                    'mode'     => 'engagement-report-review',
                    'reported' => false,
                    'raced'    => true,
                    'class'    => $raced::class,
                    'reason'   => $raced->getMessage(),
                ], 0);
            }
        })(),
        'identity-request-reset' => (static function () use ($args): void {
            // PM-RIDER-03 (PM5 §2.4, S1): the REAL RequestPasswordReset on
            // THIS process's own MySQL connection — the pending-anchor race
            // lane's driver. Two children released together by the
            // startGate for one user with NO pending row: both
            // deletePending sweeps answer free, both inserts race on the
            // pending_token_key anchor — exactly one pending row lands and
            // the loser answers the typed IdentityTokenAlreadyPending,
            // caught by the command (log + the generic silent outcome —
            // never a 500; the winner's email went out).
            //
            // The email sender is the lane's no-op double: the race under
            // test is the anchor, not the transport seam.
            $email = (string) ($args['email'] ?? '');
            $startGate = (string) ($args['startGate'] ?? '');

            if ($startGate !== '') {
                $deadline = time() + 30;

                while (! is_file($startGate)) {
                    if (time() >= $deadline) {
                        emit(['ok' => false, 'mode' => 'identity-request-reset', 'error' => 'start gate timeout'], 4);
                    }
                    clearstatcache();
                    usleep(2_000);
                }

                usleep(100_000);
            }

            $command = new \Modules\Identity\Application\Commands\RequestPasswordReset(
                new \Modules\Identity\Infrastructure\ShieldUserRepository(),
                \Modules\Identity\Config\Services::identityTokenRepository(),
                new class () implements \Common\Contracts\EmailSenderInterface {
                    public function send(string $to, string $subject, string $body): bool
                    {
                        return true;
                    }
                },
                service('auditWriter'),
                service('clock'),
            );

            $command->handle($email);

            emit(['ok' => true, 'mode' => 'identity-request-reset', 'completed' => true], 0);
        })(),
        default => emit(['ok' => false, 'error' => sprintf('unknown mode "%s"', $mode)], 2),
    };
} catch (Throwable $failure) {
    emit([
        'ok'    => false,
        'mode'  => $mode,
        'error' => $failure->getMessage(),
        'class' => $failure::class,
    ], 1);
}
