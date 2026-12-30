# Global Architecture & Production-Readiness Source of Truth: `fontmarket`

Dokumen ini merupakan **Single Source of Truth (SSOT)** arsitektur sistem, aliran bisnis *end-to-end*, **Services Marketplace (Custom Font & Design Services)**, **Integration Hub & Public API**, **Default Website vs Custom Automation**, kontrol keamanan (*security guards*), strategi pengujian (*testing matrix*), dan gerbang verifikasi kesiapan produksi (*sanity & release gates*) untuk seluruh **28 modul domain** di dalam platform `fontmarket`.

---

## 1. Peta Interaksi Global 28 Modul (System Context & Event Flow)

Diagram berikut memperlihatkan bagaimana *request* dari **Storefront**, **Admin Dashboard**, dan **External API / Integration Partners** melewati lapisan keamanan kernel, berinteraksi dengan seluruh **28 modul domain** (termasuk **Services Marketplace**, **Integration**, **Developer / Public API**, dan **Localization / Multi-Currency**), lalu berkomunikasi secara asinkron melalui **Transactional Outbox**, **Integration Hub**, dan **Automation Engine**.

```mermaid
flowchart TB
    %% Actors
    Visitor([Visitor / Buyer / Creator])
    Admin([Admin / Moderator / Ops / Finance])
    DevPartner([Third-Party Apps / API Consumers])
    ExtGateway([Payment, Tax & FX Providers: PayPal / Tax / FX])
    ExtInfra([Infra: S3/MinIO, ClamAV, SMTP, External SaaS])

    %% Kernel & Security Boundary
    subgraph Kernel["Kernel & Security Boundary (CI4 4.7 / PHP 8.4)"]
        Posture["ProductionPostureGuard<br/>(Block Mock Payment, Noop Scanner & Unsafe Scripts)"]
        Router["Aggregator Router, Rate Limiter & Auth/RBAC Filters"]
        Services["Config\\Services<br/>(outbox, emailSender, auditWriter, eventBus)"]
    end

    %% Discovery, Content & Identity Modules
    subgraph Discovery["Discovery, Content & Identity (6 Modules)"]
        Identity["1. Identity<br/>(Auth, Profile, 2FA, One-Time Tokens)"]
        Catalog["2. Catalog<br/>(Font Products, Styles, Taxonomy, CacheAside)"]
        Search["3. Search<br/>(MySQL FULLTEXT / Currency-Aware Filters)"]
        Engagement["4. Engagement<br/>(Reviews, Reports, Wishlists)"]
        Content["5. Content / Blog<br/>(Articles, Font Showcases, Landing Pages, SEO)"]
        Localization["6. Localization / Multi-Currency<br/>(i18n, FX Rate Snapshots, Regional Pricing)"]
    end

    %% Creator, Asset & Services Marketplace
    subgraph Supply["Creator, Asset & Services Supply (3 Modules)"]
        Creator["7. Creator<br/>(Applications, Store Profile, Payout Profile)"]
        Asset["8. Asset<br/>(Upload Sessions, OTF/WebP Validator, Scanner)"]
        SvcMarket["9. Services Marketplace<br/>(Custom Font Gigs, Briefs, Milestones, Escrow)"]
    end

    %% Commerce, Marketing & Financial Core
    subgraph Commerce["Commerce, Growth & Financial Core (8 Modules)"]
        Cart["10. Cart<br/>(Items, Atomic Upsert, TTL Cleanup)"]
        Promotion["11. Promotion<br/>(Coupons, Atomic Slot Reservation)"]
        Marketing["12. Marketing<br/>(Campaigns, Affiliates, Referral, Lead Capture)"]
        Checkout["13. Checkout<br/>(Sessions, Deterministic Idempotency)"]
        Order["14. Order<br/>(Unified Digital & Service Order State Machine)"]
        Payment["15. Payment<br/>(Attempts, Capture, Webhooks, Escrow, Refunds)"]
        Finance["16. Finance<br/>(Double-Entry Ledger, Escrow Accounts, Payouts)"]
        Tax["17. Tax / Compliance<br/>(VAT/GST Calculation, Tax Invoices, W-8/W-9)"]
    end

    %% Fulfillment, Integration, Automation & Operations
    subgraph Fulfillment["Fulfillment, Integration, Automation & Ops (11 Modules)"]
        License["18. License<br/>(Templates, Order Entitlements, Custom IP Transfer)"]
        Delivery["19. Delivery<br/>(One-Time Grants, License Pack Filter, Stream)"]
        Support["20. Support / Dispute<br/>(Tickets, License & Service Escrow Disputes, SLA)"]
        Integration["21. Integration Hub<br/>(Connectors, Credential Vault, Inbound/Outbound Hooks)"]
        PublicAPI["22. Developer / Public API<br/>(Scoped API Keys, OAuth2, Quotas, Webhooks)"]
        Notification["23. Notification<br/>(Transactional Outbox, Templates, Email)"]
        Automation["24. Automation<br/>(Default Website Flows + Custom Rule Builder)"]
        Analytics["25. Analytics<br/>(PII-Scrubbed Events, Attribution, Funnels)"]
        Operations["26. Operations<br/>(Schedulers, Healthchecks, Queues, Maintenance)"]
        Audit["27. Admin & Audit<br/>(RBAC, Moderation, Scrubbed Audit Log)"]
        Settings["28. Settings<br/>(Runtime Config, Feature Flags & Cache)"]
    end

    %% Connections
    Visitor --> Posture --> Router
    Admin --> Posture --> Router
    DevPartner --> Posture --> Router
    ExtGateway -->|Server-to-Server Webhook| Router

    Router --> Identity & Catalog & Search & Engagement & Content & Localization
    Router --> Creator & Asset & SvcMarket
    Router --> Cart & Promotion & Marketing & Checkout & Order & Payment & Tax
    Router --> Delivery & Support & Integration & PublicAPI & Audit & Settings & Operations

    Asset <--> ExtInfra
    Payment <--> ExtGateway
    Tax <--> ExtGateway
    Localization <--> ExtGateway
    Payment -->|Settle / Escrow / Refund| Order
    Payment -->|Ledger & Payout| Finance
    Order -->|Issue Entitlement / IP License| License
    SvcMarket -->|Milestone Acceptance| Payment
    SvcMarket -->|Deliverable Upload| Asset
    License --> Delivery
    Delivery <--> ExtInfra
    Support --> Order & Payment & SvcMarket
    PublicAPI --> Catalog & Order & License & Integration

    %% Transactional Outbox, Integration, Automation & Audit
    Commerce & Supply & Engagement & Content & Support -.->|Same DB Txn| Services
    Services --> Notification
    Services --> Automation
    Services --> Integration
    Services --> Audit
    Services --> Analytics
    Automation --> Notification & Integration
    Integration <--> ExtInfra
    Operations --> Automation & Notification & Integration & Cart & Order & Asset & Delivery
    Notification -->|SMTP / Mailpit| ExtInfra
```

---

## 2. Alur Storefront, Content/Blog, Marketing, Localization & Catalog Moderation

Mencakup modul: **`Identity`**, **`Content / Blog`**, **`Marketing`**, **`Localization / Multi-Currency`**, **`Creator`**, **`Catalog`**, **`Search`**, dan **`Engagement`**.

* **Invarian Domain & Kontrol Keamanan:**
  * **`AUTH-001`:** Konsumsi token verifikasi email dan reset kata sandi wajib bersifat atomik (`UPDATE ... SET consumed_at = NOW() WHERE token_hash = ? AND consumed_at IS NULL AND expires_at >= NOW()`).
  * **`CNT-001` & `CNT-002` (Content / Blog):** Konten editorial (artikel blog, *type specimen showcase*, halaman SEO) wajib melalui sanitasi HTML ketat (anti-XSS), validasi slug unik, jadwal publikasi deterministik (`published_at <= NOW()`), serta invalidasi cache halaman saat diperbarui atau di-*unpublish*.
  * **`LOC-001` & `LOC-002` (Localization / Multi-Currency):** Konversi harga menggunakan tabel kurs ter-versi (`fx_rate_snapshots`) yang di-*cache* secara deterministik; saat *checkout* dimulai, nilai kurs dikunci (*rate lock*) agar tidak terjadi selisih pembulatan antara tampilan *cart*, *gateway*, dan *ledger*.
  * **`MKT-004` & `MKT-005` (Marketing & Attribution):** Pelacakan *UTM/referral/affiliate* disanitasi dan disimpan sebagai atribut sesi bebas PII; komisi *affiliate* hanya sah dihitung pada *order* berstatus `paid`/`completed` dan otomatis dibatalkan jika terjadi *refund*.
  * **`CRT-001` & `CRT-002`:** Pengajuan aplikasi *creator* diserialisasi per `user_id` dalam transaksi database; keputusan moderator (`Approve` / `Reject`) mengunci baris aplikasi dengan `SELECT ... FOR UPDATE` dan membuat profil *creator*, *outbox event*, serta *audit log* secara atomik.
  * **`CAT-001`:** Setiap perubahan visibilitas produk (termasuk *suspend* oleh moderator) wajib melakukan invalidasi cache (`CATALOG_PRODUCTS` dan `COLLECTIONS`) secara konsisten.

```mermaid
sequenceDiagram
    autonumber
    actor User as Visitor / Creator
    participant CNT as Content, Marketing & Localization
    participant ID as Identity Module
    participant CR as Creator Module
    participant CAT as Catalog & Search
    participant ADM as Admin Moderation
    participant OUT as Outbox & Audit

    %% Content Discovery, Localization & Marketing Attribution
    User->>CNT: Visit Storefront / Blog (?lang=id&currency=IDR&utm_source=...)
    Note over CNT: [CNT-001] Render Sanitized HTML + SEO Meta<br/>[LOC-001] Resolve Active Locale & FX Snapshot<br/>[MKT-004] Capture PII-Free Attribution Cookie/Session
    CNT-->>User: Display Localized Fonts, Pricing & Editorial Content

    %% Identity & Creator Application
    User->>ID: Register / Verify Email / Reset Password
    Note over ID: [AUTH-001] Atomic UPDATE consumed_at IS NULL
    User->>CR: Submit Creator Application
    Note over CR: [CRT-002] Serialize per user_id in DB Txn
    ADM->>CR: DecideApplication (Approve / Reject)
    Note over CR,OUT: [CRT-001] FOR UPDATE lock -> Provision Profile + Outbox + Audit

    %% Catalog Publishing & Moderation
    User->>CAT: Create / Submit Product + License Options + Pricing (with Ready Assets)
    ADM->>CAT: Approve Product
    CAT->>CAT: Update Status = Published & Invalidate CacheAside
    CAT-->>User: Visible in Public Catalog, Blog Embeds & MySQL FULLTEXT Search

    opt Product Suspended by Moderator
        ADM->>CAT: SuspendProduct
        Note over CAT: [CAT-001] Wajib invalidate CATALOG_PRODUCTS & COLLECTIONS
    end
```

---

## 3. Atomic Upload Management Workflow (`Asset` Module)

Mencakup siklus hidup pengelolaan aset font, *preview*, maupun *custom service deliverables* secara atomik dari inisiasi sesi, unggah biner, validasi *magic-byte*, pemindaian antivirus dengan pembersihan *temporary file*, sinkronisasi dua *state machine* (`AssetUploadSession` & `AssetVersion`), hingga *recovery worker* dan *TTL purge*.

* **Invarian Domain & Kontrol Keamanan:**
  * **`DB-FK-001`:** Relasi `asset_upload_sessions.asset_version_id` terikat *Foreign Key* ke `asset_versions.id`.
  * **`STR-003`:** Batas waktu sesi (`expires_at >= NOW()`) ditegakkan saat `complete()` dan *scheduled purge*.
  * **`ASSET-VAL-001` & `ASSET-VAL-002`:** Validasi *magic-byte* ganda untuk `.otf` (`0x00010000` TrueType & `0x4F54544F` / `OTTO` CFF) serta verifikasi header lengkap WebP (`RIFF` + ukuran + FourCC `WEBP`).
  * **`STR-001`, `STR-004` & `STR-007`:** Pemblokiran `NoopAssetScanner` di *production*, pemaksaan HTTPS pada S3, serta penghapusan wajib file sementara (`unlink()`) di blok `finally` pasca-scan `clamd`.
  * **`STR-002` & `OPS-003`:** *Atomic conditional claim* pada sesi upload dan penyatuan perubahan status `UploadSession` + `AssetVersion` dalam **satu transaksi database**.

```mermaid
sequenceDiagram
    autonumber
    actor Creator
    participant CTRL as CreatorAssetsController
    participant AS as Asset Application Service
    participant DB as MySQL (UploadSession & AssetVersion)
    participant S3 as Storage Adapter (MinIO / S3 HTTPS)
    participant AV as Scanner (Clamd / Antivirus)
    participant CRON as Recovery & Purge Workers

    %% 1. Session Initiation
    Creator->>CTRL: POST /creator/assets/initiate (product_id, filename, mime, size)
    CTRL->>AS: InitiateUploadSession
    AS->>DB: BEGIN TXN -> Insert AssetVersion (draft) & UploadSession (initiated, TTL 24h)
    Note over DB: [DB-FK-001] asset_version_id terikat FK ke asset_versions.id
    DB-->>AS: COMMIT -> Return session_ref & upload_target
    AS-->>Creator: 201 Created (session_ref)

    %% 2. Binary Upload & Complete Handshake
    Creator->>S3: Upload File Bytes (Direct / Multipart Staging)
    Creator->>CTRL: POST /creator/assets/{session_ref}/complete
    CTRL->>AS: CompleteUploadSession(session_ref, owner_id)

    %% 3. Atomic Claim & TTL Guard
    AS->>DB: Atomic Claim:<br/>UPDATE asset_upload_sessions<br/>SET status = 'processing', lease_until = NOW() + 5m<br/>WHERE ref = ? AND owner_id = ? AND status = 'initiated' AND expires_at >= NOW()
    Note over DB: [STR-003] Tolak jika expired atau sudah diklaim request paralel
    alt affected_rows == 0
        DB-->>AS: Claim Failed (Expired / Duplicate Request)
        AS-->>Creator: 409 Conflict / 410 Gone
    else affected_rows == 1
        %% 4. Size & Magic-Byte Content Validation
        AS->>S3: headObject(staging_key) -> Check Size <= Max Limit
        Note over AS,S3: [STR-005] Cek metadata ukuran sebelum baca bytes ke RAM
        AS->>S3: withLocalReadablePath(staging_key)
        activate S3
        Note over S3: Download ke temp file (jika remote S3) dalam blok try/finally

        AS->>AS: Validate Magic-Bytes & Structure
        Note over AS: [ASSET-VAL-001] .otf terima 00010000 (TTF) & OTTO (CFF)<br/>[ASSET-VAL-002] .webp wajib cek RIFF + FourCC 'WEBP'

        %% 5. Antivirus Scan
        AS->>AV: scan(localTempPath)
        Note over AV: [STR-001] Clamd real scan (Noop ditolak di Production)
        AV-->>AS: ScanResult (PASSED / INFECTED)

        S3->>S3: finally { if (isTemp) unlink(localTempPath) }
        Note over S3: [STR-004] Dijamin bersih meski validator/scanner melempar exception
        deactivate S3

        %% 6. Atomic Dual-State Commit
        alt Validation PASSED & Scan PASSED
            AS->>S3: Promote/Move Object -> Permanent Storage Key
            AS->>DB: BEGIN TXN (Single Atomic Commit)
            Note over DB: [STR-002] Kedua state machine harus berubah bersama
            AS->>DB: UPDATE asset_upload_sessions SET status = 'completed' WHERE id = ? AND status = 'processing'
            AS->>DB: UPDATE asset_versions SET status = 'ready', object_key = ?, checksum = ? WHERE id = ?
            AS->>DB: Append Outbox & Audit Log
            AS->>DB: COMMIT (3-State Verification)
            AS-->>Creator: 200 OK (AssetVersion Ready)
        else Validation FAILED or Virus INFECTED
            AS->>S3: Delete Staging Object
            AS->>DB: BEGIN TXN
            AS->>DB: UPDATE asset_upload_sessions SET status = 'failed', failure_reason = ?
            AS->>DB: UPDATE asset_versions SET status = 'rejected'
            AS->>DB: COMMIT
            AS-->>Creator: 422 Unprocessable Entity (Rejected)
        end
    end

    %% 7. Background Recovery & Expired Purge
    par Recovery Worker (asset:process-queue)
        CRON->>DB: Atomic Claim Stale Processing:<br/>UPDATE asset_upload_sessions SET lease_until = NOW() + 5m<br/>WHERE status = 'processing' AND lease_until < NOW()
        Note over CRON: [OPS-003] Hanya worker yang mendapat claim yang melanjutkan proses
    and Cleanup Scheduler (asset:purge-expired)
        CRON->>DB: DELETE FROM asset_upload_sessions<br/>WHERE status IN ('initiated', 'uploading') AND expires_at < NOW()
        Note over CRON: [STR-003] Re-check expiry secara atomik + bersihkan orphan staging object
    end
```

---

## 4. Services Marketplace Workflow (`Services Marketplace` + `Asset` + `Payment` + `Finance` + `License`)

Modul **`Services Marketplace`** memfasilitasi transaksi jasa kreatif berbasis *foundries/creators* (seperti *Custom Typeface Design*, *Bespoke Logotype & Lettering*, *Font Hinting/Kerning Engineering*, dan *Exclusive License Buyout*) dengan mekanisme **Escrow Ledger** yang aman:

* **Invarian & Kontrol Keamanan Services Marketplace (`SVC-001`..`SVC-005`):**
  * **`SVC-001` (Brief, Proposal & Scope Lock):** Paket jasa (*Service Gig*) atau penawaran kustom (*Custom Proposal*) mengunci ruang lingkup (*deliverable formats*, jumlah revisi, *timeline*, dan tipe transfer hak kekayaan intelektual/IP) ke dalam `service_contract_snapshot` saat *checkout*.
  * **`SVC-002` (Escrow Custody Ledger):** Dana pembayaran jasa ditahan di akun *escrow* terisolasi (`escrow:CURRENCY`) pada modul **`Finance`** (`FIN-SCHEMA-001`)—**tidak langsung** masuk ke saldo *available* *creator* sebelum *milestone* disetujui *buyer* atau *auto-release* SLA tercapai.
  * **`SVC-003` (Deliverable Scanning & Watermarked Preview):** Setiap pengiriman hasil kerja (*milestone submission*) wajib melewati *pipeline* modul **`Asset`** (validasi *magic-byte* & *scan* ClamAV). File *preview/proof* dapat diunduh selama *review*, sedangkan *master source/font files* terkunci hingga *milestone* di-*approve*.
  * **`SVC-004` (Atomic Milestone Release & Revision Cap):** Persetujuan *milestone* menggunakan *row lock* (`SELECT ... FOR UPDATE`) untuk memindahkan dana dari akun `escrow` ke `creator_available` (dikurangi *platform commission* & *tax*), sekaligus menerbitkan sertifikat lisensi/transfer IP pada modul **`License`**. Permintaan revisi dibatasi oleh `max_revisions` yang terkunci di kontrak.
  * **`SVC-005` (Escrow Dispute Freeze & Split Resolution):** Jika *buyer* membuka sengketa (`Support / Dispute`), status kontrak berubah ke `disputed` sehingga *auto-release timer* dibekukan; resolusi admin dapat mengeksekusi *full refund*, *full release*, atau *split settlement* secara atomik dalam satu transaksi *double-entry*.

```mermaid
sequenceDiagram
    autonumber
    actor Buyer
    actor Creator
    participant SVC as Services Marketplace
    participant PAY as Payment & Checkout
    participant FIN as Finance (Escrow Ledger)
    participant ASSET as Asset Pipeline (ClamAV)
    participant LIC as License & Delivery

    %% 1. Brief, Proposal & Escrow Funding
    Buyer->>SVC: Request Custom Service / Select Service Gig + Milestones
    Creator->>SVC: Submit Binding Proposal (Milestones, Revisions, IP Terms)
    Buyer->>PAY: Checkout & Pay Service Contract (Escrow Funding)
    PAY->>FIN: RecordEscrowDeposit (Debit Gateway -> Credit escrow:USD)
    Note over FIN: [SVC-002] Dana terkunci di Escrow Account, bukan saldo Creator
    FIN-->>SVC: Contract Funded -> Status = active

    %% 2. Milestone Execution & Deliverable Submission
    Creator->>ASSET: Upload Milestone Deliverable (.otf/.ttf/.woff2/.zip)
    Note over ASSET: [STR-001/004] Magic-byte & ClamAV Scan wajib lulus
    ASSET-->>Creator: Deliverable Asset Ready
    Creator->>SVC: Submit Milestone Deliverable (milestone_id, asset_version_id)
    SVC-->>Buyer: Notify Deliverable Ready for Review

    %% 3. Review, Revision or Atomic Escrow Release
    alt Buyer Requests Revision (revision_count < max_revisions)
        Buyer->>SVC: Request Revision (Feedback Notes)
        Note over SVC: [SVC-004] Increment revision_count atomically
        SVC-->>Creator: Status = revision_requested
    else Buyer Approves Milestone (or Auto-Release SLA Reached)
        Buyer->>SVC: Approve Milestone
        activate SVC
        SVC->>FIN: BEGIN TXN -> Lock Contract & Milestone (FOR UPDATE)
        Note over SVC,FIN: [SVC-004] Atomic Escrow Release: Debit escrow:USD -> Credit creator_available + platform_fee
        SVC->>LIC: Issue Custom Service License / IP Transfer Certificate
        SVC->>SVC: Update Milestone = approved & Unlock Final Master Files
        SVC->>FIN: COMMIT + Append Outbox & Audit
        deactivate SVC
        SVC-->>Buyer: Master Deliverables & IP Certificate Unlocked
        Buyer->>LIC: Download Master Pack via One-Time Grant [DEL-001]
    else Buyer Raises Dispute
        Buyer->>SVC: Open Escrow Dispute -> Freeze Auto-Release Timer [SVC-005]
    end
```

---

## 5. Alur Checkout, Tax, Payment, Settlement & Refund (Critical Money Path)

Mencakup modul: **`Cart`**, **`Promotion`**, **`Marketing`**, **`Localization`**, **`Checkout`**, **`Tax / Compliance`**, **`Order`**, **`Payment`**, dan **`Finance`**.

* **Invarian Finansial & Idempotensi:**
  * **`CHK-001` & `PAY-001`:** Transisi status sesi *checkout* bersifat atomik (`initiated` $\rightarrow$ `confirming`), sedangkan inisiasi pembayaran memakai *deterministic idempotency key* (`CheckoutSessionId + AttemptSeq`).
  * **`MKT-001` & `MKT-002`:** Kupon memvalidasi kesesuaian mata uang (`coupon.currency == cart.currency`) dan mereservasi kuota pemakaian dengan *row lock* atomik saat konfirmasi *checkout*.
  * **`TAX-001` & `LOC-002`:** Nilai tukar (`fx_rate_snapshot`) dan perhitungan pajak (VAT/GST/PPN digital) dikunci ke dalam `order_totals` saat *checkout* dan dicatat terpisah pada *ledger* (tidak tercampur dengan *net creator royalty*).
  * **`PAY-003`..`007` & `DB-PAY-001`:** *Mock/Fake payment gateway* diblokir total pada *environment* produksi; *capture* PayPal dieksekusi di sisi server; pemrosesan *webhook* (`payment_succeeded` maupun `payment_failed`) menggunakan *row lock* yang sama (`SELECT ... FOR UPDATE`) serta *unique constraint* `(provider, provider_event_id)` dan `(provider, provider_refund_id)`.
  * **`FIN-SCHEMA-001`..`003`:** Akun platform dan escrow memiliki `account_key` unik dan *non-null* (mis. `platform:USD`, `escrow:USD`), dan setiap entri *ledger* terikat *unique business-source anchor* (`(order_id, 'settlement')` atau `refund_ref`).

```mermaid
sequenceDiagram
    autonumber
    actor Buyer
    participant CART as Cart, Promo & Marketing
    participant CHK as Checkout, Localization & Tax
    participant ORD as Order Module
    participant PAY as Payment Module
    participant GW as Gateway (PayPal / Mock)
    participant FIN as Finance Ledger
    participant LIC as License & Outbox

    %% Cart & Checkout Confirmation
    Buyer->>CART: Add Digital Font / Service Item + Apply Coupon + Attach Attribution
    Note over CART: [CART-002] Atomic quantity upsert<br/>[MKT-002] Validate Coupon Currency == Cart Currency
    Buyer->>CHK: ConfirmCheckout (Billing Country / Tax ID)
    activate CHK
    Note over CHK: [CHK-001] Atomic UPDATE status='initiated' -> 'confirming'
    CHK->>CHK: Lock FX Rate [LOC-002] & Calculate Tax Snapshot [TAX-001]
    CHK->>CART: Reserve Coupon Slot (Atomic Row Lock)
    Note over CART: [MKT-001] Cegah usage_limit terlampaui saat paralel
    CHK->>ORD: PlaceOrder (Idempotency Key = CheckoutSessionId)
    CHK->>PAY: InitiatePayment (Deterministic Key = CheckoutSessionId + AttemptSeq)
    Note over PAY: [PAY-001] Cegah sesi pembayaran ganda saat retry
    PAY->>GW: Create Order (intent=CAPTURE)
    GW-->>PAY: Redirect / Approval URL
    CHK->>CHK: Commit Txn (3-State Check) -> Status = Confirmed
    deactivate CHK
    CHK-->>Buyer: Redirect to Payment Gateway

    %% Buyer Approval & Server-Side Capture
    Buyer->>GW: Approve Payment
    GW-->>Buyer: Return to Callback URL
    Buyer->>PAY: Trigger Capture (Server-Side)
    Note over PAY,GW: [PAY-005] POST /v2/checkout/orders/{id}/capture<br/>Validasi Ownership, Amount & Currency

    %% Asynchronous Webhook & Settlement
    GW->>PAY: Webhook (payment_succeeded / payment_failed)
    Note over PAY: [PAY-004/007] Reject Fake Gateway if ENV == production<br/>[DB-PAY-001] Unique (provider, provider_event_id)
    activate PAY
    PAY->>PAY: SELECT ... FOR UPDATE on payment_attempts
    Note over PAY: [PAY-003] Baik succeeded maupun failed wajib pakai lock sama
    alt Event = payment_succeeded
        PAY->>ORD: MutateOrderStatus (pending_payment -> paid) [ORD-001]
        PAY->>FIN: RecordOrderSettlement (Platform Fee + Creator Net / Escrow + Tax Liability)
        Note over FIN: [FIN-SCHEMA-001/002] Unique account_key (platform:USD / escrow:USD)<br/>& Unique Business Anchor (order_id, 'settlement')
        PAY->>LIC: Append Outbox (IssueEntitlements / ActivateService + Tax Invoice + Events)
        PAY->>PAY: 3-State Commit Verification [TXN-001]
    else Event = payment_failed
        PAY->>ORD: MutateOrderStatus (pending_payment -> payment_failed)
    end
    deactivate PAY

    %% Refund Flow
    opt Admin / Dispute / Webhook Refund
        PAY->>PAY: Lock Order/PaymentTx + Hitung SUM(refunds)
        Note over PAY: [PAY-002/006] Tolak jika new_refund > (paid_total - sum_refunded)<br/>Enforce Unique (provider, provider_refund_id)
        PAY->>FIN: RecordRefundAdjustment (Business Anchor: refund_ref)
    end
```

---

## 6. State Machine Transisi Inti (Order, Service Milestone, Payout & Dispute)

Diagram *state machine* ini menegaskan aturan **Single Serialization Point** (`ORD-001`, `SVC-004`, `FIN-001`..`003`, `SUP-001`) di mana setiap transisi hanya sah jika dilakukan melalui *conditional update* (`WHERE status = expected_status`) atau `SELECT ... FOR UPDATE` di dalam transaksi database.

```mermaid
stateDiagram-v2
    direction LR

    state "Order Lifecycle (ORD-001)" as OrderSM {
        [*] --> pending_payment : PlaceOrder
        pending_payment --> paid : payment_succeeded (Lock)
        pending_payment --> payment_failed : payment_failed (Lock)
        pending_payment --> expired : Scheduler order:expire (Lock)
        pending_payment --> cancelled : User/Admin Cancel (Lock)
        paid --> fulfilled : Entitlements / Service Activated
        fulfilled --> completed : Delivery / Milestones Confirmed
        paid --> partially_refunded : Partial Refund (SUM <= Paid)
        partially_refunded --> refunded : Full Cumulative Refund
        paid --> refunded : Full Refund [LIC-001: Revoke Policy]
    }

    state "Service Contract & Milestone (SVC-004)" as ServiceSM {
        [*] --> draft_proposal : Brief Submitted
        draft_proposal --> funded_escrow : Payment Settled (Escrow)
        funded_escrow --> in_progress : Creator Starts Work
        in_progress --> submitted_review : Deliverable Ready (ClamAV OK)
        submitted_review --> revision_requested : Buyer Revision (<= Max)
        revision_requested --> submitted_review : Resubmit Deliverable
        submitted_review --> milestone_approved : Buyer Approve / Auto-Release
        submitted_review --> disputed : Escalate to Support (Freeze Timer)
        milestone_approved --> contract_completed : All Milestones Released
    }

    state "Creator Payout Lifecycle (FIN-001..003)" as PayoutSM {
        [*] --> requested : Creator Request Payout
        requested --> approved : Admin Approve (RBAC)
        approved --> processing : Atomic Claim (1 Worker Only)
        processing --> processed : Record Ledger + Outbox + Audit (Same Txn)
        processing --> failed : Transfer Rejected (Rollback / Compensate)
        processed --> reconciled : Bank / Provider Settlement Verified
    }

    state "Support & Dispute Lifecycle (SUP-001)" as SupportSM {
        [*] --> open : Buyer / Creator Ticket
        open --> investigating : Agent Assigned (Lock)
        investigating --> awaiting_user : Request Evidence
        awaiting_user --> investigating : User Reply
        investigating --> resolved_refund : Guarded Refund / Escrow Split
        investigating --> closed : Resolved / Rejected
    }
```

---

## 7. License-Based Download Management & File/Pack Packaging Workflow (`License` + `Delivery` + `Asset`)

Diagram ini memodelkan aturan pengemasan file (*font pack* maupun *custom service deliverables*) dan pembatasan akses berdasarkan *license tier* yang dibeli pada *order*, sekaligus menegakkan seluruh kontrol keamanan distribusi aset:

* **Matriks Hak Akses Berdasarkan Order License (`License` Module):**
  * **Desktop / Print License:** Mengizinkan format desktop (`OTF`, `TTF`) + dokumen PDF EULA/Specimen; memblokir `WOFF`/`WOFF2` dan *source* master.
  * **Webfont License:** Mengizinkan format web (`WOFF`, `WOFF2`, CSS `@font-face` kit) + EULA; memblokir file instalasi desktop (`OTF`/`TTF`) bila tidak dibundel.
  * **Commercial / Extended / Complete Family Pack:** Mengizinkan seluruh format (`OTF`, `TTF`, `WOFF`, `WOFF2`), seluruh *font styles/weights* dalam *family pack* tersebut, serta *variable font* (jika tersedia).
  * **Single Style vs Full Family Pack:** Membatasi `asset_version_id` yang masuk ke paket unduhan hanya pada *style* yang dibeli pada `order_items.license_option_id`.
  * **Custom Service / Exclusive IP Buyout:** Membuka *master deliverables* (`.glyphs`, `.ufo`, `.otf`, `.ttf`, `.woff2`) beserta **Sertifikat Pengalihan Hak Cipta / Custom License** hanya setelah *milestone* terkait berstatus `milestone_approved`.
* **Kontrol Keamanan & Operasional:**
  * **`LIC-001` & `SET-002`:** Validasi status *entitlement* aktif (bukan `revoked` akibat *full refund* atau *dispute*) serta pembacaan konfigurasi dinamis `downloadAttemptLimit` & `downloadUrlTtlSeconds` dari `SettingsService`.
  * **`STR-006`:** Reservasi atomik kuota *rolling 24-hour download limit* saat menerbitkan *grant* (mencegah *request* paralel melewati batas).
  * **`DEL-001` & `DEL-002`:** Penebusan *grant* satu kali secara atomik (`WHERE status = 'issued' AND expires_at >= NOW()`), penyimpanan SHA-256 *digest* URL di database (bukan *bearer URL* mentah), dan pembuatan sertifikat EULA/IP dinamis bertanda nomor *order* & nama *buyer*.
  * **`STR-005`:** Validasi ukuran objek/pack dari metadata sebelum alokasi memori, serta *streaming* terkompresi (*on-the-fly ZIP stream* $\le 50\text{ MiB}$) tanpa memuat keseluruhan *pack* ke RAM.

```mermaid
sequenceDiagram
    autonumber
    actor Buyer
    participant DL_CTRL as DownloadsController
    participant LIC as License & Policy Engine
    participant SET as SettingsService (Runtime)
    participant DB as MySQL (Entitlements & Grants)
    participant ASSET as Asset & Pack Manifest
    participant S3 as Storage Adapter (S3 / MinIO)

    %% 1. Request Download & License/Order Verification
    Buyer->>DL_CTRL: POST /library/orders/{order_ref}/items/{item_id}/download<br/>(requested_pack_type / style_selection)
    DL_CTRL->>LIC: AuthorizeAndResolvePack(buyer_id, order_ref, item_id)

    LIC->>DB: Fetch Order + OrderItem + LicenseEntitlement (Lock / Consistent Read)
    Note over LIC,DB: [LIC-001] Pastikan Order status IN ('paid','fulfilled','completed')<br/>dan Entitlement status == 'active' (Tolak jika 'revoked' pasca-refund)

    alt Entitlement Revoked / Order Unpaid / Wrong Owner
        LIC-->>DL_CTRL: 403 Forbidden (License Inactive or Revoked)
        DL_CTRL-->>Buyer: 403 Access Denied
    else Entitlement Active
        %% 2. Resolve Allowed Formats & Styles per License Tier
        LIC->>LIC: Evaluate LicenseTier & PackRules(license_option_id)
        Note over LIC: Rule Matrix:<br/>1. Desktop License -> Allow [.otf, .ttf] + EULA PDF (Deny .woff/.woff2)<br/>2. Webfont License -> Allow [.woff, .woff2, .css] + EULA PDF (Deny .otf/.ttf)<br/>3. Extended / Full Pack -> Allow All Ready Formats + All Family Styles<br/>4. Single Style Option -> Filter hanya asset_version_id milik style terpilih<br/>5. Custom Service Buyout -> Allow Master Source + IP Transfer Cert (if Milestone Approved)

        LIC->>ASSET: Query Ready AssetVersions matching AllowedFormats & AllowedStyles
        ASSET-->>LIC: Filtered AssetManifest[] + TotalByteSize + LicenseCertificateData

        alt Requested Format/Style Not Covered by License Tier
            LIC-->>DL_CTRL: 403 Forbidden (Upgrade License Required for Format/Pack)
            DL_CTRL-->>Buyer: 403 Pack Not Permitted by License
        else Manifest Valid & Permitted
            %% 3. Enforce Rolling Download Attempt Limit Atomically
            LIC->>SET: Read Runtime Config (downloadAttemptLimit, downloadUrlTtlSeconds)
            Note over LIC,SET: [SET-002] Baca settings dinamis, bukan konstanta mati

            LIC->>DB: BEGIN TXN -> Lock Entitlement Row (SELECT ... FOR UPDATE)
            LIC->>DB: Count Grants in Rolling 24h Window
            Note over LIC,DB: [STR-006] Serialisasi pengecekan kuota agar request paralel tidak tembus limit

            alt AttemptCount >= downloadAttemptLimit (when limit > 0)
                DB-->>LIC: ROLLBACK -> Rate/Attempt Limit Exceeded
                LIC-->>DL_CTRL: 429 Too Many Requests
                DL_CTRL-->>Buyer: 429 Download Limit Reached
            else Quota Available
                LIC->>DB: INSERT download_grants (status='issued', pack_manifest_json, url_digest, expires_at)
                Note over DB: [DEL-002] Simpan SHA-256 url_digest, BUKAN bearer presigned URL mentah
                DB-->>LIC: COMMIT -> Return grant_token
                LIC-->>DL_CTRL: GrantIssued(grant_token, expires_at)
                DL_CTRL-->>Buyer: 200 OK (One-Time Download Grant URL)
            end
        end
    end

    %% 4. Redeem Grant & Stream Filtered License Pack
    Buyer->>DL_CTRL: GET /downloads/redeem/{grant_token}
    DL_CTRL->>DB: Atomic Redeem Claim:<br/>UPDATE download_grants SET status = 'redeemed', redeemed_at = NOW()<br/>WHERE token_hash = ? AND buyer_id = ? AND status = 'issued' AND expires_at >= NOW()
    Note over DB: [DEL-001] Hanya 1 request paralel yang mendapat affected_rows == 1

    alt affected_rows == 0
        DB-->>DL_CTRL: Claim Rejected (Already Redeemed / Expired)
        DL_CTRL-->>Buyer: 410 Gone / 403 Forbidden
    else affected_rows == 1
        DL_CTRL->>S3: headObject() for each Asset in pack_manifest_json
        Note over DL_CTRL,S3: [STR-005] Hitung total ukuran pack dari metadata SEBELUM baca bytes ke RAM

        alt TotalPackBytes > PROXIED_MAX_BYTES (50 MiB)
            DL_CTRL-->>Buyer: 413 Payload Too Large / Fallback Short-Lived Presigned Bundle
        else TotalPackBytes <= 50 MiB
            DL_CTRL->>DL_CTRL: Generate Personalized EULA / IP Certificate (Order #, Buyer Name, Scope)
            loop For Each Permitted Asset in License Pack (Chunked Stream)
                DL_CTRL->>S3: openReadStream(asset.object_key)
                S3-->>DL_CTRL: Stream Chunks (8KB-64KB buffer)
                DL_CTRL-->>Buyer: Write Entry into On-The-Fly ZIP Stream
            end
            DL_CTRL-->>Buyer: Finish ZIP Stream (200 OK, Content-Disposition: attachment)
        end
    end
```

---

## 8. Integration Hub, Developer Public API & Automation Engine (Default vs Custom)

Mencakup modul: **`Integration Hub`**, **`Developer / Public API`**, **`Automation`**, **`Operations`**, **`Notification`**, **`Analytics`**, **`Settings`**, dan **`Admin`**.

### 8.1 Integration Hub & Developer / Public API (`INT-001`..`INT-004`, `API-001`..`API-004`)

1. **Integration Hub (`Integration` Module):**
   * **Encrypted Credential Vault (`INT-001`):** Seluruh *API secret*, *OAuth refresh token*, dan *webhook signing secret* untuk konektor eksternal (CRM, Email Marketing/ESP, Cloud Storage, Accounting/ERP, Slack/Discord Ops Alerts) dienkripsi menggunakan `encryption.key` (`OPS-002`) dan tidak pernah dicetak ke log maupun respons API.
   * **Inbound Connector Webhooks (`INT-002`):** Verifikasi *HMAC signature* & *timestamp tolerance* ($\pm 300\text{ detik}$ anti-*replay*) sebelum *event* eksternal diteruskan ke domain internal.
   * **Outbound Event Sync & Circuit Breaker (`INT-003`):** Pengiriman *event* ke aplikasi terintegrasi menggunakan *idempotency key* `(connector_id, event_id)`, batas waktu koneksi ketat ($\le 5\text{ detik}$), *SSRF blocklist*, serta *circuit breaker* otomatis bila konektor eksternal mengalami gangguan beruntun.
2. **Developer / Public API (`PublicAPI` Module):**
   * **Scoped Token & OAuth2 (`API-001`):** *Personal Access Token* (PAT) disimpan dalam bentuk hash SHA-256 dengan masa berlaku (*expiration*) dan *granular scopes* (`catalog:read`, `orders:read`, `licenses:verify`, `services:read`, `webhooks:manage`).
   * **License Verification Endpoint (`API-002`):** Menyediakan endpoint terotorisasi (`POST /api/v1/licenses/verify`) bagi aplikasi *desktop/web* pihak ketiga untuk memvalidasi keaslian nomor lisensi dan status aktif (bukan `revoked`).
   * **Sliding-Window Rate Limiter & Idempotency (`API-003`):** Pembatasan laju *request* per token/IP dengan header standar (`X-RateLimit-Remaining`, `Retry-After`) serta dukungan header `Idempotency-Key` pada *endpoint* mutasi.

### 8.2 Arsitektur Dual-Mode Automation (`AUT-001`..`AUT-004`)

Modul **`Automation`** memisahkan secara tegas antara **Default Website Workflows** (alur standar bawaan sistem yang teruji dan dikunci integritasnya) dengan **Custom Workflows** (aturan otomasi yang dapat dikonfigurasi Admin/Creator melalui *declarative rule engine* tanpa eksekusi kode arbitrer):

1. **Default Website Workflows (Built-in / Immutable Core Flows):**
   * *Onboarding & Welcome Sequence:* Kirim panduan lisensi & kurasi font gratis setelah registrasi terverifikasi.
   * *Abandoned Cart Recovery:* Trigger pengingat terukur (mis. $T+2\text{ jam}$ dan $T+24\text{ jam}$) jika sesi *cart* belum *checkout* dan produk masih *published*.
   * *Post-Purchase Delivery & Review Nudge:* Kirim sertifikat lisensi instan setelah `paid`, lalu pengingat ulasan (*review*) pada $T+7\text{ hari}$ jika belum di-*refund*.
   * *Services Marketplace Milestone & Auto-Release Reminder:* Pengingat *review* kepada *buyer* pada $T+48\text{ jam}$ setelah *deliverable* diunggah, dan eksekusi *escrow auto-release* sesuai kontrak bila tidak ada sengketa aktif (`SVC-005`).
   * *Creator Submission & Payout Status Alerts:* Notifikasi otomatis saat aset lolos *scan* ClamAV, produk disetujui moderator, atau *payout* berubah ke `processed`.
2. **Custom Workflows (Declarative Tenant/Admin Rules — Zero `eval()`):**
   * **Trigger Whitelist:** Hanya boleh mendengarkan *domain events* resmi dari Outbox (`order.paid`, `cart.abandoned`, `product.published`, `blog.published`, `service.milestone_approved`, `payout.processed`).
   * **Condition DSL (JSON AST):** Evaluasi ekspresi berbasis JSON terstruktur (mis. `order.total >= 100 AND buyer.country IN ['ID','US']`), **dilarang keras** memakai `eval()`, *dynamic PHP code*, atau *raw SQL*.
   * **Action Whitelist & Idempotency:** Aksi dibatasi pada *catalog action* yang aman (`send_templated_email`, `issue_single_use_coupon`, `tag_user_segment`, `trigger_integration_sync`, `dispatch_signed_webhook`, `create_ops_alert`). Setiap eksekusi mencatat `automation_run_id` unik `(workflow_id, event_id)` agar tidak pernah berjalan ganda, serta mendukung mode *Override / Disable* terhadap *Default Website Workflow* tertentu tanpa merusak *state machine* inti.

```mermaid
flowchart TB
    %% Event Source & API
    Outbox[(Transactional Outbox<br/>Domain Events)]
    PublicAPI["Developer / Public API<br/>(Scoped PAT / OAuth2 + Rate Limit)"]
    Dispatcher["Automation & Integration Dispatcher<br/>(Idempotent Claim: target_id + event_id)"]

    %% Dual Mode Branch
    subgraph DualMode["Automation Engine (AUT-001..004)"]
        direction LR
        subgraph DefaultMode["Default Website Workflows (Built-In)"]
            DW1["Welcome & Onboarding Series"]
            DW2["Abandoned Cart Reminder (T+2h / T+24h)"]
            DW3["Post-Purchase License & Review Nudge"]
            DW4["Service Milestone Review & Auto-Release"]
        end

        subgraph CustomMode["Custom Workflows (Declarative DSL)"]
            CW_Trigger["Allowed Event Trigger"]
            CW_Cond["JSON Condition Evaluator<br/>(No eval / No Raw SQL)"]
            CW_Action["Whitelisted Action Runner<br/>(Email, Coupon, Segment, Integration, Webhook)"]
            CW_Trigger --> CW_Cond --> CW_Action
        end
    end

    %% Integration Hub & Guarded Outputs
    subgraph IntHub["Integration Hub (INT-001..003)"]
        Vault["Encrypted Credential Vault"]
        Connector["Third-Party Connectors<br/>(ESP, CRM, ERP, Slack)"]
        WebhookOut["Outbound Webhook Worker<br/>(HMAC-SHA256 + Timeout 5s + Circuit Breaker)"]
    end

    GuardRail["Safety & Rate Guardrails<br/>(Per-User Cooldown, Quiet Hours, SSRF Blocklist)"]
    EmailOut["Notification Outbox"]
    OpsAlert["Operations Incident / Alert Queue"]

    Outbox --> Dispatcher
    PublicAPI <--> Connector
    Dispatcher --> DefaultMode & CustomMode
    DefaultMode & CustomMode --> GuardRail
    GuardRail --> EmailOut & OpsAlert
    GuardRail --> Vault --> Connector & WebhookOut
```

### 8.3 Operations, Outbox Worker & Governance (`OPS-001`..`OPS-005`)

Modul **`Operations`** mengorkestrasi keandalan sistem di latar belakang:
* **Health & Readiness Probes (`/health/live`, `/health/ready`):** Memverifikasi konektivitas MySQL, S3/MinIO, daemon `clamd`, latensi antrean *outbox*, status konektor kritikal, dan *scheduler heartbeat*.
* **Queue & Dead-Letter Queue (DLQ) Management:** *Retry* dengan *exponential backoff* untuk *outbox*, *automation run*, dan *integration webhook*; kegagalan permanen dipindahkan ke DLQ dengan tombol *safe replay* berbasis RBAC di dashboard **Operations**.
* **Maintenance Mode & Graceful Drain:** Mengaktifkan *maintenance banner* di *Storefront* tanpa memutus *endpoint* *webhook* pembayaran (`Payment`), verifikasi lisensi (`PublicAPI`), maupun jalur operasional darurat.

```mermaid
flowchart LR
    %% Outbox & Notification Pipeline
    subgraph OutboxPipeline["Transactional Outbox & Notification (OUT-001, NOT-002)"]
        DB_Outbox[(outbox_events<br/>status: pending)]
        Worker1["Worker A (outbox:process)"]
        Worker2["Worker B (outbox:process)"]
        AtomicClaim{"Atomic UPDATE<br/>SET status='processing'<br/>WHERE id=? AND status='pending'"}
        EmailDispatch["DispatchEmailNotification<br/>(Escape Tokens + Sanitize HTML)"]
        MailServer([SMTP / Mailpit])

        DB_Outbox --> Worker1 & Worker2
        Worker1 & Worker2 --> AtomicClaim
        AtomicClaim -->|affected_rows == 1| EmailDispatch
        AtomicClaim -->|affected_rows == 0| Skip([Skip / Already Claimed])
        EmailDispatch --> MailServer
    end

    %% Scheduler & Ops Governance
    subgraph OpsGovernance["Operations, Scheduler, Analytics & Admin Governance"]
        Cron["app/Config/Tasks.php<br/>(cart:cleanup, order:expire, checkout:expire,<br/>delivery:expire, service:auto-release, integration:sync)"]
        CronGuard["Atomic TTL Re-check / Row Lock<br/>(OPS-003, CART-001, STR-003, SVC-004)"]
        OpsConsole["Operations Console<br/>(Health Probes, DLQ Replay, Maintenance Toggle)"]
        AdminUI["Admin Dashboard<br/>(Capability-Based Nav, Paginated Lists,<br/>Sandboxed Template Preview, Refund & Escrow UI)"]
        SettingsTx["Settings Bulk Update<br/>(Validate All -> Single DB Txn -> Cache Invalidate)"]
        AnalyticsRec["AnalyticsRecorder<br/>(Allow-List Schema + 30d Window Match)"]

        Cron --> CronGuard
        OpsConsole --> CronGuard
        AdminUI --> SettingsTx
        AdminUI --> AnalyticsRec
    end
```

---

## 9. Security Guards & Runtime Defense-in-Depth

Seluruh lapisan pertahanan berikut wajib aktif secara otomatis pada *kernel* maupun batas modul:

| Layer / Guard | Komponen / Mekanisme | Kontrol yang Ditegakkan |
| :--- | :--- | :--- |
| **Boot & Environment Posture** | `ProductionPostureGuard` (`OPS-001`, `OPS-002`, `PAY-004`, `STR-001`) | Menolak *boot* / *request* di `CI_ENVIRONMENT=production` apabila: (1) driver pembayaran masih `fake`/`mock`, (2) scanner antivirus masih `noop`, (3) `encryption.key` kosong/lemah, atau (4) `app.baseURL` / S3 tidak menggunakan HTTPS (`STR-007`). |
| **Authentication & Public API Guard** | `Identity`, `PublicAPI` & `RBAC Filters` (`AUTH-001`, `API-001..003`, `ADM-001`) | Token satu kali dikonsumsi atomik (`consumed_at IS NULL`); PAT/API key di-hash SHA-256 dengan *granular scope* dan *sliding-window rate limit*; menu dan *endpoint* admin/operations diverifikasi berbasis *capability* di server. |
| **Content, Localization & Marketing Guard** | `ContentSanitizer`, `FXLock`, `AttributionGuard` (`CNT-001`, `LOC-002`, `MKT-004`) | Sanitasi HTML artikel blog & *landing page* anti-XSS; penguncian kurs mata uang (`fx_rate_snapshot`) saat *checkout*; pelacakan *referral/UTM* bebas PII dan pembatalan komisi *affiliate* saat *refund*. |
| **Upload & Malware Guard** | `AssetValidator` + `ClamdScanner` (`ASSET-VAL-001/002`, `STR-004/005`) | Pemeriksaan ukuran via `headObject()` sebelum alokasi memori; verifikasi *magic-byte* `.otf` (`0x00010000` & `OTTO`) dan `.webp` (`RIFF` + `WEBP`); *scan* ClamAV wajib dengan `unlink()` *temp file* di blok `finally`. |
| **Financial, Escrow & Tax Guard** | `PaymentWebhookController`, `EscrowLedger`, `TaxEngine` (`PAY-002..007`, `SVC-002..005`, `TAX-001`, `FIN-SCHEMA-001..003`) | Verifikasi *signature* webhook; *idempotency* unik `(provider, provider_event_id)` dan `(provider, provider_refund_id)`; pemisahan akun `escrow:CURRENCY` & liabilitas pajak; *cap* refund kumulatif $\le$ nilai bayar; *unique business anchor* pada buku besar *double-entry*. |
| **License & Delivery Guard** | `LicensePolicyEngine` + `DownloadsController` (`LIC-001`, `DEL-001/002`, `STR-005/006`) | Pemblokiran unduhan jika *entitlement* `revoked` pasca-*full refund*/*dispute* atau *milestone* belum `approved`; pemfilteran format/style ketat per *license tier*; reservasi kuota *rolling 24h* dengan `FOR UPDATE`; penebusan *grant* satu kali; penyimpanan SHA-256 *url_digest*; batas *proxied streaming* $\le 50\text{ MiB}$. |
| **Integration, Automation & SSRF Guard** | `IntegrationHub` + `AutomationRuleEngine` (`INT-001..003`, `AUT-001..004`) | Enkripsi kredensial konektor di *Vault*; verifikasi HMAC + *timestamp window* webhook masuk; eksekusi *Custom Workflow* hanya lewat JSON AST *evaluator* (tanpa `eval()`); *circuit breaker*, *cooldown* pengguna, serta blokir IP privat/loopback/metadata (`169.254.169.254`, `10.0.0.0/8`, `127.0.0.1`) pada *outbound webhook*. |
| **XSS, Audit & Privacy Guard** | `TemplateSanitizer` + `AuditWriter` + `AnalyticsRecorder` (`NOT-002`, `AUD-001`, `ANA-002`) | Sanitasi HTML template & `iframe sandbox` pada pratinjau; pemotongan (*truncation*) payload audit log dengan struktur JSON yang tetap valid; *allow-list* payload analitik bebas PII. |

---

## 10. Testing Matrix & Verification Strategy

Setiap modul dan batas kritis wajib divalidasi melalui empat lapisan pengujian otomatis:

1. **Unit & Domain Policy Tests:**
   * *State transition guards* untuk `Order`, `PaymentAttempt`, `AssetUploadSession`, `ServiceContract`, `Milestone`, `Payout`, dan `SupportTicket`.
   * *License & Service pack resolver*: memverifikasi kombinasi Desktop, Webfont, Extended/Full Pack, Single Style, serta *Custom Service IP Transfer* menghasilkan daftar `asset_version_id` dan hak akses yang presisi.
   * *Automation DSL, FX Snapshot & Tax math*: memverifikasi evaluator kondisi *Custom Workflow* menolak ekspresi ilegal, konversi kurs terkunci saat *checkout*, dan *double-entry ledger* (termasuk *escrow split*) selalu seimbang (*debit == credit*).
2. **Database Schema & Migration Parity Tests (MySQL 8.4 & MariaDB):**
   * Siklus penuh `migrate` $\rightarrow$ `migrate:rollback` $\rightarrow$ `migrate` (`DB-MIG-001`) tanpa *orphan table* atau *broken down()*.
   * `MigrationsGateCommand` (`CI-GATE-001`): memverifikasi 100% tabel dari seluruh **28 modul** terdaftar dan tervalidasi.
   * Validasi *Foreign Keys* (`DB-FK-001`, `DB-FK-002`), *indexes* (`DB-IDX-001..004`), dan *unique constraints* (`DB-PAY-001`, `FIN-SCHEMA-001..003`).
3. **Concurrency & Race-Condition Tests (Parallel Worker Simulation):**
   * *Parallel token consumption* (`AUTH-001`) & *parallel grant redemption* (`DEL-001`) $\rightarrow$ tepat 1 *request* sukses (`200`), sisanya ditolak (`409`/`410`).
   * *Parallel checkout & coupon reservation* (`CHK-001`, `MKT-001`) $\rightarrow$ tidak ada *over-redemption* kupon maupun *double order*.
   * *Parallel milestone approval vs dispute escalation* (`SVC-004`, `SVC-005`) $\rightarrow$ dana *escrow* tidak pernah dirilis ganda maupun bocor saat sengketa dibuka.
   * *Duplicate & out-of-order webhooks* (`PAY-003`, `PAY-006`, `INT-002`) $\rightarrow$ *ledger settlement*, saldo refund, dan sinkronisasi integrasi tetap idempoten.
   * *Parallel `complete()` upload session, `outbox:process`, & `automation:dispatch`* (`STR-002`, `OUT-001`, `AUT-002`) $\rightarrow$ tidak ada duplikasi pemrosesan, pengiriman email, maupun aksi *workflow*.
4. **Security & Negative Fixture Tests:**
   * *Malware & malformed binary fixtures*: uji `.otf` (`00010000` & `OTTO`), `.webp` valid vs *spoofed header*, dan *EICAR test signature* melalui ClamAV.
   * *Stored XSS, Replay & SSRF negative tests*: injeksi `<script>`/`onerror` pada artikel `Content/Blog` maupun template email, uji *replay* webhook kedaluwarsa (`INT-002`), serta pengujian blokir target IP internal pada *Custom Workflow Webhook* & *Integration Connector*.
   * *Production posture negative tests*: memastikan aplikasi menolak *boot* di mode produksi bila `FakePaymentGateway` atau `NoopAssetScanner` aktif.
   * *Cross-tenant, API scope & cross-tier authorization tests*: memastikan *buyer* A tidak dapat menebus *grant* milik *buyer* B, PAT hanya berakses sesuai *scope*, dan lisensi *Desktop-only* tidak dapat mengunduh `.woff2`.

---

## 11. Sanity Check & Production Release Gate Checklist

Pipeline CI/CD maupun *release manager* **wajib memblokir rilis** apabila salah satu *sanity check* berikut gagal:

* **CI Pipeline Integrity (`PIPE-001`):** Seluruh *shell step* yang menggunakan *pipe* (`| tee ...`) wajib mengaktifkan `set -euo pipefail` agar kegagalan *test* atau `migrations:gate` tidak pernah tertutupi oleh *exit code* `0` dari `tee`.
* **28-Module Schema Gate (`CI-GATE-001`):** Perintah `php spark migrations:gate` lulus pada **MySQL 8.4** dan **MariaDB** dengan seluruh tabel dari **28 modul** terverifikasi.
* **Production Posture Sanity (`OPS-001/002`, `PAY-004`, `STR-001/007`, `INT-001`):**
  * `CI_ENVIRONMENT=production` menolak `FakePaymentGateway` dan `NoopAssetScanner`.
  * `encryption.key` terkonfigurasi valid untuk enkripsi profil *payout creator*, profil pajak, dan *Integration Credential Vault*.
  * Koneksi storage S3/MinIO dan `baseURL` memaksa skema `https://`.
* **Smoke Sanity End-to-End (Staging / Pre-Prod):**
  1. **Storefront, Content & Localization (`SF-001`, `CNT-001`, `LOC-001`):** `GET /` merender halaman *Storefront* publik, `GET /blog` merender artikel ter-sanitasi, dan pergantian bahasa/mata uang berjalan deterministik.
  2. **Search & Currency (`SRC-001`):** Pencarian `FULLTEXT` + filter/urut harga berjalan deterministik dengan konteks mata uang aktif.
  3. **Asset Pipeline:** Unggah `.otf` (`OTTO`) & `.webp` valid $\rightarrow$ *scan* ClamAV bersih $\rightarrow$ *temp file* terhapus $\rightarrow$ status `ready`.
  4. **Commerce, Tax & Money Path:** *Checkout* dengan kupon & atribusi *marketing* $\rightarrow$ kunci FX & kalkulasi pajak $\rightarrow$ *server-side capture* $\rightarrow$ *webhook settlement* $\rightarrow$ *double-entry ledger* seimbang $\rightarrow$ *entitlement* aktif.
  5. **Services Marketplace Escrow Flow:** Pembuatan kontrak *custom font service* $\rightarrow$ dana masuk ke `escrow` $\rightarrow$ unggah *deliverable* lulus ClamAV $\rightarrow$ *milestone approval* merilis dana ke *creator* & membuka *master files* + sertifikat IP.
  6. **License Pack Delivery & Revocation:** Unduh paket sesuai *license tier* ($\le 50\text{ MiB}$ *streaming*) berhasil 1x via *grant token*, percobaan kedua ditolak (`410`), dan *full refund* mencabut hak unduh berikutnya (`403`).
  7. **Integration, Public API, Automation & Operations:** Verifikasi lisensi via `PublicAPI` (`POST /api/v1/licenses/verify`) berjalan dengan *rate-limit* aktif, *Default Website Workflow* & *Custom Workflow* mengeksekusi aksi secara idempoten (1x per *event*), `GET /health/ready` mengembalikan `200 OK`, dan *audit log* mencatat aksi kritis dengan JSON valid.

---

## 12. Matrix Pemetaan 28 Modul Wajib terhadap Audit & Release Gate

| No | Modul | Peran Utama dalam Arsitektur | Kontrol Kritis & Security Guard | Syarat Lulus (Verification Gate) |
| :--- | :--- | :--- | :--- | :--- |
| **1** | **Identity** | Autentikasi, profil user, 2FA, token reset/verifikasi | `AUTH-001`, `AUTH-002` | Atomic token consumption (`WHERE consumed_at IS NULL`) + uji konkurensi MySQL |
| **2** | **Catalog** | Produk font, style, koleksi, taksonomi, cache | `CAT-001`, `DB-MIG-001` | Invalidasi cache saat *suspend* + uji `up/down` migration taxonomy |
| **3** | **Search** | Pencarian produk, filter harga/kategori, FULLTEXT | `SRC-001` | Wajib konteks `currency` pada filter/sort harga + uji `MATCH ... AGAINST` |
| **4** | **Engagement** | Ulasan produk (*review*), laporan moderasi, *wishlist* | `CI-GATE-001`, `ADM-002` | Daftarkan 4 tabel Engagement ke `MigrationsGateCommand` + pagination moderasi |
| **5** | **Content / Blog** | Artikel blog, *type showcase*, *landing pages*, SEO | `CNT-001`, `CNT-002` | Sanitasi HTML anti-XSS, slug unik, *scheduled publishing*, & cache invalidation |
| **6** | **Localization / Multi-Currency** | Terjemahan UI/katalog, kurs FX, *regional pricing* | `LOC-001`, `LOC-002` | Snapshot kurs terkunci saat *checkout* tanpa selisih pembulatan ke *ledger* |
| **7** | **Creator** | Onboarding creator, profil toko, rekening payout | `CRT-001`, `CRT-002`, `DB-FK-002`, `OPS-002` | Row lock keputusan moderator, FK `decided_by`, validasi `encryption.key` |
| **8** | **Asset** | Upload session, validasi file font/preview, antivirus | `ASSET-VAL-001/002`, `STR-001..004`, `DB-FK-001` | Dukung OTF `OTTO` & WebP FourCC, uji ClamAV+EICAR, cleanup temp S3, dual-state atomic commit |
| **9** | **Services Marketplace** | Jasa *custom font*, brief, *milestone*, & *escrow* | `SVC-001..005` | Dana terkunci di `escrow`, *deliverable* lulus ClamAV, *atomic milestone release* & *dispute freeze* |
| **10** | **Cart** | Keranjang belanja multi-item & cleanup kedaluwarsa | `CART-001`, `CART-002`, `DB-IDX-001` | Atomic quantity upsert & re-check `updated_at < cutoff` saat delete |
| **11** | **Promotion** | Kupon diskon & batas pemakaian global/per-user | `MKT-001`, `MKT-002`, `MKT-003` | Atomic slot reservation saat checkout + validasi `currency` kupon |
| **12** | **Marketing** | Kampanye, *affiliate/referral*, *UTM attribution*, *lead capture* | `MKT-004`, `MKT-005` | Pelacakan bebas PII + pembatalan komisi *affiliate* otomatis saat *refund* |
| **13** | **Checkout** | Orkestrasi sesi checkout menuju Order & Payment | `CHK-001`, `PAY-001`, `TXN-001` | Atomic claim session + deterministic payment operation key + 3-state commit |
| **14** | **Order** | Manajemen pesanan digital & jasa (*state machine*) | `ORD-001`, `TXN-001` | Single serialization point (`FOR UPDATE` / conditional update) untuk semua mutasi status |
| **15** | **Payment** | Gateway (PayPal/Mock), capture, webhook, escrow, refund | `PAY-002..007`, `DB-PAY-001` | Blokir Mock di Prod, server-side PayPal `/capture`, lock `payment_failed`, cap kumulatif refund |
| **16** | **Finance** | Akun platform/escrow/creator, double-entry ledger, payout | `FIN-001..004`, `FIN-SCHEMA-001..003` | Non-null `account_key` (`platform:USD`, `escrow:USD`), unique business anchor, atomic payout claim |
| **17** | **Tax / Compliance** | Kalkulasi VAT/GST/PPN, faktur pajak, profil pajak creator | `TAX-001`, `OPS-002` | Snapshot pajak terkunci saat checkout + pemisahan liabilitas pajak di ledger |
| **18** | **License** | Template lisensi, aturan format/pack, sertifikat IP & *entitlement* | `LIC-001`, `SVC-004` | Penegakan filter format/style per *license tier*, sertifikat IP jasa kustom, & *revocation* saat refund |
| **19** | **Delivery** | Penerbitan & penebusan grant download pack satu kali | `DEL-001`, `DEL-002`, `STR-005..006`, `SET-002` | Atomic `UPDATE ... WHERE status='issued'`, kuota rolling 24 jam, digest URL, streaming pack $\le 50\text{ MiB}$ |
| **20** | **Support / Dispute** | Tiket bantuan, sengketa lisensi/escrow/refund, pelacakan SLA | `SUP-001`, `SVC-005`, `PAY-002` | State machine tiket terikat guard refund, pembekuan *escrow auto-release*, & pencabutan lisensi |
| **21** | **Integration Hub** | Konektor pihak ketiga, *credential vault*, *inbound/outbound hooks* | `INT-001..003` | Enkripsi kredensial di Vault, verifikasi HMAC + anti-*replay*, *circuit breaker* & SSRF blocklist |
| **22** | **Developer / Public API** | *Scoped PAT/OAuth2*, verifikasi lisensi eksternal, *rate limiting* | `API-001..003` | Hash SHA-256 token, penegakan *scope*, *sliding-window rate limit*, & idempotency key |
| **23** | **Notification** | Transactional outbox, template email, pengirim email | `OUT-001`, `NOT-001`, `NOT-002` | Atomic worker claim, sanitasi HTML template, escape token, iframe sandbox preview |
| **24** | **Automation** | *Default Website Workflows* + *Custom Rule Builder* | `AUT-001..004` | Idempotency `(workflow_id, event_id)`, JSON DSL tanpa `eval()`, SSRF blocklist pada webhook |
| **25** | **Analytics** | Perekaman event bisnis, atribusi, funnel, laporan metrik | `ANA-001`, `ANA-002` | Selaraskan window 30 hari pada `topActors()` + allow-list schema payload PII-free |
| **26** | **Operations** | Health probes, *schedulers*, DLQ replay, *maintenance mode* | `OPS-001..005` | Atomic claim semua cron job, `/health/ready` check DB/S3/ClamAV, DLQ replay terotorisasi |
| **27** | **Admin & Audit** | Dashboard RBAC, navigasi operasional, audit log | `ADM-001..004`, `AUD-001`, `SF-001` | Navigasi berbasis permission, valid JSON truncation pada audit log, arahkan `/` ke Storefront |
| **28** | **Settings** | Konfigurasi runtime dinamis, *feature flags* & cache | `SET-001`, `SET-002` | Validasi & simpan bulk settings dalam 1 transaksi + hubungkan setting aktif ke policy |