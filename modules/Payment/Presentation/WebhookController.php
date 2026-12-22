<?php

declare(strict_types=1);

namespace Modules\Payment\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Http\ErrorResponse;
use Modules\Payment\Application\DTO\WebhookOutcome;
use Modules\Payment\Config\Services as PaymentServices;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\WebhookSignatureInvalid;
use Throwable;

/**
 * Provider webhook surface (PAY-003/PAY-004/PAY-005): POST
 * /webhooks/payments/{provider}.
 *
 * Server-to-server endpoint (PRD §14.1 L4): no session filter, CSRF
 * exempt through the global filter's 'webhooks/*' exception list — the
 * security boundary is the adapter's SIGNATURE VERIFICATION, not a
 * browser session.
 *
 * Presentation responsibilities only: read the raw body + the signature
 * header, hand both to the ONE application service (ProcessWebhook),
 * translate the outcome into the JSON envelope. No SQL, no payload
 * echo, no secret material in replies or logs — reply bodies carry
 * references and booleans only.
 *
 * Reply contract:
 *   200 {processed: true|false, duplicate: false, event_kind, order_reference}
 *       — processed=true: business effect applied; processed=false:
 *       recorded with a deliberate no-op (unknown kind / unmatched
 *       order / amount mismatch);
 *   200 {processed: false, duplicate: true, ...} — re-delivered provider
 *       event (single business effect, PAY-004);
 *   401 PAYMENT_WEBHOOK_SIGNATURE_INVALID — rejected signature (row
 *       recorded with signature_valid=0 for forensics first);
 *   404 PAYMENT_PROVIDER_UNKNOWN — no adapter for this provider id;
 *   500 PAYMENT_WEBHOOK_FAILED — processing error (provider will retry).
 *
 * @covers PAY-003 PAY-004 PAY-005
 */
final class WebhookController extends Controller
{
    /**
     * Webhook entry point.
     *
     * The FULL header map passes through to the application service — the
     * adapter picks what it needs (the fake reads X-Fake-Signature; the
     * PayPal adapter reads the PayPal-Transmission-* / PayPal-Cert-Url /
     * PayPal-Auth-Algo set). The controller never parses provider
     * payloads and never filters headers itself: filtering here would
     * starve future adapters of their signature material (session-15
     * fix — the old code hard-coded X-Fake-Signature only).
     */
    public function handle(string $provider): ResponseInterface
    {
        $rawBody = (string) ($this->request->getBody() ?? '');

        $headers = [];

        foreach ($this->request->headers() as $header) {
            $name = $header->getName();
            $headers[$name] = $header->getValueLine();
        }

        try {
            $outcome = PaymentServices::processWebhook()->handle($provider, $headers, $rawBody);
        } catch (WebhookSignatureInvalid $exception) {
            // PAY-003: record the rejected event (redacted payload,
            // signature_valid=0), then refuse with 401. Refs only in the
            // log — never the raw body, never the secret.
            PaymentServices::processWebhook()->recordInvalidWebhook($provider, $headers, $rawBody);

            log_message(
                'error',
                '[payment] webhook signature rejected for provider "{provider}" ({msg}).',
                ['provider' => $provider, 'msg' => $exception->getMessage()],
            );

            return ErrorResponse::json(
                $this->response,
                'PAYMENT_WEBHOOK_SIGNATURE_INVALID',
                'Webhook signature verification failed.',
                401,
            );
        } catch (GatewayUnavailable $exception) {
            log_message(
                'error',
                '[payment] webhook for unknown provider "{provider}".',
                ['provider' => $provider],
            );

            return ErrorResponse::json(
                $this->response,
                'PAYMENT_PROVIDER_UNKNOWN',
                'No payment provider adapter is configured for this webhook route.',
                404,
            );
        } catch (Throwable $failure) {
            log_message(
                'error',
                '[payment] webhook processing failed for provider "{provider}": {msg}',
                ['provider' => $provider, 'msg' => $failure->getMessage()],
            );

            return ErrorResponse::json(
                $this->response,
                'PAYMENT_WEBHOOK_FAILED',
                'Webhook could not be processed; it will be retried by the provider.',
                500,
            );
        }

        return $this->reply($outcome);
    }

    /**
     * JSON envelope from the outcome DTO (references + booleans only).
     */
    private function reply(WebhookOutcome $outcome): ResponseInterface
    {
        return $this->response->setJSON($outcome->toArray());
    }
}
