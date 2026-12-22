<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Exceptions;

use RuntimeException;

/**
 * The configured payment route (provider x currency) cannot carry this
 * checkout session's currency — refused at the PRE-ORDER preflight
 * (session-17 P0, PAY-002 capability seam) so NO order is placed, NO
 * payment attempt row exists, and the buyer receives an accurate,
 * buyer-safe reason instead of a doomed provider call.
 *
 * Refusal sources translated from the Payment module's capability seam:
 *   - UnsupportedCurrency: the currency is outside the marketplace set
 *     (IDR/USD) OR outside the configured provider's own capability
 *     set (e.g. PayPal x IDR — DEC-IDR-PAYMENT-ROUTE stays an OPEN
 *     owner decision; this refusal is the fail-closed half, never
 *     bypassed);
 *   - GatewayUnavailable: the configured provider id has no registered
 *     adapter (configuration mistake — the route is not payable at
 *     all).
 *
 * The message is BUYER-SAFE by construction: it names the currency,
 * states that no order was placed and nothing was charged, and directs
 * to support — never provider capability lists, internal ids beyond
 * the currency, or refusal internals (those stay in the log lane).
 *
 * @covers CHK-003 CHK-004 PAY-002
 */
final class PaymentRouteRefused extends RuntimeException
{
    public static function forUnsupportedCurrency(string $currency): self
    {
        return new self(sprintf(
            'Payment in %s is not available through the payment provider configured for this store. '
            . 'No order was placed and you have not been charged. Please contact support about paying in %s.',
            $currency,
            $currency,
        ));
    }

    public static function forUnavailableProvider(): self
    {
        return new self(
            'The payment provider is not available for this store right now. '
            . 'No order was placed and you have not been charged. Please try again later.',
        );
    }
}
