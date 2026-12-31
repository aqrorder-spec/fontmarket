# CommerceE2E Evidence Report (WO Phase 7 §10.3-2)

**Repository:** `aqrorder-spec/fontmarket` · **Branch:** `main`
**Suite:** `tests/commerce-e2e/` — `CommerceGoldenPathTest` · `CommerceFailureRecoveryTest` · `CommerceRefundAndRevocationTest` over `tests/_support/CommerceE2E/` (environment + boundary doubles), a named `CommerceE2E` phpunit suite, env-gated exactly like `MysqlConcurrency` (`FONTMARKET_MYSQL_*`) on the migrated MySQL 8.4 schema.

## 1. Exact evidence

| Item | Value (verified first-hand through the Actions jobs API this session) |
|---|---|
| Phase 4 code-carrying SHA | `30299aa7e276da458b3e4b45c80085b89aa6e158` — CI run `52813000795` completed/success (event push, attempt 1); job `PHP 8.4 / CI4 4.7` with the new `CommerceE2E suite` step success (43 s) + `commerce-e2e-evidence` artifact (junit + log, always-on) |
| Current re-execution | CI run `52839620894` @ `da47b6e56d99…` completed/success — the `CommerceE2E suite` step success inside the same job (read step by step this session); re-confirmed at every Phase 7 batch head (`52977593158` @ `f92a5ce`, `52980511562` @ `0308ced` — the suite step success in each, read step by step) |
| Local first-hand GREEN (Phase 4, observed before any push, SOLO) | **22 tests · 570 assertions · 2 skipped (owner-decision blocks) · 61 s** |
| Broad suites on the same tree | Tests 2,407 / 10,504 with 88 visible env-skips · Security 278/881 · MysqlConcurrency 66/2,803 · architecture 43/330 |
| CI-side printed counts | **Not quoted — the job-log endpoint is admin-gated (403); CI confirms the step conclusion, duration and the JUnit artifact; the first-hand counts are the local ones above** |

## 2. Journey coverage (§7.2 / §7.3)

- **Golden path (140 assertions, steps 1–26) through the production HTTP routes:** creator draft → upload intent + the two upload services → scan record → master link → pricing → submit → moderation approve → creator publish → outbox drain → public listing/detail → real MySQL FULLTEXT search → cart → checkout → confirm through the `fake` gateway boundary → correctly signed webhook over the real webhook route → intake/dedupe/attempt/`order.paid` → the actual `OutboxProcessor` on the production registry → Finance settlement + License entitlement + Notification mail + Analytics facts → library → download grant → streamed bytes (sha256, length, sanitized filename, no leaked object key, no stored presigned URL) → foreign buyer 403/404 → the step-25 single-instance counts.
- **Failure/recovery (13 lanes):** PayPal×IDR refused pre-order; unknown provider fail-closed; repeated confirm idempotent; crash window preserves the snapshot; duplicate webhook; return-capture-then-webhook; payment failure leaves the order unpaid and retryable; scanner unavailable/infected (bytes quarantined, never ready); storage outage; expired/replayed grant denied; outbox replay + expired lease; mail-outage boundary.
- **Refund/revocation (7 lanes):** two partial refunds reconcile cumulatively; duplicate refund event idempotent; over-refund and unpaid-order refusals; fulfilled-order refusal; revoked-entitlement read fail-closed; **two branches SKIPPED, visibly, on the open owner decisions DEC-012 (refund policy) and DEC-013 (license taxonomy) — the skip messages carry the decision ids.**

## 3. Mutation acceptance (§7.4 — probes run SOLO, each restore blob-verified)

| Production registration removed | Golden path |
|---|---|
| Finance `order.paid` (`Finance/Config/Services.php:170`) | RED at step 17 (settlement transaction) |
| License `order.paid` (`License/Config/Services.php:128`) | RED at step 18 (one entitlement per eligible item) |
| Notification email MAP loop (`Notification/Config/Services.php:124`) | RED at step 19 (buyer confirmation mail) |
| Analytics wildcard (`Analytics/Config/Services.php:97`) | RED at step 19 (analytics `order.paid` fact) |
| Search `catalog.product_published` (`Search/Config/Services.php:89`) | **survives by design** — `refreshProjection()` is the documented no-op marker of the live-table MVP search; the adapter-spy wiring lane (FL-101) is that subscription's standing proof |

## 4. Boundaries stated plainly (§7.4 quality gates)

- Faked at external provider boundaries only: the framework mail transport (`RecordingEmail`), the scanner binding and the storage transport where a failure lane asks for it; the payment gateway is the production `FakePaymentGateway` selected by `payment.provider` (it signs the webhook). Internal module repositories and event wiring are the production implementations.
- Not HTTP: the multipart file POST (CI4's test client cannot multipart — the Asset lanes' documented seam) and the master link (finding F-7: no production surface writes `product_assets`).
- Not exercised on purpose: coupon fixtures (§7.2 step 10 — no approved fixture policy), refund policy, revocation semantics (owner decisions).
- No production credentials required or used; all data isolated to the test database; no sleeps (fixed barriers/explicit waits).

## 5. Recorded findings carried by this evidence (recorded, never decided)

`F-1` (fixed, P0 — the committed ParseError on the buyer's only download-grant route; the CI syntax gate is its standing regression), `F-7` (P0-class product gap — no production link from an uploaded master to a product), `F-3` (P1 — success webhook on a `payment_failed` order answers 500 every delivery), `F-6` (P1/P2 — refund before the drain leaves the captured payment unsettled), `F-4` (P2 — email retry posture unreachable through the production wiring), `F-5` (P2 — delivered orders are not refundable through the command), `F-2` (observation — the ledger is a mirror model; classical double-entry equality is the owner's DEC-010 question), `F-8` (observation — `payment_failed` is terminal by the status machine).

## 6. Disposition

**The Commerce golden path is agent-side proven end-to-end on the real engine at two code SHAs first-hand: catalog publication to authorized buyer download, with the required failure/recovery and refund-mechanics lanes, mutation acceptance for the critical wiring, and zero production credentials.** The open halves are owner-side by design: DEC-012/DEC-013 (the two visibly skipped branches), the F-7 product surface, the live provider drills (PV-01/PV-02). No flow is claimed beyond `CI_PASS + integration on the real engine with fake provider boundaries` — see the flow matrix rows FL-107..FL-109.
