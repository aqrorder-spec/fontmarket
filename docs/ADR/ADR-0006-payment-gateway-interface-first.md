# ADR-6: PaymentGatewayInterface + fake/sandbox adapters; provider choice remains TBD

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

PaymentGatewayInterface + fake/sandbox adapters; provider choice remains TBD.

## Rationale & consequences

1. DEC-006 is a Product+Finance decision - NOT made here (PRD 0.3 forbids inventing TBD business decisions).
2. FakeGateway powers tests/local; MidtransAdapter + XenditAdapter scaffolds config-selectable via Marketplace.activePaymentProviders (TBD default).
3. Webhook flow: verify signature/amount/currency, unique provider event id, idempotent transitions.

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
