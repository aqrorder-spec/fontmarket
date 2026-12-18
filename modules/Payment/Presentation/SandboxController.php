<?php

declare(strict_types=1);

namespace Modules\Payment\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Http\ErrorResponse;
use Modules\Payment\Config\Services as PaymentServices;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Throwable;

/**
 * SANDBOX/NEEDS_REVIEW — fake-provider hosted-page stand-in (PAY-002
 * fake posture; ADR-0006): GET /webhooks/fake/pay-sandbox and POST
 * /webhooks/fake/pay-sandbox-trigger.
 *
 * The GET page is the "provider payment page" of the fake adapter: it
 * shows the amount/order and offers Simulate-succeed / Simulate-fail
 * buttons. The POST trigger BUILDS the provider-side notification
 * server-side (signed with the fake secret through the gateway's own
 * sign() — the sandbox page acts as the provider stand-in; the BUYER'S
 * BROWSER never computes anything security-relevant, it only clicks),
 * then dispatches it internally through ProcessWebhook exactly like an
 * inbound provider call would run.
 *
 * This surface exists for local flows and the feature-test lane only;
 * it is clearly marked and must NOT survive into a production provider
 * posture (a real adapter replaces redirectUrl with the provider's own
 * hosted page). No session filter; CSRF-exempt via the global
 * 'webhooks/*' exception.
 *
 * @covers PAY-002 PAY-003 PAY-004
 */
final class SandboxController extends Controller
{
    /** GET /webhooks/fake/pay-sandbox?ref=... — the hosted-page stand-in. */
    public function index(): string
    {
        $reference = (string) ($this->request->getGet('ref') ?? '');

        $gateway = $this->fakeGateway();

        if ($gateway === null || $reference === '') {
            return view('storefront/payment/sandbox', $this->viewModel(
                null,
                'Sandbox reference missing — open this page from a payment redirect link.',
            ));
        }

        $session = $gateway->lookupReference($reference);

        if ($session === null) {
            return view('storefront/payment/sandbox', $this->viewModel(
                null,
                'Unknown sandbox reference (expired or the app restarted — in-memory sandbox state).',
            ));
        }

        return view('storefront/payment/sandbox', $this->viewModel(
            [
                'reference'    => $reference,
                'order_number' => $session->orderNumber,
                'amount_minor' => $session->amountMinor,
                'currency'     => $session->currency,
                'return_url'   => $session->returnUrl,
            ],
            null,
        ));
    }

    /**
     * POST /webhooks/fake/pay-sandbox-trigger — simulate the provider
     * outcome: builds the signed webhook server-side and dispatches it
     * through ProcessWebhook.
     */
    public function trigger(): ResponseInterface
    {
        $reference = (string) ($this->request->getPost('ref') ?? '');
        $outcomeChoice = (string) ($this->request->getPost('outcome') ?? 'succeed');

        $gateway = $this->fakeGateway();

        if ($gateway === null) {
            return ErrorResponse::json(
                $this->response,
                'PAYMENT_SANDBOX_UNAVAILABLE',
                'The sandbox page requires the fake payment provider.',
                404,
            );
        }

        $session = $gateway->lookupReference($reference);

        if ($session === null) {
            return ErrorResponse::json(
                $this->response,
                'PAYMENT_SANDBOX_REFERENCE_UNKNOWN',
                'Unknown sandbox reference (expired or the app restarted).',
                404,
            );
        }

        $eventKind = $outcomeChoice === 'fail'
            ? 'payment_failed'
            : 'payment_succeeded';

        // Provider stand-in: the SERVER composes + signs the webhook
        // (the browser only chose the outcome; see class docblock).
        $webhook = $gateway->buildSandboxWebhook(
            orderReference: $session->orderNumber,
            amountMinor: $session->amountMinor,
            currency: $session->currency,
            eventKind: $eventKind,
        );

        try {
            $outcome = PaymentServices::processWebhook()->handle(
                'fake',
                $webhook['headers'],
                $webhook['rawBody'],
            );
        } catch (Throwable $failure) {
            log_message(
                'error',
                '[payment] sandbox trigger failed for reference "{ref}": {msg}',
                ['ref' => $reference, 'msg' => $failure->getMessage()],
            );

            return ErrorResponse::json(
                $this->response,
                'PAYMENT_SANDBOX_TRIGGER_FAILED',
                'The simulated webhook could not be processed.',
                500,
            );
        }

        return $this->response->setJSON([
            'simulated' => true,
            'event_kind' => $eventKind,
            'webhook'    => $outcome->toArray(),
        ]);
    }

    /**
     * The configured gateway when (and only when) it is the fake — the
     * sandbox surface never fabricates another provider's state.
     */
    private function fakeGateway(): ?FakePaymentGateway
    {
        $gateway = PaymentServices::paymentGateway();

        return $gateway instanceof FakePaymentGateway ? $gateway : null;
    }

    /**
     * @param array{reference: string, order_number: string, amount_minor: int, currency: string, return_url: string}|null $session
     *
     * @return array<string, mixed>
     */
    private function viewModel(?array $session, ?string $error): array
    {
        return [
            'title'       => 'Payment sandbox',
            'session'     => $session,
            'sandboxError' => $error,
        ];
    }
}
