# DEPLOYMENT Runbook

First deploy and every release. Target: PHP 8.4 + MySQL 8.4 + Nginx/Apache
+ PHP-FPM. All commands run from the repository root unless noted.

## 1. Pre-deploy (per release, on the artifact)

```bash
# The exact dependency set the tests verified (ADR-0017)
composer install --no-dev --no-interaction

# Vendor drift gate (ADR-0014 first-boot probe)
php spark list > /dev/null && echo "install OK"
```

## 2. First deploy

1. **Code + env.** Deploy the tree; copy `env.example` to `.env` and set
   at minimum: `CI_ENVIRONMENT=production`, `database.*` (MySQL 8.4),
   `app.baseURL`, SMTP sender credentials.
2. **Schema.** Run the full migration chain (fails closed on any gap):

   ```bash
   php spark migrate --all
   ```

3. **Post-migrate gates** (the same chain CI runs; expected counts in
   `docs/runbooks/README.md`):

   ```bash
   php spark migrations:gate inventory   # 48 files / 19 namespaces (refreshed 2026-12-28, Wave C)
   php spark migrations:gate post        # 75 tables / 102 FK / 137 unique (refreshed 2026-12-28, Wave C)
   php spark migrations:gate pre         # must report "clean" on the NEXT deploy cycle
   ```

4. **Interim posture acknowledgment (ERN-6).** Production refuses to boot
   while the local-filesystem storage adapter + no-op scanner are bound,
   unless the deferral is explicitly acknowledged:

   ```bash
   # .env — ONLY while the S3/AV adapters are still deferred (ADR-0007)
   FONTMARKET_ACK_UNSAFE_POSTURE=1
   ```

   The acknowledgment is logged loudly on every boot; remove it the day
   the real adapters land.
5. **Production email configuration gate (FM-ST-12).** Production
   refuses to boot while the transactional sender is still the
   `no-reply@fontmarket.invalid` reserved placeholder or the SMTP
   transport is incomplete (protocol `smtp` with blank host/user/pass).
   Configure a verified real sender first:

   ```bash
   # .env — the real production email posture (values are owner secrets)
   email.fromEmail = 'no-reply@<verified-domain>'
   email.SMTPHost = <verified relay host>
   email.SMTPUser = <relay user>
   email.SMTPPass = <relay password>
   ```

   Interim deferral ONLY while real SMTP is still pending — logged
   loudly on every boot, independent from the ERN-6 storage/scanner
   acknowledgment:

   ```bash
   FONTMARKET_ACK_EMAIL_POSTURE=1
   ```

   SPF/DKIM/DMARC, envelope alignment, bounce handling and real
   delivery for the five template families remain OWNER-side release
   evidence (the re-audit gate); the boot gate only makes the
   placeholder impossible to ship silently.
6. **Seed the baseline roles** (OWNER decision on production data):

   ```bash
   php spark db seed RolePermissionSeeder
   ```

7. **Frontend assets**: `npm ci && npm run build` (Vite output to
   `public/build/`).

## 3. Every release

```bash
# 1. artifact + composer install (locked)
# 2. no pending migrations must be pre-existing:
php spark migrations:gate pre
# 3. apply:
php spark migrate --all
# 4. verify:
php spark migrations:gate post
# 5. cache: clear the per-host file cache after a release that touched
#    any cached seam (ADR-0018) — safest: always.
rm -rf writable/cache/*
```

## 4. Post-deploy smoke (5 minutes, OWNER)

- `GET /` renders the storefront; `GET /catalog/products` lists published
  products; `GET /catalog/collections` lists visible collections.
- Log in as each seeded role once (buyer/creator/moderator/admin).
- `tail -f writable/logs/log-*.log` while clicking — no `error` lines.

## Rollback

1. Point the release symlink back to the previous tree.
2. Schema: migrations are forward-only by design (append-only chain);
   a release that added migrations requires the BACKUP_RESTORE procedure
   for a full revert. Record which migrations the release added
   (`php spark migrations:gate inventory` diff) before deciding.
3. Clear the file cache (`rm -rf writable/cache/*`).
