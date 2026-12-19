# PRODUCT REQUIREMENTS DOCUMENT (PRD)
# Digital Font Marketplace — Modular Monolith CodeIgniter 4

> **Status:** Draft for Product & Engineering Review  
> **Version:** 2.2  
> **Last Updated:** 18 December 2026  
> **Document Type:** Product Requirements + Technical Blueprint + Delivery Plan  
> **Primary Language:** Bahasa Indonesia  
> **Primary Product:** Marketplace multi-vendor untuk font dan aset tipografi digital  
> **Backend Baseline:** PHP 8.4/8.5 + CodeIgniter 4.7.x (Composer-locked)  
> **Architecture:** Modular Monolith + pragmatic DDD + CQRS + asynchronous Domain Events  

---

## 0. Cara Menggunakan Dokumen Ini

Dokumen ini adalah sumber kebutuhan utama (*single source of truth*) untuk Product Owner, UI/UX Designer, Backend Engineer, Frontend Engineer, QA, DevOps, dan AI Coding Agents.

### 0.1 Aturan interpretasi

1. **MUST** berarti wajib dipenuhi sebelum fitur atau fase dinyatakan selesai.
2. **SHOULD** berarti sangat direkomendasikan; penyimpangan harus dicatat sebagai keputusan teknis.
3. **MAY** berarti opsional dan dapat ditunda tanpa menggagalkan MVP.
4. Requirement yang belum diputuskan diberi label **TBD**. Developer dan AI Agent tidak boleh mengubah TBD menjadi keputusan bisnis tanpa persetujuan Product Owner.
5. Contoh implementasi teknis bukan satu-satunya cara implementasi. Kontrak perilaku dan acceptance criteria tetap menjadi acuan utama.
6. Semua perubahan kebutuhan harus memperbarui dokumen ini, changelog, dan checkpoint terkait.

### 0.2 Prioritas sumber kebenaran

Jika terdapat konflik, ikuti urutan berikut:

1. Keputusan terbaru yang disetujui Product Owner dan tercatat di Decision Log.
2. PRD ini dan requirement ID yang relevan.
3. Architecture Decision Records (ADR) yang sudah disetujui.
4. Checkpoint dan implementation plan yang diturunkan dari PRD.
5. Source code yang sudah berjalan.
6. Asumsi developer atau AI Agent.

Source code yang sudah ada tidak otomatis menjadi spesifikasi bisnis yang benar. Periksa kesesuaiannya terhadap PRD sebelum menambah perilaku baru.

### 0.3 Instruksi untuk AI Coding Agents

Setiap agent yang bekerja pada repository wajib:

- Membaca PRD, `README.md`, architecture document, ADR, roadmap, dan checkpoint aktif sebelum mengubah source code.
- Memastikan scope tugas dan requirement ID yang sedang dikerjakan.
- Tidak mengimplementasikan semua modul sekaligus. Kerjakan hanya checkpoint yang sedang aktif.
- Tidak mengganti stack, pola arsitektur, naming convention, atau dependency inti tanpa ADR dan persetujuan.
- Tidak membuat business rule, role, status, fee, pajak, refund policy, atau payment behavior yang belum ditetapkan.
- Tidak menempatkan query database, business rule, atau pemanggilan SDK eksternal di Controller.
- Tidak membuat modul mengakses tabel internal modul lain secara langsung.
- Menulis atau memperbarui automated tests untuk setiap perubahan business rule.
- Menjalankan formatter, static analysis, test suite, migration check, dan build yang relevan sebelum menyatakan tugas selesai.
- Memastikan tidak ada secret, token, credential, private URL, atau data pembeli yang masuk ke log atau commit.
- Memperbarui checkpoint dengan status `DONE`, `BLOCKED`, atau `NEEDS_REVIEW`, bukti test, file yang berubah, dan risiko tersisa.
- Tidak mengklaim tugas selesai hanya karena kode berhasil dibuat; tugas selesai setelah acceptance criteria lulus.

---

# 1. Ringkasan Produk

## 1.1 Gambaran umum

Produk yang dibangun adalah marketplace digital multi-vendor untuk menjual, membeli, mengelola, dan mengirimkan produk font digital secara aman. Kreator atau foundry dapat membuat toko, mengunggah font family beserta variasi style, menyusun halaman produk dan specimen, menentukan lisensi yang ditawarkan, mengatur harga, serta memantau penjualan. Pembeli dapat menemukan font melalui pencarian dan filter tipografi, melihat pratinjau, memilih lisensi, membayar, lalu mengakses file pembelian melalui akun mereka.

Platform menggunakan CodeIgniter 4 sebagai backend modular monolith. Frontend awal menggunakan server-rendered views dengan Vite untuk bundling aset dan progressive enhancement. Arsitektur disusun agar kelak API-first atau frontend terpisah dapat ditambahkan tanpa memecah domain bisnis menjadi microservices sejak awal.

## 1.2 Masalah yang diselesaikan

- Pembeli sulit menemukan font yang sesuai berdasarkan gaya, klasifikasi, karakter, bahasa, dan kebutuhan lisensi.
- Kreator membutuhkan kanal penjualan yang menyediakan katalog, specimen, transaksi, delivery, laporan, dan pengelolaan lisensi.
- Platform perlu mengelola banyak kreator tanpa mencampur data kepemilikan produk, transaksi, komisi, dan hak akses unduhan.
- File font berbayar harus disimpan privat dan hanya tersedia bagi pembeli yang memiliki entitlement sah.
- Operator membutuhkan kontrol moderasi, konfigurasi bisnis, pembayaran, payout, promosi, analitik, dan audit.

## 1.3 Nilai utama

**Untuk pembeli:** katalog font yang dapat dicari, dibandingkan, diuji melalui specimen, dibeli, dan diunduh dengan proses yang jelas.

**Untuk kreator:** sarana untuk mengelola font family, file, lisensi, harga, promosi, dan penghasilan.

**Untuk operator:** kontrol terpusat atas kualitas katalog, keamanan aset, pembayaran, komisi, payout, dan performa bisnis.

## 1.4 Prinsip produk

1. **Typography-first discovery:** pengalaman pencarian dan pratinjau harus berpusat pada karakter font, bukan hanya gambar produk.
2. **Secure by default:** aset berbayar, akun, transaksi, dan data pribadi terlindungi sejak desain awal.
3. **Creator ownership:** setiap produk, file, harga, lisensi, dan transaksi memiliki jejak kepemilikan yang jelas.
4. **Purchase integrity:** pembayaran terverifikasi sebelum entitlement unduhan diterbitkan.
5. **Auditable finance:** komisi, saldo, refund, dan payout dapat direkonsiliasi dari ledger, bukan angka saldo yang diubah tanpa jejak.
6. **Modular boundaries:** setiap domain memiliki tanggung jawab dan kontrak yang jelas.
7. **MVP before scale:** jangan menambah kompleksitas infrastruktur sebelum ada kebutuhan dan data operasional yang membenarkannya.

---

# 2. Tujuan, KPI, dan Batas Keberhasilan

## 2.1 Tujuan bisnis

- Meluncurkan katalog font digital yang dapat digunakan pembeli untuk menemukan dan membeli produk.
- Mengaktifkan kreator untuk mengunggah dan menjual font melalui proses onboarding dan moderasi.
- Menyediakan pemrosesan order, verifikasi pembayaran, dan delivery digital yang dapat diaudit.
- Memberikan operator kemampuan mengendalikan katalog, pengguna, pembayaran, komisi, dan konten.
- Menyiapkan fondasi modular agar kategori produk digital lain dapat ditambahkan melalui extension domain, bukan menulis ulang transaksi inti.

## 2.2 KPI produk

Target angka final harus ditetapkan Product Owner setelah baseline dan periode pengukuran disepakati.

| Area | KPI | Definisi pengukuran |
|---|---|---|
| Akuisisi | Organic landing sessions | Sesi dari kanal organik ke halaman kategori dan produk |
| Discovery | Search-to-product CTR | Klik produk dibagi impression hasil pencarian |
| Discovery | Search zero-result rate | Pencarian tanpa hasil dibagi total pencarian |
| Engagement | Specimen interaction rate | Pengunjung yang mengubah teks/ukuran specimen dibagi pengunjung detail produk |
| Conversion | Product-to-cart rate | Add-to-cart dibagi unique product views |
| Conversion | Checkout completion rate | Order paid dibagi checkout initiated |
| Revenue | Gross Merchandise Value (GMV) | Total nilai item yang berhasil dibayar sebelum potongan platform sesuai definisi finance |
| Revenue | Net platform revenue | Komisi platform dikurangi komponen yang ditentukan kebijakan finance |
| Creator | Active creators | Kreator dengan produk published atau penjualan pada periode pengukuran |
| Creator | Creator approval time | Waktu sejak pengajuan hingga keputusan moderasi |
| Delivery | Download success rate | Download request valid yang berhasil memperoleh akses file |
| Reliability | Payment reconciliation mismatch | Jumlah transaksi yang berbeda antara data gateway dan ledger internal |
| Quality | Refund/dispute rate | Refund atau dispute dibagi order paid |
| Performance | Core Web Vitals | Pengukuran LCP, INP, CLS pada halaman publik yang relevan |

## 2.3 Target non-fungsional awal (baseline untuk diuji)

Angka berikut adalah target engineering awal, bukan klaim kapasitas yang sudah terbukti. Nilai harus diukur pada staging/production-like environment.

- Halaman publik umum: p95 TTFB target <= 800 ms pada kondisi baseline yang disepakati.
- Endpoint API internal yang tidak melibatkan gateway eksternal: p95 target <= 500 ms.
- Checkout internal harus mengembalikan status proses dengan cepat; jangan menunggu email, analitik, atau job non-kritis selesai.
- Job asinkron non-kritis memiliki monitoring, retry policy, dan failed-job handling.
- Tidak ada akses publik langsung ke master file berbayar.
- Tidak ada akses silang data antar-kreator tanpa permission yang sah.
- Backup database dan object storage memiliki kebijakan retensi dan prosedur restore yang sudah diuji.

## 2.4 Ambisi skala dan batas interpretasi

Arsitektur harus menghindari desain yang menghambat pertumbuhan jumlah produk, kreator, dan transaksi. Sasaran skala jangka panjang seperti jutaan produk atau puluhan/ratusan ribu kreator diperlakukan sebagai **capacity-planning horizon**, bukan jaminan bahwa MVP langsung mampu menangani beban tersebut. Pengujian kapasitas, indeks, cache, search infrastructure, database replicas, dan pemisahan layanan dilakukan berdasarkan profil trafik nyata.

---

# 3. Aktor, Peran, dan Hak Akses

## 3.1 Aktor utama

| Aktor | Deskripsi |
|---|---|
| Visitor | Pengunjung publik yang belum login |
| Buyer | Pengguna yang membeli font dan mengelola library pembelian |
| Creator | Pengguna yang mengelola toko, produk, file, lisensi, dan penjualan |
| Moderator | Petugas yang meninjau produk, file, laporan, dan konten |
| Finance Operator | Petugas yang memantau transaksi, refund, komisi, dan payout |
| Support Agent | Petugas yang menangani pertanyaan dan kasus pembeli/kreator |
| Administrator | Pengelola user, role, konfigurasi, dan operasional platform |
| System Worker | Proses sistem untuk queue, scheduler, integrasi, dan rekonsiliasi |

Satu user dapat memiliki lebih dari satu kemampuan bisnis. Contohnya, creator juga dapat membeli produk sebagai buyer. Jangan membuat akun terpisah hanya untuk role yang berbeda kecuali ada kebutuhan bisnis yang disetujui.

## 3.2 Prinsip authorization

- Semua akses memakai prinsip **deny by default**.
- Role dipakai untuk mengelompokkan kemampuan; permission spesifik menentukan aksi yang diizinkan.
- Authorization harus diperiksa pada server-side use case, bukan hanya menyembunyikan tombol di UI.
- Kepemilikan resource harus diverifikasi pada setiap request: creator hanya boleh mengubah produk miliknya; buyer hanya melihat order dan entitlement miliknya.
- Admin dengan akses ke data keuangan atau data pribadi harus memiliki permission terpisah dan jejak audit.
- Aksi berisiko tinggi dapat membutuhkan re-authentication atau MFA.

## 3.3 Matriks akses konseptual

| Capability | Visitor | Buyer | Creator | Moderator | Finance | Admin |
|---|---:|---:|---:|---:|---:|---:|
| Lihat katalog publik | Ya | Ya | Ya | Ya | Ya | Ya |
| Membuat order | Opsional/TBD | Ya | Ya | Tidak | Tidak | Sesuai kebutuhan |
| Lihat order sendiri | Tidak | Ya | Jika buyer | Tidak | Sesuai permission | Sesuai permission |
| Kelola produk sendiri | Tidak | Tidak | Ya | Review | Tidak | Ya |
| Moderasi produk | Tidak | Tidak | Tidak | Ya | Tidak | Ya |
| Lihat laporan toko sendiri | Tidak | Tidak | Ya | Terbatas | Ya | Ya |
| Kelola payout | Tidak | Tidak | Request/status sendiri | Tidak | Ya | Ya |
| Ubah platform settings | Tidak | Tidak | Tidak | Terbatas | Terbatas | Ya |
| Lihat audit log sensitif | Tidak | Tidak | Terbatas milik sendiri | Terbatas | Terbatas | Ya |

Matriks final harus diturunkan menjadi daftar permission yang eksplisit dan diuji.

---

# 4. Scope Produk dan Prioritas Rilis

## 4.1 MVP — Wajib untuk rilis awal

**Identity & Access**
- Registrasi, login, logout, reset password, verifikasi email.
- Session management untuk web app.
- Role dan permission dasar untuk buyer, creator, moderator, finance, administrator.
- Profile dan pengaturan akun.

**Creator Onboarding**
- Pengajuan menjadi creator.
- Profil toko dan identitas publik.
- Status review dan approval.
- Pencatatan informasi payout secara aman sesuai gateway/negara yang didukung.

**Font Catalog**
- Kategori, klasifikasi, tag, foundry/creator, font family, style/weight, dan metadata.
- Product detail dengan specimen text, preview image, informasi karakter, dan lisensi.
- Status draft, submitted, review, published, rejected, archived.
- SEO title, meta description, canonical, slug, sitemap eligibility.

**Asset Management**
- Upload file ke object storage privat melalui mekanisme terkontrol.
- Validasi ekstensi, MIME/magic bytes, ukuran, checksum, dan status pemindaian.
- Preview assets dipisah dari master files.
- Versioning file dan audit upload.

**Commerce**
- Cart.
- Checkout.
- Satu payment gateway domestik yang dipilih setelah validasi provider.
- Webhook verification dan idempotency.
- Order history.
- Entitlement dan download history.

**Creator Dashboard**
- Ringkasan penjualan dasar.
- Daftar order/item yang relevan.
- Produk dan status moderasi.
- Informasi komisi/payout sesuai scope MVP.

**Admin**
- User/creator management.
- Product moderation.
- Order/payment monitoring.
- Pengaturan bisnis dinamis non-secret.
- Audit log aktivitas penting.

## 4.2 Post-MVP / Prioritas berikutnya

- Multi-currency dan gateway internasional tambahan.
- Creator payout otomatis dan rekonsiliasi payout penuh.
- Coupon, campaign, referral, affiliate.
- Wishlist, collection, dan follow creator.
- Reviews/ratings dengan moderation.
- Advanced search engine dengan typo tolerance dan facets lebih kaya.
- Email marketing automation dan abandoned cart.
- Creator analytics lebih mendalam.
- Bulk upload, import, dan product variation management lanjutan.
- API publik/partner dan integrasi pihak ketiga.
- AI assistance untuk metadata, deskripsi, tag, kategori, SEO, dan pemeriksaan data produk.

## 4.3 Out of scope MVP

- Microservices terdistribusi.
- Multi-tenant white-label platform untuk banyak marketplace berbeda.
- Subscription billing kecuali ada keputusan produk terpisah.
- Mobile native apps.
- Real-time collaboration editor.
- Automated legal judgement atas lisensi atau kepemilikan font.
- Automatic font repair yang mengubah file asli tanpa persetujuan kreator.
- Pembayaran/payout untuk negara yang belum melewati validasi legal dan provider.

---

# 5. User Journey Utama

## 5.1 Buyer journey

1. Visitor membuka halaman home, kategori, pencarian, atau landing page SEO.
2. Visitor memasukkan keyword atau menggunakan filter tipografi.
3. Visitor membuka detail font dan melihat specimen, preview, style, metadata, serta lisensi.
4. Buyer memilih jenis lisensi dan menambahkan produk ke cart.
5. Buyer login/registrasi bila diwajibkan oleh kebijakan checkout.
6. Sistem menghitung ulang harga, diskon, biaya, mata uang, dan total dari data server.
7. Buyer memilih metode pembayaran yang tersedia.
8. Sistem membuat order berstatus menunggu pembayaran dan membuat payment transaction.
9. Gateway memproses pembayaran dan mengirim callback/webhook.
10. Server memverifikasi webhook, mencatat event, dan melakukan transisi status secara idempotent.
11. Setelah pembayaran dianggap valid, sistem menerbitkan entitlement untuk item order.
12. Buyer menerima notifikasi dan dapat mengakses file di Purchase Library.
13. Setiap permintaan unduh diperiksa terhadap entitlement, status order, aturan download, dan risk controls.

**Acceptance:** buyer tidak bisa memperoleh master file hanya dengan mengetahui object key, product ID, atau URL yang tidak lagi valid.

## 5.2 Creator journey

1. User mengajukan creator application.
2. User melengkapi profil toko dan informasi yang dipersyaratkan.
3. Admin/moderator meninjau aplikasi.
4. Setelah disetujui, creator dapat membuat font family/product.
5. Creator mengisi nama, deskripsi, klasifikasi, tag, style, glyph/language metadata, specimen, pricing, dan lisensi.
6. Creator mengunggah master file dan preview asset.
7. Sistem memvalidasi file dan menjalankan proses pemeriksaan.
8. Creator mengirim produk ke moderation queue.
9. Moderator menyetujui, menolak dengan alasan, atau meminta revisi.
10. Produk yang approved dan memenuhi syarat dipublikasikan.
11. Creator memantau views, sales, refunds, fees, dan payout statement.

**Acceptance:** creator tidak dapat mempublikasikan produk yang belum melalui status yang diwajibkan atau membaca data penjualan creator lain.

## 5.3 Product moderation journey

1. Produk masuk status `submitted`.
2. Sistem memeriksa kelengkapan metadata dan status asset.
3. Moderator membuka informasi produk, preview, data file, dan hasil pemeriksaan.
4. Moderator memilih `approve`, `reject`, atau `request_changes`.
5. Setiap keputusan wajib menyimpan actor, timestamp, reason code, note, dan product version.
6. Perubahan besar setelah approval dapat mengembalikan produk ke review sesuai kebijakan.

## 5.4 Refund/dispute journey

1. Buyer mengirim permintaan bantuan/refund sesuai kebijakan.
2. Support/finance memeriksa order, payment, entitlement, dan download history.
3. Operator menyetujui atau menolak berdasarkan policy yang disahkan.
4. Refund diproses melalui gateway apabila didukung.
5. Sistem mencatat refund transaction dan menyesuaikan ledger.
6. Entitlement ditangani sesuai kebijakan refund dan legal review.
7. Semua keputusan memiliki audit trail.

Refund policy dan kondisi pencabutan entitlement adalah keputusan bisnis yang harus disahkan; jangan ditetapkan oleh implementasi secara diam-diam.

---

# 6. Functional Requirements

## 6.1 Identity & Account — AUTH

| ID | Requirement | Priority | Acceptance Criteria |
|---|---|---|---|
| AUTH-001 | Sistem menyediakan registrasi dan login yang aman. | MUST | Email divalidasi; password disimpan dengan password hashing framework; error tidak membocorkan apakah akun tertentu terdaftar. |
| AUTH-002 | Sistem menyediakan verifikasi email dan reset password. | MUST | Token memiliki masa berlaku, hanya dapat dipakai sesuai policy, dan tidak disimpan dalam bentuk plaintext yang dapat dibaca. |
| AUTH-003 | Sistem menyediakan session management. | MUST | Session diregenerasi pada login/privilege change; logout menginvalidasi session. |
| AUTH-004 | Sistem menerapkan role dan permission. | MUST | Semua endpoint sensitif melakukan authorization di server-side. |
| AUTH-005 | Sistem mencatat audit aktivitas sensitif. | MUST | Login failure, role change, permission change, dan perubahan akun penting tercatat tanpa menyimpan secret. |
| AUTH-006 | Sistem mendukung MFA untuk akun privileged. | SHOULD | Admin/finance dapat diwajibkan menggunakan MFA sebelum akses operasi sensitif. |

Gunakan CodeIgniter Shield sebagai fondasi authentication/authorization, lalu tambahkan application policy yang diperlukan. Jangan membuat mekanisme password/session custom tanpa alasan dan ADR.

## 6.2 Creator & Store — CRT

| ID | Requirement | Priority | Acceptance Criteria |
|---|---|---|---|
| CRT-001 | User dapat mengajukan status creator. | MUST | Application menyimpan applicant, status, submitted_at, reviewer, dan decision history. |
| CRT-002 | Creator dapat mengelola profil toko. | MUST | Perubahan profil tercatat; slug unik; status publik mengikuti approval/policy. |
| CRT-003 | Admin dapat approve/reject/suspend creator. | MUST | Setiap tindakan memiliki actor, reason, timestamp, dan audit log. |
| CRT-004 | Creator hanya dapat melihat data tokonya. | MUST | Cross-creator resource access diuji dengan negative authorization tests. |
| CRT-005 | Creator dapat mengelola payout profile. | SHOULD | Data sensitif dienkripsi/di-tokenisasi sesuai provider dan tidak tampil sebagai log biasa. |

## 6.3 Font Catalog — CAT

Model produk utama adalah **Font Family Product**, yang dapat memiliki satu atau beberapa font style/file. Jangan menyamakan setiap file TTF/OTF dengan satu halaman produk apabila file tersebut merupakan bagian dari satu keluarga font.

### Atribut produk

- Identitas: product ID, creator ID, slug, display name, family name, foundry.
- Deskripsi: short description, full description, design story, usage notes.
- Taxonomy: category, classification, tags, style descriptors.
- Font metadata: serif/sans/mono/display/script/handwriting/variable/other; weight; width; slant; style; variable axes; supported languages/scripts; glyph coverage; OpenType features jika tersedia.
- Assets: specimen images, preview font/subset bila diizinkan, cover, gallery, sample PDF.
- Commercial: price, currency, license options, discounts, sale schedule.
- Search/SEO: title, description, canonical, slug, structured content.
- Governance: moderation status, version, publish date, archive date.

### Requirement

| ID | Requirement | Priority | Acceptance Criteria |
|---|---|---|---|
| CAT-001 | Creator dapat membuat, mengubah, dan menyimpan draft font family. | MUST | Draft tidak tampil di katalog publik. |
| CAT-002 | Produk mendukung banyak font styles. | MUST | Style terhubung ke family dan urutan tampil dapat diatur. |
| CAT-003 | Produk mendukung taxonomy dan tag. | MUST | Filter hanya menampilkan nilai yang valid/aktif. |
| CAT-004 | Produk memiliki metadata glyph/language coverage. | SHOULD | Metadata dapat berasal dari input tervalidasi atau proses analisis; sumbernya tercatat. |
| CAT-005 | Buyer dapat mencoba specimen text. | MUST | Teks, ukuran, line height, dan alignment dapat diubah tanpa mengubah master file. |
| CAT-006 | Creator dapat mengatur lisensi dan harga. | MUST | Harga dan license option tersimpan sebagai snapshot saat checkout. |
| CAT-007 | Produk melalui moderation workflow. | MUST | Hanya status eligible yang dapat tampil publik. |
| CAT-008 | Perubahan produk setelah published memiliki version history. | MUST | Snapshot perubahan penting dapat ditelusuri. |
| CAT-009 | Produk mendukung related products/collections. | MAY | Rekomendasi tidak boleh mengungkap produk yang tidak published. |

### Status produk

`draft → submitted → under_review → approved → published → archived`

Transisi alternatif:

- `under_review → changes_requested → draft/submitted`
- `under_review → rejected`
- `published → suspended` oleh moderator/admin
- `suspended → under_review/published` hanya oleh role yang diizinkan

Semua transisi harus melewati domain use case yang memvalidasi actor, current state, dan reason.

## 6.4 Search & Discovery — SRC

| ID | Requirement | Priority | Acceptance Criteria |
|---|---|---|---|
| SRC-001 | Buyer dapat mencari produk berdasarkan nama, creator/foundry, tag, dan deskripsi terpilih. | MUST | Hasil hanya memuat produk published dan eligible. |
| SRC-002 | Buyer dapat memfilter klasifikasi, style, kategori, price range, dan atribut yang tersedia. | MUST | Kombinasi filter menghasilkan query yang konsisten dan terindeks. |
| SRC-003 | Buyer dapat mengurutkan hasil. | MUST | Sort yang didukung memiliki urutan deterministik dan pagination stabil. |
| SRC-004 | Sistem mencatat search analytics secara proporsional. | SHOULD | Query sensitif/PII tidak disimpan tanpa kebutuhan dan kebijakan retensi. |
| SRC-005 | Sistem mendukung typo tolerance/facets lanjutan. | MAY | Dapat ditambahkan melalui search adapter tanpa mengubah domain catalog contract. |

MVP dapat memakai MySQL full-text atau mekanisme database yang sesuai setelah benchmark. Meilisearch/OpenSearch/Elastic bukan dependency wajib sampai kebutuhan relevan terbukti.

## 6.5 Cart & Checkout — CHK

| ID | Requirement | Priority | Acceptance Criteria |
|---|---|---|---|
| CHK-001 | Buyer dapat menambah, mengubah, dan menghapus item cart. | MUST | Cart memvalidasi product dan license option masih aktif. |
| CHK-002 | Sistem menghitung subtotal, discount, fee, tax, dan total di server. | MUST | Harga yang dikirim browser tidak pernah menjadi sumber kebenaran. |
| CHK-003 | Sistem mencegah perubahan harga setelah order dibuat tanpa mekanisme amendment. | MUST | Order item menyimpan snapshot harga, currency, license, creator, dan fee. |
| CHK-004 | Sistem mencegah duplicate order akibat double submit. | MUST | Gunakan idempotency key atau mekanisme equivalent pada checkout initiation. |
| CHK-005 | Sistem mendukung aturan guest checkout atau authenticated-only sesuai keputusan produk. | TBD | Tidak boleh diimplementasikan sebelum policy diputuskan. |
| CHK-006 | Cart expired dibersihkan secara berkala. | SHOULD | Cleanup job idempotent dan tidak menghapus cart aktif. |

## 6.6 Order & Payment — PAY

### Aturan inti

- Order, payment attempt, payment transaction, refund, dan payout adalah entitas berbeda.
- Satu order dapat memiliki beberapa payment attempt sesuai aturan retry.
- Status paid hanya ditentukan setelah verifikasi server-side yang sah.
- Browser redirect `success` tidak membuktikan pembayaran berhasil.
- Webhook dapat datang lebih dari sekali, terlambat, atau tidak berurutan; handler harus idempotent dan tahan replay.
- Amount dan currency yang diverifikasi harus cocok dengan order snapshot.

| ID | Requirement | Priority | Acceptance Criteria |
|---|---|---|---|
| PAY-001 | Sistem membuat order snapshot sebelum mengarahkan buyer ke gateway. | MUST | Order item menyimpan item, creator, license, unit price, currency, discount, dan total. |
| PAY-002 | Sistem menggunakan adapter/interface payment gateway. | MUST | Domain order tidak bergantung pada SDK provider tertentu. |
| PAY-003 | Sistem memverifikasi webhook. | MUST | Signature/token/status/amount/currency diverifikasi sesuai dokumentasi provider. |
| PAY-004 | Webhook handler idempotent. | MUST | Event provider yang sama diproses satu kali secara bisnis. |
| PAY-005 | Sistem mencatat payment attempts dan raw event metadata yang aman. | MUST | Secret, full card data, dan data sensitif tidak disimpan. |
| PAY-006 | Sistem melakukan reconciliation. | SHOULD | Ada proses pembandingan internal dengan laporan/provider API. |
| PAY-007 | Sistem mendukung refund state dan ledger adjustment. | SHOULD | Refund tidak menghapus transaksi asli; tercatat sebagai transaksi terpisah. |

### Status order konseptual

`pending_payment → paid → fulfilled/completed`

Kemungkinan jalur lain:

- `pending_payment → expired`
- `pending_payment → cancelled`
- `pending_payment → payment_failed`
- `paid → partially_refunded/refunded`
- `paid → disputed/chargeback` bila provider mendukung

Status order dan status payment harus terpisah. Satu tidak boleh dipaksa mengikuti semua transisi yang sama.

### Provider

- Pilih **satu gateway domestik utama** untuk MVP berdasarkan negara entitas bisnis, settlement, metode pembayaran, fee, dokumentasi webhook, dispute/refund, dan dukungan operasional.
- Midtrans dan Xendit dapat dievaluasi sebagai kandidat domestik.
- Stripe/PayPal dapat dievaluasi untuk cakupan internasional bila eligibility, onboarding, dan settlement bisnis sesuai.
- Jangan membangun tiga gateway bersamaan sebelum alur dasar satu provider stabil.

## 6.7 License & Entitlement — LIC

| ID | Requirement | Priority | Acceptance Criteria |
|---|---|---|---|
| LIC-001 | Creator dapat menawarkan license option yang disetujui platform. | MUST | Setiap option mempunyai nama, deskripsi, batas penggunaan, dan harga. |
| LIC-002 | Buyer dapat memilih lisensi sebelum checkout. | MUST | License option tersimpan dalam order item snapshot. |
| LIC-003 | Sistem menerbitkan entitlement setelah order paid. | MUST | Entitlement mengarah ke buyer, order item, produk, versi asset, dan license snapshot. |
| LIC-004 | Buyer dapat melihat purchase library. | MUST | Hanya entitlement milik buyer yang tampil. |
| LIC-005 | Sistem dapat mengubah status entitlement berdasarkan refund/dispute policy. | MUST | Perubahan tercatat dan tidak menghapus histori entitlement. |
| LIC-006 | Sistem membuat bukti lisensi/receipt. | SHOULD | Dokumen dapat diverifikasi terhadap order dan versi terms yang dibeli. |

Contoh dimensi lisensi yang mungkin dipakai: desktop, webfont, app, ePub, server, broadcast, atau jenis lain. Nama, batas penggunaan, unit pengukuran, dan cara perhitungan harga wajib disahkan oleh Product Owner serta ditinjau secara legal. Dokumen ini bukan nasihat hukum dan tidak mengasumsikan satu model lisensi cocok untuk semua foundry.

## 6.8 Storage & Digital Delivery — STR

### Pemisahan asset

1. **Public assets:** cover, preview image, gallery, dan aset pemasaran yang memang boleh diakses publik.
2. **Private master assets:** font files berbayar, source bundle, readme, license attachment, dan file unduhan pembeli.
3. **Quarantine/staging assets:** objek baru yang belum lolos pemeriksaan.
4. **Derived assets:** thumbnail, specimen rendering, preview subset, atau format turunan dengan aturan akses sendiri.

### Requirement

| ID | Requirement | Priority | Acceptance Criteria |
|---|---|---|---|
| STR-001 | Master file produk berbayar disimpan privat. | MUST | Bucket private, Block Public Access aktif, IAM minimum privilege. |
| STR-002 | Upload memakai object key yang dibuat server. | MUST | Nama file dari client tidak dipakai sebagai key final. |
| STR-003 | Upload dapat dilakukan langsung ke object storage dengan presigned upload bila sesuai. | SHOULD | Upload URL dibatasi pada object/method/header/TTL yang diperlukan. |
| STR-004 | Sistem memvalidasi ukuran, checksum, MIME/magic bytes, dan format yang diizinkan. | MUST | File invalid masuk rejected/quarantine dan tidak dapat dipublikasikan. |
| STR-005 | Sistem mendukung multipart upload untuk file besar. | SHOULD | Incomplete multipart upload dibersihkan oleh lifecycle/cleanup job. |
| STR-006 | Sistem menjalankan scanning/inspection sebelum file siap. | MUST | Asset tidak berstatus `ready` sebelum proses pemeriksaan selesai. |
| STR-007 | File memiliki immutable version key. | MUST | Update file membuat versi baru, bukan menimpa master yang dipakai transaksi lama. |
| STR-008 | Download memeriksa entitlement dan policy. | MUST | Request tanpa entitlement ditolak dan dicatat. |
| STR-009 | Download event dicatat dengan data minimum. | MUST | Catat entitlement, asset version, timestamp, result, dan risk metadata yang wajar. |

### Upload lifecycle

`initiated → uploading → uploaded → quarantined → scanning → validated → ready`

Jalur gagal:

- `uploading → failed`
- `scanning → rejected`
- `validated → rejected` bila integrity/metadata check gagal

### Download lifecycle

`request → authenticate → authorize entitlement → evaluate policy → issue temporary access → record result`

Presigned URL adalah bearer credential yang berlaku sampai kedaluwarsa dan dapat digunakan berulang sebelum expiry. Karena itu:

- Gunakan TTL singkat berdasarkan jenis asset dan kebutuhan UX.
- Simpan object key dan permission di server; jangan mempercayai key dari browser.
- Catat download grant/attempt dan terapkan limit pada application layer.
- Jika bisnis membutuhkan jaminan satu kali pakai atau revocation yang ketat, gunakan mekanisme delivery yang dapat memvalidasi setiap request atau signed edge token dengan policy yang sesuai; jangan mengklaim presigned URL biasa sebagai one-time URL.
- Pertimbangkan CloudFront signed URL/cookie atau download proxy berdasarkan biaya, skala, dan kebutuhan revoke.

### Font preview safety

Preview font yang dapat diakses publik harus merupakan specimen image atau turunan/subset yang memang diizinkan. Jangan mengekspos master font penuh sebagai preview publik jika hal tersebut bertentangan dengan lisensi atau kebijakan kreator.

## 6.9 Creator Sales, Commission & Payout — FIN

| ID | Requirement | Priority | Acceptance Criteria |
|---|---|---|---|
| FIN-001 | Komisi platform dihitung saat transaksi sesuai konfigurasi yang berlaku. | MUST | Rate/amount dan versi konfigurasi disimpan pada order/ledger snapshot. |
| FIN-002 | Creator melihat sales statement miliknya. | MUST | Statement tidak mencampurkan transaksi creator lain. |
| FIN-003 | Finance dapat melihat gross, fee, refund, adjustment, payable, dan payout. | MUST | Semua angka dapat ditelusuri ke transaksi sumber. |
| FIN-004 | Sistem menggunakan ledger append-only untuk pergerakan uang. | MUST | Koreksi dilakukan melalui reversal/adjustment entry, bukan mengubah histori. |
| FIN-005 | Sistem memiliki payout request dan approval workflow. | SHOULD | Payout memiliki status, reference provider, amount, currency, actor, dan timestamps. |
| FIN-006 | Sistem melakukan payout reconciliation. | SHOULD | Status internal dapat dibandingkan dengan provider/bank evidence. |

### Prinsip finance

- Jangan menjadikan `creator.balance` sebagai satu-satunya sumber kebenaran.
- Gunakan ledger entries yang tidak dihapus atau diubah secara destruktif.
- Pisahkan gross sales, discount funding, gateway fee, platform fee, creator payable, refund, reserve, adjustment, dan payout.
- Simpan nilai uang sebagai integer minor units atau tipe decimal yang konsisten dengan currency; jangan memakai floating point untuk perhitungan uang.
- Order dan ledger menyimpan currency code eksplisit.
- Aturan withholding period, minimum payout, reserve, payout fee, dan KYC adalah **TBD**.

## 6.10 Promotion & Marketing — MKT

Post-MVP module yang dapat mencakup:

- Coupon percentage/fixed amount.
- Usage limit per user/global/product/creator.
- Start/end date dan timezone.
- Minimum cart amount dan eligible license.
- Campaign landing pages.
- Abandoned cart notification.
- New product announcement.
- Referral/affiliate tracking.

Setiap promo harus tervalidasi server-side, memiliki kombinasi aturan yang tidak ambigu, dan disimpan dalam snapshot order. Promo tidak boleh mengubah harga setelah payment initiated.

## 6.11 Reviews & Wishlist — ENG

- Buyer hanya dapat memberikan review sesuai purchase/eligibility policy yang disahkan.
- Review dapat dimoderasi dan dilaporkan.
- Wishlist hanya dapat dibaca pemilik akun kecuali dibuka sebagai public collection.
- Rating aggregate dapat disimpan sebagai materialized value/cache, namun sumber review tetap terjaga.
- Tidak boleh menampilkan review yang dihapus/suspended atau mengubah review menjadi endorsement palsu.

## 6.12 Analytics & Reporting — ANA

Event minimum:

- `catalog.product_viewed`
- `catalog.search_performed`
- `catalog.specimen_interacted`
- `cart.item_added`
- `checkout.started`
- `payment.succeeded`
- `payment.failed`
- `order.fulfilled`
- `delivery.download_requested`
- `delivery.download_succeeded`
- `delivery.download_failed`
- `creator.product_submitted`
- `moderation.product_approved`
- `moderation.product_rejected`

Semua event memiliki `event_id`, `occurred_at`, `actor_id` bila ada, `correlation_id`, `source_module`, dan payload minimum. Hindari menyimpan PII atau data rahasia ke event analytics.

## 6.13 Notifications — NOT

- Email verification, password reset, order receipt, payment confirmation, download ready, creator status, product moderation, refund update, payout update.
- Template email memiliki versioning dan preview.
- Notification dispatch berjalan melalui queue setelah transaksi inti commit.
- Sistem mencatat delivery status provider, retry, dan suppression untuk alamat invalid/bounce sesuai provider.
- Email bukan satu-satunya sumber status order; aplikasi tetap menjadi source of truth.

## 6.14 Admin & Operational Settings — ADM/SET

- Dashboard operational metrics.
- User/creator review and suspension.
- Product moderation queue.
- Category/tag management.
- Order/payment/refund monitor.
- Commission and payout configuration.
- Feature flags dan maintenance mode.
- Email template administration jika disetujui.
- Audit log viewer dengan access policy.

Database settings hanya untuk konfigurasi bisnis non-secret. API key, AWS secret, webhook secret, database password, encryption key, dan private credentials tetap berada di environment secret store/secret manager, bukan di settings table.

---

# 7. Business Rules dan Invariants

Business invariants harus diterapkan di Domain/Application layer dan diuji terpisah dari Controller.

1. Produk hanya tampil di katalog jika statusnya `published`, tidak suspended, memiliki creator eligible, dan memenuhi syarat asset/metadata.
2. Creator hanya dapat mengubah resource yang dimilikinya atau yang secara eksplisit diberikan akses.
3. Order item menyimpan snapshot data produk, creator, lisensi, harga, currency, discount, platform fee, dan asset version yang berlaku ketika transaksi dibuat.
4. Total checkout dihitung server-side. Client hanya mengirim product/license identifiers dan kuantitas yang diizinkan.
5. Pembayaran hanya dianggap berhasil setelah verifikasi server-side terhadap provider.
6. Webhook duplikat tidak menghasilkan entitlement atau ledger entry ganda.
7. Entitlement hanya diterbitkan setelah state pembayaran yang sah dan commit order berhasil.
8. File berbayar tidak dapat diakses hanya dengan mengetahui ID/URL file.
9. Refund tidak menghapus transaksi lama; refund menghasilkan transaksi dan ledger adjustment terpisah.
10. Payout tidak boleh melebihi payable amount setelah memperhitungkan hold, refund, dispute, reserve, dan payout sebelumnya.
11. Perubahan fee, tax, license, dan harga tidak boleh mengubah snapshot order yang sudah dibuat.
12. Semua state transition harus divalidasi terhadap current state dan actor permission.
13. Setiap operasi finansial dan privilege change memiliki audit event.
14. Queue job harus idempotent atau mempunyai deduplication guard yang sesuai.
15. Event yang perlu dijamin terkirim setelah transaksi database commit harus menggunakan transactional outbox atau pola reliable equivalent.

---

# 8. Domain Architecture dan Bounded Context

## 8.1 Prinsip arsitektur

Gunakan **Modular Monolith** sebagai deployment unit awal, dengan modul domain yang terisolasi secara logis. DDD digunakan untuk memodelkan domain dan batas tanggung jawab. CQRS diterapkan secara pragmatis pada use case yang memiliki perbedaan kebutuhan read/write; tidak semua operasi CRUD harus dipaksa menjadi framework bus yang kompleks.

Tidak ada keharusan menjalankan Command Bus, Query Bus, atau Event Bus sebagai layanan terpisah. Pada tahap awal, handler dapat dipanggil secara langsung melalui application service/dispatcher di dalam satu proses PHP.

## 8.2 Daftar modul

| Modul | Owns | Tanggung jawab | Dependensi/kontrak utama |
|---|---|---|---|
| Identity | users, identities, sessions, roles/permissions (sesuai Shield) | Authentication, profile, permission | Auth context |
| Creator | creator_profiles, applications, stores | Onboarding, store identity, status creator | Identity contract |
| Catalog | products, families, styles, taxonomies, product versions | Font catalog, moderation state, metadata | Creator contract, Asset contract |
| Asset | asset_records, asset_versions, upload sessions | Upload, scan, transform, storage mapping | Object storage adapter |
| Search | search documents/index metadata | Search projection, facets, indexing | Catalog events |
| Cart | carts, cart_items | Cart lifecycle | Catalog pricing/eligibility query |
| Checkout | checkout_sessions, order drafts | Pricing, order initiation | Cart, Catalog, Promotion |
| Order | orders, order_items, order history | Purchase aggregate and state | Checkout, Payment, License |
| Payment | payment_attempts, provider_events, refunds | Gateway adapter, webhook, reconciliation | Order contract |
| License | license_templates, entitlements, license_snapshots | License choice and buyer rights | Order, Asset |
| Delivery | download_grants, download_events | Download authorization and delivery | Entitlement, Asset |
| Finance | ledger_accounts, ledger_entries, payout_requests | Commission, creator payable, payout | Order, Payment |
| Promotion | coupons, campaigns, redemption | Discount and promotion | Catalog, Checkout |
| Engagement | reviews, wishlists, collections | Buyer engagement | Identity, Catalog, Order eligibility |
| Notification | notification_outbox, delivery_attempts | Email/notification | Domain events |
| Analytics | event records, aggregates | Funnel, reporting projection | Domain events |
| Admin | operational workflows, audit views | Platform operations | Permission-protected module contracts |
| Settings | dynamic business settings | Runtime business configuration | Typed settings interface |

Tidak setiap modul perlu dibuat pada hari pertama. Modul yang masuk MVP diimplementasikan terlebih dahulu; modul post-MVP boleh dibuat saat requirement-nya masuk roadmap aktif.

## 8.3 Aturan komunikasi antar-modul

- Modul lain tidak boleh memanggil Model private milik modul tetangga.
- Modul lain tidak boleh menulis langsung ke tabel yang dimiliki modul tetangga.
- Baca lintas modul dilakukan melalui Query/Read Contract yang eksplisit.
- Perubahan state lintas modul diberitahukan melalui Domain Event atau Application Contract.
- Event asinkron bersifat eventually consistent; proses yang membutuhkan konsistensi transaksi harus tetap berada dalam satu database transaction/use case yang terkoordinasi.
- Gunakan Transactional Outbox untuk event penting yang harus terbit setelah transaksi database commit.
- Semua event memiliki schema/version agar perubahan payload dapat dikelola.

## 8.4 Contoh Domain Events

- `CreatorApplicationSubmitted`
- `CreatorApproved`
- `ProductSubmittedForReview`
- `ProductApproved`
- `ProductPublished`
- `AssetUploaded`
- `AssetValidationPassed`
- `OrderCreated`
- `PaymentInitiated`
- `PaymentSucceeded`
- `PaymentFailed`
- `OrderPaid`
- `EntitlementGranted`
- `DownloadRequested`
- `DownloadCompleted`
- `RefundApproved`
- `RefundProcessed`
- `PayoutRequested`
- `PayoutCompleted`

Event adalah fakta yang sudah terjadi, bukan perintah. Gunakan Command untuk meminta perubahan; gunakan Event untuk mengumumkan perubahan yang sudah committed.

---

# 9. Struktur Layer dan Folder CodeIgniter 4

## 9.1 Usulan struktur repository

```text
project-root/
├── app/
│   ├── Config/
│   │   ├── Autoload.php
│   │   ├── Modules.php
│   │   ├── Routes.php
│   │   ├── Filters.php
│   │   ├── Services.php
│   │   └── ...
│   ├── Commands/                 # CLI lintas modul (bila diperlukan)
│   ├── Common/                   # Shared kernel yang sangat kecil
│   └── Database/                 # migration/seed inti bila diperlukan
├── modules/
│   ├── Identity/
│   ├── Creator/
│   ├── Catalog/
│   ├── Asset/
│   ├── Search/
│   ├── Cart/
│   ├── Checkout/
│   ├── Order/
│   ├── Payment/
│   ├── License/
│   ├── Delivery/
│   ├── Finance/
│   ├── Promotion/
│   ├── Engagement/
│   ├── Notification/
│   ├── Analytics/
│   ├── Admin/
│   └── Settings/
├── public/
├── resources/
│   ├── css/
│   ├── js/
│   └── images/
├── tests/
│   ├── unit/
│   ├── feature/
│   ├── integration/
│   └── architecture/
├── writable/
├── docs/
│   ├── PRD.md
│   ├── ARCHITECTURE.md
│   ├── ROADMAP.md
│   ├── CHECKPOINTS.md
│   ├── ADR/
│   └── runbooks/
├── composer.json
├── package.json
├── vite.config.js
└── README.md
```

## 9.2 Struktur standar di dalam modul

```text
modules/Catalog/
├── Config/
│   ├── Routes.php
│   ├── Services.php
│   └── Registrar.php          # bila diperlukan
├── Domain/
│   ├── Entity/
│   ├── ValueObject/
│   ├── Enum/
│   ├── Contract/
│   ├── Event/
│   ├── Exception/
│   └── Service/
├── Application/
│   ├── Command/
│   ├── Query/
│   ├── DTO/
│   ├── Handler/
│   └── Contract/
├── Infrastructure/
│   ├── Persistence/
│   │   ├── Model/
│   │   ├── Repository/
│   │   └── Mapper/
│   ├── Event/
│   └── Adapter/
├── Presentation/
│   ├── HTTP/
│   │   ├── Controller/
│   │   ├── Request/
│   │   └── Resource/
│   ├── Cell/
│   └── View/
├── Database/
│   ├── Migrations/
│   └── Seeds/
└── Tests/
```

Nama folder dapat disesuaikan dengan standar repository, tetapi dependency direction harus tetap terjaga.

## 9.3 Dependency direction

- `Domain` tidak bergantung pada CodeIgniter, database, HTTP, Redis, atau SDK eksternal.
- `Application` mengorkestrasi use case dan bergantung pada kontrak domain/application.
- `Infrastructure` mengimplementasikan kontrak dengan Model, Query Builder, Redis, S3, dan SDK.
- `Presentation` menerima request, memvalidasi input, memanggil use case, dan membentuk response.
- Controller tidak mengandung SQL, pricing rule, state transition, atau payment SDK calls.

## 9.4 CodeIgniter 4 integration notes

- Gunakan PSR-4 namespace untuk setiap modul melalui `app/Config/Autoload.php`.
- Aktifkan dan batasi module/service discovery melalui `app/Config/Modules.php` sesuai kebutuhan.
- Route file modul dapat didiscover sesuai konfigurasi modules; periksa prioritas route dan konflik wildcard.
- Gunakan Registrar untuk registrasi konfigurasi/filters sesuai mekanisme CI4 modern; jangan mengadopsi pola registrasi filter lama yang sudah deprecated.
- Gunakan `view_cell()` untuk komponen presentasi yang reusable, bukan sebagai pengganti application service atau mekanisme pemanggilan antar-modul.
- Nonaktifkan Auto Routing yang tidak diperlukan dan definisikan route eksplisit.
- Gunakan `Services`/dependency injection seam yang jelas untuk adapter dan application handler.

---

# 10. Database Design — Logical Model

Schema final dibuat melalui ERD dan migration. Tabel berikut adalah logical entities yang perlu dipertimbangkan, bukan perintah untuk membuat semua tabel sebelum modul aktif.

## 10.1 Identity & Creator

- `users`
- `user_profiles`
- `creator_applications`
- `creator_profiles`
- `creator_stores`
- `creator_payout_profiles` (minimalkan data sensitif; gunakan token/reference provider bila tersedia)

## 10.2 Catalog & Assets

- `categories`
- `tags`
- `products`
- `product_versions`
- `font_families`
- `font_styles`
- `font_metadata`
- `product_category_map`
- `product_tag_map`
- `product_assets`
- `assets`
- `asset_versions`
- `asset_upload_sessions`
- `asset_scan_results`

## 10.3 Commerce

- `carts`
- `cart_items`
- `checkout_sessions`
- `orders`
- `order_items`
- `order_status_histories`
- `payment_attempts`
- `payment_transactions`
- `payment_webhook_events`
- `refunds`
- `entitlements`
- `license_templates`
- `license_snapshots`
- `download_grants`
- `download_events`

## 10.4 Finance

- `ledger_accounts`
- `ledger_transactions`
- `ledger_entries`
- `commission_rules`
- `creator_statements`
- `payout_requests`
- `payout_transactions`
- `payout_reconciliation_items`

## 10.5 Engagement & Operations

- `reviews`
- `wishlists`
- `wishlist_items`
- `coupons`
- `coupon_redemptions`
- `notifications`
- `notification_attempts`
- `audit_logs`
- `outbox_events`
- `failed_jobs` (mengikuti queue implementation)
- `settings` (mengikuti package/format konfigurasi)

## 10.6 Standar database

- Gunakan primary key dan foreign key yang konsisten. Pilih BIGINT atau UUID/ULID melalui ADR; jangan campur tanpa alasan.
- Semua tabel transaksi memiliki `created_at`, dan bila diperlukan `updated_at`, `deleted_at`, actor, dan version.
- Soft delete tidak boleh digunakan untuk menghapus jejak finansial atau entitlement secara semu.
- Harga dan uang menggunakan representasi yang aman dari floating point.
- Simpan currency code pada setiap record uang.
- Tentukan collation/charset UTF-8 yang mendukung nama internasional dan teks multibahasa.
- Tambahkan unique constraint untuk slug yang sesuai scope, idempotency key, external transaction ID, dan event provider ID.
- Indeks dirancang dari query yang nyata: `(status, published_at)`, `(creator_id, status)`, `(buyer_id, created_at)`, `(order_id, status)`, dan kombinasi lain berdasarkan EXPLAIN.
- Hindari terlalu banyak indeks pada tabel write-heavy.
- Gunakan migration versioned; perubahan schema harus backward-compatible untuk rolling deployment bila deployment strategy membutuhkannya.

## 10.7 Snapshot dan historisasi

Order item harus menyimpan snapshot minimum:

- Product ID dan nama produk saat pembelian.
- Creator/store ID dan nama yang relevan saat transaksi.
- License option ID plus immutable terms/version snapshot.
- Unit price, currency, discount, tax/fee jika ada, total.
- Product/asset version yang menjadi dasar fulfillment.

Perubahan judul, deskripsi, harga, atau lisensi di masa depan tidak boleh mengubah invoice atau hak pembelian yang sudah terjadi.

---

# 11. API dan HTTP Contract

## 11.1 Prinsip

- Route dikelompokkan berdasarkan resource dan use case.
- Request validation dilakukan sebelum use case dieksekusi.
- Response memiliki format konsisten untuk success dan error.
- Gunakan HTTP status code secara konsisten.
- Pagination, filtering, sorting, dan search memiliki parameter yang terdokumentasi.
- API publik/partner menggunakan versioning dan rate limit terpisah dari web route internal.
- API tidak mengungkap internal exception, SQL, stack trace, secret, atau object key privat.

## 11.2 Contoh route groups

```text
/public
  GET  /catalog/products
  GET  /catalog/products/{slug}
  GET  /catalog/categories
  GET  /creators/{slug}

/account
  GET  /me
  GET  /me/orders
  GET  /me/library
  POST /me/downloads/{entitlementId}

/creator
  GET    /dashboard
  GET    /products
  POST   /products
  PATCH  /products/{id}
  POST   /products/{id}/submit
  POST   /assets/upload-intents
  POST   /assets/{id}/complete
  GET    /sales

/checkout
  POST /sessions
  POST /sessions/{id}/confirm

/webhooks
  POST /payments/{provider}

/admin
  GET  /moderation/products
  POST /moderation/products/{id}/approve
  POST /moderation/products/{id}/reject
  GET  /finance/reconciliation
```

Route di atas adalah contoh kontrak, bukan final route naming.

## 11.3 Error response

Format error harus memuat `code`, `message`, `request_id`, dan `errors` bila ada. Jangan mengirim stack trace ke client pada production.

Contoh konseptual:

```json
{
  "error": {
    "code": "PRODUCT_NOT_PURCHASABLE",
    "message": "Produk tidak tersedia untuk dibeli.",
    "request_id": "req_xxx",
    "errors": []
  }
}
```

---

# 12. Integrasi Eksternal

## 12.1 Object Storage dan CDN

- Abstraksikan provider dalam `ObjectStorageInterface`.
- AWS S3 menjadi kandidat utama; S3-compatible storage dapat dipertimbangkan melalui adapter.
- Pisahkan public preview origin dan private master storage.
- Terapkan Block Public Access dan bucket policy minimum privilege.
- Gunakan encryption at rest sesuai threat model dan provider capability.
- Gunakan TLS untuk transfer.
- Simpan bucket, region, object key, content type, checksum, size, encryption metadata, dan version pada database; jangan simpan secret credential di record asset.
- Terapkan lifecycle rule untuk quarantine, temporary upload, incomplete multipart upload, dan retention sesuai kebijakan.
- Gunakan CDN untuk public preview assets; private delivery menggunakan signed access sesuai policy.

**Catatan implementasi:** jangan mewajibkan `ACL => private` sebagai satu-satunya kontrol. Pada konfigurasi S3 modern dengan Object Ownership/ACLs disabled, ACL dapat tidak diperlukan atau ditolak. Keamanan harus bertumpu pada private bucket, Block Public Access, bucket policy, IAM, dan signing strategy.

## 12.2 Payment Gateway Adapter

Kontrak konseptual:

```php
interface PaymentGatewayInterface
{
    public function createPayment(PaymentRequest $request): PaymentResult;
    public function verifyWebhook(WebhookRequest $request): VerifiedPaymentEvent;
    public function refund(RefundRequest $request): RefundResult;
    public function getTransaction(string $providerReference): PaymentStatus;
}
```

Method final menyesuaikan kemampuan provider. Jangan menganggap semua gateway mendukung refund, recurring, atau status inquiry dengan format sama.

## 12.3 Email Provider

- Email dihasilkan dari template versioned.
- Pengiriman asynchronous untuk email transaksi.
- Provider adapter memetakan accepted, delivered, bounced, rejected, dan deferred jika tersedia.
- Retry hanya untuk error transient; invalid address/permanent errors tidak boleh diulang tanpa batas.

## 12.4 Queue dan Scheduler

Gunakan queue untuk:

- Email delivery.
- Asset scanning/transformation.
- Search indexing.
- Analytics aggregation.
- Webhook side effects setelah verifikasi awal.
- Creator statement generation.
- Reconciliation dan notification.

Job wajib memiliki retry policy, timeout, idempotency key, failed-job handling, observability, dan strategi poison-message/DLQ. Jangan menjalankan pekerjaan kritis tanpa batas retry.

Scheduler dipakai untuk cart expiration, cleanup, reconciliation, report generation, data retention, dan maintenance jobs.

---

# 13. Konfigurasi dan Environment Management

## 13.1 Statis/secret vs dinamis

| Jenis | Lokasi | Contoh |
|---|---|---|
| Secret/infrastructure | Environment/secret manager | DB password, AWS credentials, payment secret, encryption key |
| Deployment config | Environment/config file | Base URL, environment, trusted proxy, log level |
| Business settings | Database settings | Site name, platform fee, max download attempts, maintenance mode |
| Feature flags | Database/config service | Beta feature enablement per environment/role |

Jangan pernah menyimpan secret API key sebagai dynamic business setting yang dapat dibaca admin umum.

## 13.2 Contoh dynamic settings

| Key | Type | Validation | Default |
|---|---|---|---|
| `Marketplace.siteName` | string | non-empty, length limited | TBD |
| `Marketplace.platformFeePercent` | decimal/basis points | min/max policy | TBD |
| `Marketplace.downloadAttemptLimit` | integer | positive bounded | TBD |
| `Marketplace.downloadUrlTtlSeconds` | integer | provider/policy range | TBD |
| `Marketplace.activePaymentProviders` | array | allow-listed provider IDs | TBD |
| `Marketplace.maintenanceMode` | boolean | boolean | false |
| `Marketplace.defaultCurrency` | ISO currency code | allow-listed | TBD |

Setiap perubahan setting harus menyimpan actor, old value/new value yang aman, timestamp, alasan, dan cache invalidation. Setting dengan dampak finansial harus memiliki approval policy.

---

# 14. Security, Privacy, dan Abuse Prevention

## 14.1 Security baseline

Gunakan OWASP Top 10:2025 sebagai referensi risiko aplikasi web. Untuk API, tambahkan kontrol authorization, authentication, resource consumption, inventory, dan business-flow abuse sesuai attack surface.

### Layer 1 — Infrastructure & Transport

- HTTPS wajib.
- HSTS sesuai deployment topology.
- Secure, HttpOnly, SameSite cookies sesuai flow.
- Trusted proxy hanya dari konfigurasi proxy yang disetujui.
- Security headers dan CSP yang diuji terhadap frontend.
- CORS allowlist; jangan memakai wildcard bersama credentials.
- Database dan Redis tidak diekspos publik.
- Admin endpoints dibatasi melalui authentication, permission, throttling, dan bila perlu network policy.

### Layer 2 — Authentication & Authorization

- Gunakan CodeIgniter Shield.
- Session rotation dan invalidation.
- MFA untuk privileged users sesuai policy.
- Rate limit login, password reset, registration, dan sensitive actions.
- Deny-by-default permissions.
- Object-level authorization untuk semua resource ID.
- Re-authentication untuk payout profile changes, password, role grants, dan tindakan keuangan.

### Layer 3 — Input & Data

- Validation allowlist pada request.
- Prepared statements/Query Builder bindings.
- Hindari dynamic SQL identifier dari input user.
- Escape output kontekstual.
- Upload validation menggunakan ekstensi + MIME + magic bytes + size + checksum.
- File names tidak dipercaya.
- Rate/size limit pada upload dan API.
- Proteksi mass assignment melalui allowed fields/DTO mapping.

### Layer 4 — Payment & Webhook

- Verifikasi signature/token sesuai provider.
- Validasi provider reference, amount, currency, order reference, dan transaction status.
- Idempotency dan replay protection.
- CSRF exemption hanya pada endpoint webhook yang memang server-to-server dan dilindungi verifikasi kriptografi/provider.
- IP allowlist hanya sebagai defense tambahan bila provider menyediakan daftar resmi dan mekanisme update.
- Jangan mengandalkan success redirect dari browser.
- Simpan payload webhook hanya sesuai kebutuhan audit; redact secrets dan sensitive data.

### Layer 5 — Asset Protection

- Master files private by default.
- Public preview dipisah secara fisik/logis.
- Object key bersifat opaque dan tidak mudah ditebak.
- Temporary access TTL singkat.
- Download authorization pada setiap pemberian grant.
- Download limits dan anomaly detection.
- Scan quarantine assets.
- Prevent path traversal, archive bomb, malformed file, dan oversized payload.

### Layer 6 — Logging, Audit & Alerting

- Audit role changes, moderation decisions, payout, refund, payment reconciliation, asset access, dan settings changes.
- Correlation ID/trace ID untuk setiap request dan queue job.
- Log tidak berisi password, access token, session ID, webhook secret, payment secret, presigned URL utuh, atau data sensitif.
- Alert untuk webhook signature failures, repeated auth failures, abnormal download volume, payout mismatch, queue backlog, storage scan failure, dan elevated 5xx.

## 14.2 Privacy

- Kumpulkan data pribadi minimum yang diperlukan.
- Definisikan tujuan penggunaan data, dasar pemrosesan, retensi, dan penghapusan sesuai hukum yang berlaku untuk entitas bisnis dan pasar target.
- Sediakan proses akses/koreksi/penghapusan data bila diwajibkan.
- Retensi transaksi/ledger mengikuti kewajiban hukum dan audit, bukan dihapus mengikuti permintaan umum tanpa kajian.
- Pisahkan data publik creator dari data payout/KYC.
- Lakukan legal review untuk ketentuan platform, lisensi font, refund, pajak, perlindungan data, dan kewajiban operasional lokal.

## 14.3 Threat model minimum

| Asset | Threat | Control |
|---|---|---|
| Master font files | Unauthorized download | Private bucket, entitlement checks, signed access, audit |
| Creator account | Account takeover | Password hashing, MFA, rate limit, session controls |
| Admin account | Privilege abuse | MFA, granular permissions, audit, re-authentication |
| Payment state | Forged webhook/client callback | Signature verification, amount check, idempotency |
| Creator earnings | Ledger tampering | Append-only ledger, restricted writes, reconciliation |
| Buyer data | Cross-user access | Object-level authorization, negative tests |
| Upload pipeline | Malicious/malformed file | Quarantine, file validation, scanning, size limits |
| Application availability | Bot/abuse traffic | Throttling, WAF/CDN rules, queue isolation |

---

# 15. Performance, Caching, dan Scalability

## 15.1 Query standards

- Tidak menggunakan `SELECT *` untuk read path yang diketahui.
- Tidak melakukan query relasi di dalam loop (N+1).
- Gunakan join/eager loading/IN query atau read projection yang sesuai.
- Gunakan `EXPLAIN` untuk query penting.
- Gunakan keyset pagination untuk dataset besar/feeds dengan urutan stabil.
- OFFSET pagination diperbolehkan untuk halaman kecil atau dataset terbatas setelah benchmark.
- Gunakan batch insert/update dan chunk processing untuk job besar.
- Hindari menghitung aggregate mahal berulang kali pada setiap page view.

## 15.2 Cache-aside

Target cache awal:

- Category tree.
- Product taxonomy/facets yang stabil.
- Homepage curated products.
- Public creator/store profile.
- Public product detail projection.
- Non-sensitive settings.
- Aggregated counters yang tidak memerlukan real-time exactness.

Aturan:

- Cache key menggunakan namespace dan version.
- Setiap write use case menentukan invalidation strategy.
- Cache tidak pernah menjadi source of truth untuk payment, order ownership, entitlement, atau ledger.
- Hindari cache personal/sensitive data tanpa partitioning dan policy.
- TTL ditetapkan dari pola perubahan data dan kebutuhan UX, bukan satu nilai global.

## 15.3 Search scaling

- Awali dengan database search yang sudah diukur.
- Buat `SearchIndexingPort` agar engine bisa diganti.
- Indexing berjalan asynchronous melalui Catalog events.
- Search projection boleh eventual consistent; halaman detail dan checkout membaca source-of-truth Catalog.
- Pantau indexing lag dan dead-letter events.

## 15.4 Read/write scaling

- Pertahankan satu primary database saat MVP.
- Read replicas baru dipakai ketika pengukuran menunjukkan bottleneck read dan consistency requirements memungkinkan.
- Jangan menambah replica tanpa memahami replication lag.
- Finance/payment/entitlement reads yang memerlukan consistency harus tetap memakai source yang konsisten.
- Pertimbangkan partitioning/archiving hanya saat row volume dan query profile membuktikannya.

## 15.5 Capacity and load testing

Test setidaknya:

- Catalog listing dan search pada data volume realistis.
- Product detail traffic dengan preview assets.
- Checkout concurrency dan duplicate submit.
- Webhook burst dan duplicate webhook.
- Download authorization burst.
- Queue backlog dan retry behavior.
- Creator dashboard/report query.
- Database connection saturation dan cache outage.

Catat baseline throughput, p50/p95/p99 latency, error rate, CPU, memory, DB utilization, cache hit ratio, queue depth, dan storage egress.

---

# 16. Frontend, UX, Accessibility, dan SEO

## 16.1 Frontend baseline

- CI4 views sebagai baseline render publik dan dashboard.
- Vite untuk bundling CSS/JavaScript/TypeScript.
- Component dan interaction behavior terpisah dari domain business rules.
- Progressive enhancement untuk form, filters, specimen interactions, dan dashboard widgets.
- Design tokens dan reusable UI components dipelihara dalam satu sistem.
- Bila React/Next.js dipilih untuk frontend terpisah, keputusan tersebut harus dibuat melalui ADR dan API contract; jangan mencampur dua rendering architecture tanpa tujuan yang jelas.

## 16.2 Halaman inti

**Public:** Home, Search/Explore, Category, Product Detail, Creator Store, Pricing/License explanation, About, Help, Legal.

**Buyer:** Account, Purchase Library, Order Detail, Download History, Wishlist, Profile, Security.

**Creator:** Dashboard, Products, Product Editor, Asset Manager, Moderation Status, Sales, Statements, Payouts, Store Profile.

**Admin:** Overview, Users, Creators, Product Moderation, Catalog Taxonomy, Orders, Payments, Refunds, Finance, Payouts, Coupons, Analytics, Settings, Audit Logs.

## 16.3 Product detail UX

Product detail idealnya menyediakan:

- Font specimen interaktif dengan sample text default yang dapat diedit.
- Family/style selector.
- Weight/width/style information.
- Language/glyph coverage jika data tersedia dan tervalidasi.
- Preview image/gallery.
- Creator/foundry identity.
- License summary dan link ke full terms.
- Harga per license option.
- Related fonts berdasarkan kategori/tag yang transparan.
- CTA purchase yang jelas.

## 16.4 Accessibility

- Target WCAG 2.2 AA untuk alur inti sejauh memungkinkan.
- Semua form memiliki label, error association, dan keyboard support.
- Focus state terlihat.
- Modal memiliki focus management dan escape behavior yang benar.
- Warna bukan satu-satunya pembawa informasi status.
- Chart memiliki summary/table alternatif.
- Preview text dan interactive specimen dapat digunakan dengan keyboard.

## 16.5 SEO

- URL slug stabil dan canonical yang benar.
- Unique title dan meta description untuk kategori dan produk.
- Server-rendered product content untuk crawler.
- Sitemap hanya menyertakan URL publik/indexable.
- Robots directives untuk admin, buyer account, checkout, dan private pages.
- Structured data hanya bila sesuai data produk dan pedoman search engine.
- Open Graph/social preview image.
- Redirect 301 untuk slug changes bila diperlukan.
- Hindari duplicate pages dari filter parameter tanpa canonical/indexing policy.
- Content tidak boleh mengklaim karakter/glyph coverage yang tidak benar.

---

# 17. Observability, Reliability, dan Operations

## 17.1 Logging

Log terstruktur memuat timestamp, severity, environment, request ID, correlation ID, module, action, duration, actor ID pseudonymous bila sesuai, dan result. PII serta credentials harus di-redact.

## 17.2 Metrics

- HTTP request count, latency, error rate.
- DB query latency, connection count, slow query count.
- Redis latency, hit/miss, memory.
- Queue depth, job age, failure count, retry count.
- Webhook received/verified/rejected/duplicate count.
- Payment reconciliation mismatch.
- Storage upload failures, scan failures, download success/failure.
- Email provider delivery/bounce metrics.

## 17.3 Health checks

- Liveness: proses aplikasi hidup.
- Readiness: dependency yang wajib untuk menerima traffic siap.
- Worker health: worker aktif dan queue tidak mengalami backlog abnormal.
- Dependency health: database, Redis, object storage, payment/email provider sesuai observability dan bukan endpoint publik yang membocorkan detail.

## 17.4 Backup & Disaster Recovery

- Definisikan RPO dan RTO yang disetujui Product Owner/Operations.
- Backup database otomatis dan terenkripsi.
- Object storage versioning/replication/lifecycle sesuai biaya dan kebutuhan pemulihan.
- Backup credentials dipisah dari credential aplikasi.
- Restore test dilakukan berkala dan bukti hasil disimpan.
- Runbook untuk payment outage, queue backlog, storage outage, database failover, compromised admin, dan accidental deletion.

## 17.5 Deployment

- Environment terpisah: local, testing, staging, production.
- CI menjalankan test, static analysis, coding standards, dependency/security audit, migration check, dan frontend build.
- Production secrets tidak masuk repository.
- Migration deployment memiliki urutan yang aman dan rollback/forward-fix strategy.
- Queue worker dan scheduler dikelola sebagai proses terpisah dengan restart policy.
- Release memiliki changelog, migration note, rollback note, dan monitoring window.

---

# 18. Testing Strategy dan Quality Gates

## 18.1 Unit tests

- Value Objects dan Domain Rules.
- Pricing calculation.
- Commission calculation.
- Product state transition.
- License snapshot generation.
- Entitlement rules.
- Download limit evaluation.
- Ledger invariants.
- Webhook event mapping/idempotency key generation.

## 18.2 Integration tests

- Repository dan migration.
- S3/storage adapter dengan fake/local-compatible test environment.
- Payment adapter sandbox.
- Queue dispatch and retry.
- Settings persistence dan cache invalidation.
- Search index projection.

## 18.3 Feature/API tests

- Buyer tidak dapat melihat order buyer lain.
- Creator tidak dapat mengubah produk milik creator lain.
- Draft/unapproved products tidak muncul di katalog.
- Buyer tanpa entitlement tidak dapat mengunduh master asset.
- Duplicate webhook tidak menciptakan paid order/entitlement ganda.
- Harga yang diubah di browser tidak mempengaruhi total server.
- Unauthorized role tidak dapat approve product atau payout.
- CSRF, rate limit, validation, dan session controls berjalan.

## 18.4 End-to-end tests

1. Creator onboarding → approval → product upload → moderation → publication.
2. Visitor search → specimen → cart → checkout → sandbox payment → order paid → library → download.
3. Creator sales view → finance statement → payout review.
4. Refund request → finance decision → provider refund → ledger adjustment → entitlement policy.

## 18.5 Quality gate per pull request

- Formatter/linter lulus.
- Static analysis lulus sesuai level proyek.
- Unit dan feature tests lulus.
- Tidak ada migration yang merusak data tanpa rencana.
- Dependency/security scan diperiksa.
- Tidak ada secret baru di repository.
- Architecture boundaries tidak dilanggar.
- UI states: loading, empty, error, success, disabled, permission denied ditangani.
- Acceptance criteria requirement ID terkait terpenuhi.

---

# 19. Roadmap dan Checkpoints

Estimasi durasi tidak ditetapkan di dokumen ini karena bergantung pada kapasitas tim, kesiapan desain, dan keputusan provider. Setiap checkpoint selesai berdasarkan bukti, bukan tanggal semata.

## Phase 0 — Product & Architecture Foundation

**Deliverables:**
- PRD disetujui.
- Scope MVP dan decision log.
- Domain map dan module ownership.
- ERD logical dan initial physical schema.
- Permission matrix.
- ADR stack, database, frontend delivery, storage, queue, payment provider.
- Repository conventions dan CI pipeline baseline.

**Gate:** tidak ada keputusan kritis yang masih implicit untuk fitur yang akan dibangun pada Phase 1.

## Phase 1 — Core Platform Foundation

**Deliverables:**
- CI4 application skeleton.
- PSR-4 module loading.
- Explicit routes dan security filters.
- Shield authentication.
- Role/permission baseline.
- Database migration framework.
- Redis/cache connection bila dibutuhkan.
- Logging, audit event baseline, error handling.
- Local/staging deployment baseline.

**Gate:** login, authorization, module routing, migration, test, dan deployment dapat direproduksi.

## Phase 2 — Creator & Catalog

**Deliverables:**
- Creator application/profile/store.
- Category/tag/classification management.
- Product/font family/style model.
- Product editor dan preview specimen.
- Product moderation workflow.
- Public catalog, category, search awal, product detail.
- SEO metadata dan sitemap dasar.

**Gate:** creator dapat membuat produk yang tervalidasi; moderator dapat memprosesnya; hanya produk eligible yang tampil publik.

## Phase 3 — Asset Pipeline & Delivery Foundation

**Deliverables:**
- Storage adapter.
- Public/private storage separation.
- Presigned upload atau controlled upload.
- Quarantine, validation, scan, checksum, immutable asset version.
- Preview generation.
- Entitlement-aware download endpoint.
- Download audit/limit.

**Gate:** master file tidak dapat diakses tanpa authorization; file invalid tidak dapat dipublikasikan; versi asset dapat ditelusuri.

## Phase 4 — Commerce & Payment

**Deliverables:**
- Cart dan checkout.
- Order/order item snapshot.
- Satu gateway domestik pada sandbox lalu production.
- Webhook verification/idempotency.
- Payment history.
- Paid order transition.
- Entitlement creation.
- Buyer purchase library dan receipt.

**Gate:** end-to-end purchase berjalan; duplicate webhook aman; tidak ada entitlement sebelum payment sah.

## Phase 5 — Finance, Creator Dashboard & Admin Operations

**Deliverables:**
- Commission rule snapshot.
- Append-only ledger.
- Creator sales statement.
- Payout request/approval flow sesuai scope.
- Admin dashboards dan moderation tools.
- Refund/dispute operational workflow.
- Audit log dan reconciliation report.

**Gate:** nilai order, komisi, payable, refund, dan payout dapat direkonsiliasi.

## Phase 6 — Hardening, Analytics & Growth

**Deliverables:**
- Performance profiling dan query optimization.
- Redis cache-aside dengan invalidation.
- Search improvements.
- Analytics funnel dan report.
- Email queue dan scheduler.
- Coupon/promotion bila disetujui.
- Security testing, load testing, backup restore test.
- Production runbooks dan operational dashboards.

**Gate:** production readiness checklist lulus dan risiko kritis ditangani/diterima secara eksplisit.

## 19.1 Definition of Done per checkpoint

Checkpoint hanya dapat ditandai `DONE` jika:

1. Requirement ID sudah dipetakan.
2. Implementasi sesuai layer dan module ownership.
3. Migration dan seed terkait tersedia.
4. Unit/integration/feature tests terkait lulus.
5. UI/API state relevan ditangani.
6. Security/authorization test dilakukan untuk use case sensitif.
7. Logging dan error handling tersedia tanpa secret leakage.
8. Dokumentasi dan API contract diperbarui.
9. Tidak ada blocker atau bug severity critical/high yang belum memiliki keputusan.
10. Bukti test, screenshot/log yang aman, dan daftar file perubahan tercantum di checkpoint report.

---

# 20. Production Readiness Checklist

## Product & Business
- [ ] Scope MVP telah disetujui.
- [ ] License terms, refund policy, payout policy, commission, dan fee disetujui.
- [ ] Negara/market yang didukung dan metode pembayaran jelas.
- [ ] Legal pages dan privacy policy telah direview.

## Security
- [ ] HTTPS dan secure headers aktif.
- [ ] Admin/finance MFA policy diterapkan.
- [ ] Authorization test lulus.
- [ ] Upload pipeline dan quarantine aktif.
- [ ] Master storage private dan Block Public Access aktif.
- [ ] Webhook signature/idempotency test lulus.
- [ ] Secret scanning dan dependency audit dilakukan.
- [ ] Log redaction diverifikasi.

## Commerce & Finance
- [ ] Order snapshot tervalidasi.
- [ ] Payment sandbox dan production credentials diverifikasi.
- [ ] Webhook replay/duplicate test lulus.
- [ ] Entitlement issuance test lulus.
- [ ] Ledger reconciliation test lulus.
- [ ] Refund/dispute runbook tersedia.

## Performance & Reliability
- [ ] Slow query audit dilakukan.
- [ ] Query utama diperiksa dengan EXPLAIN.
- [ ] N+1 audit dilakukan pada halaman katalog dan dashboard.
- [ ] Load test dilakukan dengan skenario realistis.
- [ ] Queue worker dan scheduler stabil.
- [ ] Backup restore test berhasil.
- [ ] Monitoring dan alert tersedia.

## Release
- [ ] Staging E2E selesai.
- [ ] Production migrations direview.
- [ ] Rollback/forward-fix plan tersedia.
- [ ] Runbook on-call tersedia.
- [ ] Release notes disiapkan.

---

# 21. Risiko dan Mitigasi

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Lisensi font tidak jelas | Sengketa hak penggunaan dan refund | License template, creator attestation, review policy, immutable snapshot, legal review |
| File master terekspos | Kerugian kreator dan reputasi | Private storage, short-lived access, entitlement checks, audit, access monitoring |
| Webhook duplikat/tidak berurutan | Order atau ledger ganda | Idempotency, provider event ID, state machine, reconciliation |
| Creator mengakses data kreator lain | Kebocoran data | Object-level authorization dan negative tests |
| Upload file berbahaya | Compromise atau service disruption | Quarantine, scanning, file validation, resource limits |
| Payout salah hitung | Kerugian finansial | Append-only ledger, snapshots, approvals, reconciliation |
| Cache stale | Informasi produk/harga salah | Clear invalidation contract; checkout baca source of truth |
| Search index tertinggal | Produk baru tidak ditemukan | Queue monitoring, reindex tooling, indexing lag alert |
| Dependency pihak ketiga tidak terawat | Security/compatibility risk | Package review, lockfile, SBOM/audit, adapter boundary |
| Scope MVP melebar | Keterlambatan dan kompleksitas | Prioritas MUST/SHOULD/MAY, checkpoint, ADR |
| Query database memburuk | Latency tinggi | EXPLAIN, slow query log, load test, indexes by evidence |

---

# 22. Open Decisions / TBD Register

Semua item di bawah harus diputuskan sebelum checkpoint yang bergantung padanya dimulai.

| ID | Keputusan | Opsi awal | Owner | Deadline checkpoint | Status |
|---|---|---|---|---|---|
| DEC-001 | Nama brand/domain marketplace | TBD | Product Owner | Phase 0 | OPEN |
| DEC-002 | Negara entitas bisnis dan market launch | Indonesia / global / bertahap | Product Owner | Phase 0 | OPEN |
| DEC-003 | Database utama | MySQL 8.4 / PostgreSQL versi supported | Tech Lead | Phase 0 | OPEN |
| DEC-004 | Frontend rendering baseline | CI4 Views + Vite / frontend terpisah | Tech Lead + Product | Phase 0 | OPEN |
| DEC-005 | PHP runtime baseline | 8.4 / 8.5 berdasarkan kompatibilitas dependency/hosting | Tech Lead | Phase 0 | OPEN |
| DEC-006 | Payment gateway MVP | Midtrans / Xendit / provider lain | Product + Finance | Phase 0 | OPEN |
| DEC-007 | Gateway internasional | Stripe / PayPal / provider lain | Product + Finance | Post-MVP | OPEN |
| DEC-008 | Currency MVP | IDR saja / IDR + USD | Product + Finance | Phase 0 | OPEN |
| DEC-009 | Guest checkout | Yes / No | Product | Phase 0 | OPEN |
| DEC-010 | Commission model | Flat % / tiered / per creator | Product + Finance | Phase 0 | OPEN |
| DEC-011 | Payout schedule/minimum/hold | TBD | Finance | Phase 5 | OPEN |
| DEC-012 | Refund & entitlement revocation | Policy-based options | Product + Legal | Phase 0 | OPEN |
| DEC-013 | License taxonomy dan terms | Perpetual/usage-based/custom | Product + Legal | Phase 0 | OPEN |
| DEC-014 | Creator verification/KYC | Provider dan level verifikasi | Finance + Legal | Phase 5 | OPEN |
| DEC-015 | S3/CDN provider dan region | AWS S3 + CloudFront / compatible | Tech Lead | Phase 0 | OPEN |
| DEC-016 | Upload size limits dan file types | Berdasarkan benchmark/policy | Tech Lead + Product | Phase 3 | OPEN |
| DEC-017 | Queue backend | Redis / database / RabbitMQ | Tech Lead | Phase 1 | OPEN |
| DEC-018 | Search engine | Database search / Meilisearch / OpenSearch | Tech Lead | Phase 2 | OPEN |
| DEC-019 | Guest/public preview policy | Image/subset/live specimen | Product + Creator Ops | Phase 2 | OPEN |
| DEC-020 | Multi-tenant architecture | Tidak untuk MVP; evaluasi kebutuhan masa depan | Product + Tech Lead | Post-MVP | OPEN |

---

# 23. Technology Baseline and Implementation Guidance

## 23.1 Recommended baseline

| Layer | Baseline proposal | Notes |
|---|---|---|
| Language | PHP 8.4; evaluate 8.5 | Pilih versi yang lolos dependency, extension, dan hosting compatibility tests. |
| Framework | CodeIgniter 4.7.x | Lock exact compatible version melalui Composer; upgrade security patch secara terkontrol. |
| Authentication | CodeIgniter Shield | Gunakan session untuk web dan token auth bila ada API use case yang jelas. |
| Database | MySQL 8.4 atau PostgreSQL supported version | Final selection melalui ADR dan query/JSON/operations review. |
| Cache | Redis | Cache, throttling, dan queue dapat berbagi platform tetapi perlu resource isolation. |
| Queue | `codeigniter4/queue` | Verifikasi stable release, driver, retry, dan operational requirements. |
| Scheduler | `codeigniter4/tasks` | Jalankan scheduler melalui proses terkelola dan monitoring. |
| Object Storage | AWS S3 | S3-compatible provider melalui adapter bila dibutuhkan. |
| CDN | CloudFront atau CDN setara | Pisahkan public preview dan private delivery. |
| Frontend assets | Vite | Integrasi via manifest/bridge yang dipelihara. Audit package pihak ketiga sebelum dipakai. |
| Testing | PHPUnit + CI4 testing utilities | Tambahkan architecture/feature tests. |
| Static analysis | PHPStan/Psalm sesuai adopsi tim | Level dinaikkan bertahap agar tidak menjadi blocker palsu. |

## 23.2 Package selection policy

Sebelum dependency ditambahkan:

1. Periksa dokumentasi resmi, release tags, PHP compatibility, CI4 compatibility, license, dan maintenance activity.
2. Periksa open security advisories dan dependency tree.
3. Tentukan apakah package digunakan melalui adapter atau menjadi dependency langsung domain.
4. Lock dependency dalam `composer.lock`/lockfile yang relevan.
5. Catat package dengan risiko maintenance atau minimum-stability non-stable dalam ADR.
6. Hindari package yang menduplikasi fitur inti CI4 tanpa manfaat jelas.

## 23.3 Upgrade policy

- Ikuti security release CodeIgniter dan dependency penting.
- Jalankan test suite pada staging sebelum upgrade production.
- Periksa breaking changes dan changelog setiap upgrade minor/major.
- Hindari menahan framework pada versi lama hanya karena package yang tidak terpelihara.
- Simpan compatibility matrix PHP, CI4, database driver, Redis extension, dan package utama.

---

# 24. Glossary

| Istilah | Definisi |
|---|---|
| Font Family | Kumpulan font styles yang dipasarkan sebagai satu keluarga produk |
| Font Style | Variasi family, misalnya Regular, Italic, Bold, atau style lainnya |
| Foundry | Kreator/studio yang merancang atau memiliki font |
| Specimen | Area pratinjau untuk menampilkan karakter dan tampilan font |
| Glyph Coverage | Informasi karakter/glyph yang didukung file font |
| License Option | Paket hak penggunaan yang dapat dibeli |
| Entitlement | Hak buyer untuk mengakses produk/file berdasarkan order dan license |
| Presigned URL | URL sementara yang ditandatangani untuk akses objek tertentu |
| Domain Event | Fakta bahwa sesuatu telah terjadi dalam domain |
| Command | Permintaan untuk mengubah state domain |
| Query | Permintaan membaca data tanpa mengubah state |
| Transactional Outbox | Pola untuk menyimpan event bersama perubahan DB agar publikasi event dapat diandalkan |
| Ledger | Catatan immutable atas pergerakan nilai finansial |
| Modular Monolith | Satu deployment unit dengan batas modul internal yang eksplisit |
| Bounded Context | Batas model dan bahasa domain yang memiliki makna konsisten |

---

# 25. Referensi Teknis Resmi

Referensi berikut dipakai untuk memvalidasi prinsip dan baseline teknis. Versi package tetap harus diperiksa ulang ketika implementasi dimulai.

1. CodeIgniter download/version information: https://codeigniter.com/download/
2. CodeIgniter 4 server requirements: https://codeigniter4.github.io/userguide/intro/requirements.html
3. CodeIgniter 4 Code Modules: https://codeigniter4.github.io/userguide/general/modules.html
4. CodeIgniter Shield documentation: https://shield.codeigniter.com/latest/
5. CodeIgniter Settings package: https://github.com/codeigniter4/settings
6. CodeIgniter Queue releases: https://github.com/codeigniter4/queue/releases
7. CodeIgniter Tasks: https://github.com/codeigniter4/tasks
8. AWS S3 presigned URLs: https://docs.aws.amazon.com/AmazonS3/latest/userguide/using-presigned-url.html
9. AWS S3 public access guidance: https://docs.aws.amazon.com/AmazonS3/latest/userguide/access-control-block-public-access.html
10. AWS S3 Object Ownership and ACL-disabled mode: https://docs.aws.amazon.com/AmazonS3/latest/userguide/about-object-ownership.html
11. OWASP Top 10:2025: https://top10.owasp.org/
12. OWASP API Security Project: https://owasp.org/www-project-api-security/

---

# 26. Changelog

| Version | Date | Changes |
|---|---|---|
| 1.0 | Initial template | Fondasi modular monolith CI4, CQRS/DDD, settings, storage, payment, analytics, query optimization, security, roadmap. |
| 2.0 | 16 Dec 2026 | Diubah menjadi PRD produk yang dapat dieksekusi; fokus font marketplace; ditambah goals/KPI, persona/permissions, MVP scope, journeys, requirement IDs, business invariants, bounded contexts, data entities, API contracts, secure asset pipeline, entitlement/license, finance ledger, testing, observability, roadmap/checkpoints, decision register, dan AI agent rules. Diperbarui dengan baseline CI4/OWASP dan koreksi kebijakan S3/presigned URL. |


---

# 27. Query, Data Fetching, Rendering, Storage, dan RBAC Guardrails

Requirement pada bagian ini berlaku untuk Admin, Storefront, Creator Portal, Customer Account, API, dan background jobs.

## 27.1 Server-side ownership

**MUST**
1. Database query, filtering, sorting, pagination, aggregation, authorization, pricing, entitlement checks, dan business-rule evaluation dilakukan di server melalui Application/Query Service dan Repository.
2. JavaScript hanya menangani interaksi presentasi: modal, drawer, tabs, dropdown, form feedback, preview UI, dan progressive enhancement.
3. Browser tidak boleh menerima dataset besar lalu memfilter, mengurutkan, menghitung total, atau menentukan permission sendiri.
4. Client hanya mengirim parameter yang diizinkan; server memvalidasi filter, sort allowlist, page/cursor, search term, dan batas hasil.
5. Harga, diskon, pajak, fee, total order, saldo, komisi, payout, refund, status pembayaran, entitlement, dan download authorization dihitung/divalidasi server-side.
6. SSR Controller memanggil Application Query Service dan meneruskan DTO/ViewModel siap render. View tidak melakukan query atau memanggil service eksternal.
7. Browser hanya menerima field yang dibutuhkan oleh halaman dan actor tersebut.

**MUST NOT**
- Fetch seluruh tabel lalu filter menggunakan JavaScript.
- Menentukan akses/permission atau kepemilikan resource di client.
- Menempatkan SQL, Query Builder, lazy ORM traversal, atau SDK eksternal di View/Component/Section/View Cell.

## 27.2 Query architecture dan pencegahan N+1

**MUST**
1. Gunakan explicit select/projection; hindari `SELECT *` pada read path yang diketahui.
2. Dilarang menjalankan query relasi di dalam loop render atau loop transform data, termasuk query tersembunyi dalam accessor, callback, lazy-loading, View Cell, presenter, dan component.
3. Ambil relasi dengan JOIN, eager loading terkontrol, `WHERE IN` batch query, atau dedicated read projection.
4. Lintas modul menggunakan Application Query Contract/read model, bukan membaca tabel internal modul lain.
5. Query count harus bounded dan tidak bertambah linear terhadap jumlah row.
6. Semua list endpoint menggunakan server-side pagination. Gunakan keyset/cursor untuk dataset besar; OFFSET hanya setelah pengukuran.
7. Terapkan maximum page size, filter range, sort allowlist, index, dan query timeout.
8. Dashboard menggunakan query agregat/batch/read projection; bukan satu query per KPI/card/chart.
9. Hindari aggregate mahal berulang; gunakan read model/cache dengan freshness dan invalidation contract.
10. Query penting wajib ditinjau memakai `EXPLAIN`/`EXPLAIN ANALYZE` pada data realistis.

Anti-pattern:
```php
foreach ($orders as $order) {
    // BAD: satu query customer untuk setiap order.
    $customer = $customerRepository->find($order->customerId());
}
```

Pola yang diharapkan:
```php
$orderRows = $orderReadRepository->paginateWithCustomerSummary($criteria);
// JOIN/projection atau batch query, bukan query per row.
```

**Query regression tests**
- Uji list page pada 1, 10, 50, dan maximum page-size rows.
- Pastikan jumlah query tidak naik satu-per-row.
- Pantau query count, DB time, slow query, rows examined, dan page/endpoint identifier.
- Prioritaskan Dashboard, Font Library, Order List, Transaction List, Creator Earnings, dan Customer Downloads.
- Ambang query count/latency ditentukan dari benchmark proyek, bukan angka universal yang ditebak.

## 27.3 Render path harus bebas side effect

1. `app/Views/admin/**` dan `app/Views/storefront/**` hanya merender data dari Controller/Application Query Service.
2. Layout, partial, section, component, banner, modal, dan View Cell tidak boleh memicu query tersembunyi, remote HTTP, S3 operation, file scan, image transformation, permission lookup berulang, atau business workflow.
3. View Cell bukan pengganti Application Service. Penggunaannya harus memiliki query contract, cache, dan query budget eksplisit.
4. Jangan melakukan upload, delete, copy, move, scan, metadata probe, presign, atau storage existence check saat render GET.
5. Modal dengan data mahal dirender saat dibutuhkan melalui endpoint server-side yang terotorisasi, bukan preload semua konten.
6. Output View deterministik terhadap ViewModel dan tidak mengubah state sistem.

## 27.4 Storage Service isolation

Storage Service (S3/local/CDN/object storage) adalah infrastructure adapter, bukan dependency rendering.

1. Storage operations hanya dipanggil melalui Application Use Case/Job dan `StoragePort`/adapter.
2. Render katalog/font detail membaca metadata/projection database: asset ID, internal object reference, status, MIME, dimensions, size, checksum, derivative URL yang aman.
3. Dilarang memanggil `exists`, `headObject`, `listObjects`, `getObject`, `putObject`, `deleteObject`, atau SDK request per item saat render.
4. Jangan membuat presigned URL saat membangun listing atau halaman yang tidak memerlukan file privat.
5. Preview publik memakai derivative yang telah dibuat asynchronous dan URL CDN/public yang aman.
6. Download berbayar meminta download grant melalui use case setelah authentication, object authorization, entitlement, expiry, dan download-limit checks. URL sementara dibuat hanya saat download diperlukan.
7. Font inspection, malware scan, metadata extraction, image resize, specimen generation, dan checksum dilakukan oleh upload pipeline/queue, bukan GET page request.
8. Storage outage tidak boleh menggagalkan seluruh dashboard/list jika metadata DB tersedia; tampilkan status asset dan monitor storage secara terpisah.
9. Storage health check dilakukan oleh scheduler/monitoring, bukan setiap page request.
10. Cache metadata/derivative URL dengan invalidation berbasis asset version. Jangan cache grant privat melewati batas keamanan.

Lifecycle:
```text
Upload -> Use Case -> Private Storage -> DB asset record
       -> Outbox -> Queue scan/inspect/transform
       -> DB derivative metadata -> View reads DB projection

Download -> Authenticate -> Authorize ownership/entitlement/limits
         -> Create audit/grant -> Short-lived URL or controlled stream
```

## 27.5 RBAC dan deduplikasi permission checks

1. Authentication filter membangun satu `ActorContext` per request: actor ID, tenant/store scope, role/permission version, correlation ID.
2. Permission snapshot di-resolve sekali per request dan disimpan dalam request-scoped authorization context.
3. Application Use Case memeriksa permission pada batas use case/resource. View hanya menerima capability flags.
4. Dilarang menjalankan `can()` atau query permission di dalam loop row atau setiap component.
5. Layout, sidebar, topbar, section, modal tidak boleh masing-masing melakukan lookup role/permission yang sama.
6. Cross-request permission cache harus memiliki versioning/invalidation saat role, permission, membership, atau account status berubah.
7. Mutasi sensitif (refund, payout, role change, publish, asset access, download) wajib melakukan authorization authoritative sebelum action/commit; UI capability flag bukan bukti otorisasi.
8. Lakukan object-level authorization untuk mencegah IDOR.
9. Permission denied menghasilkan response konsisten (403 atau 404 sesuai kebijakan privasi resource).
10. Audit privilege changes dan tindakan sensitif dengan actor, target, action, outcome, timestamp, correlation ID.

Request flow:
```text
HTTP Request -> Authentication Filter -> ActorContext (once)
 -> Permission snapshot (once/request) -> Controller
 -> Application Use Case -> Policy check + resource scope
 -> Query/Command -> ViewModel capability flags -> Render
```

## 27.6 View data contracts

- Controller meneruskan DTO/ViewModel eksplisit, bukan ORM model dengan lazy relations.
- Admin dan Storefront memakai ViewModel terpisah; data moderation, fraud, payout, cost, private asset metadata tidak dikirim ke Storefront.
- Setiap page query mendokumentasikan owner module, filters, sort allowlist, pagination, joins/batches, fields, authorization scope, cache/invalidation, dan query budget.
- Shared component hanya menerima props; tidak memiliki Repository, DB connection, Storage SDK, Auth/Permission service, atau HTTP client.

## 27.7 Acceptance criteria

| ID | Acceptance Criteria |
|---|---|
| PERF-DATA-01 | List menggunakan server-side pagination/filter/sort. |
| PERF-DATA-02 | Query count tidak bertambah linear terhadap jumlah row; N+1 regression test lulus. |
| PERF-DATA-03 | Query kritis memakai projection eksplisit dan EXPLAIN ditinjau. |
| PERF-DATA-04 | Dashboard memakai aggregate/batch/read projection. |
| PERF-DATA-05 | View/layout/component tidak melakukan query atau remote call tersembunyi. |
| STORAGE-RENDER-01 | Tidak ada Storage SDK/network call selama render list/detail/dashboard. |
| STORAGE-RENDER-02 | Asset processing berjalan asynchronous; render membaca DB metadata. |
| STORAGE-RENDER-03 | Presigned URL hanya dibuat setelah download authorization. |
| RBAC-REQ-01 | ActorContext dan permission snapshot di-resolve maksimal sekali per request secara normal. |
| RBAC-REQ-02 | Tidak ada permission lookup per row/component. |
| RBAC-REQ-03 | Mutasi sensitif melakukan authorization authoritative sebelum action/commit. |
| RBAC-REQ-04 | Object-level authorization dan IDOR tests lulus. |
| FRONTEND-DATA-01 | JavaScript tidak memiliki business logic, permission, pricing, atau filter dataset besar. |
| FRONTEND-DATA-02 | Browser hanya menerima field yang diperlukan. |

## 27.8 Engineering evidence wajib

Setiap PR/checkpoint yang menyentuh query, render, storage, atau RBAC menyertakan:
- Query count/log untuk skenario dan jumlah row yang diuji.
- Bukti N+1 regression test.
- EXPLAIN plan untuk query kritis.
- Bukti tidak ada Storage SDK/HTTP call di render path.
- Permission resolution count per request dan authorization test.
- Profil payload HTML/response.
- p50/p95 latency benchmark bila jalur kritis terpengaruh.

Tanpa evidence, checkpoint berstatus `NEEDS_REVIEW`, bukan `DONE`.

---

# 28. Changelog

| Version | Date | Changes |
|---|---|---|
| 2.1 | 18 Dec 2026 | Server-side data fetching, N+1 prevention, side-effect-free rendering, storage isolation, request-scoped RBAC, acceptance criteria, dan engineering evidence. |
| 2.2 | 18 Dec 2026 | Aturan filename migration CI4 (`HHMMSS`), module namespace discovery, migration inventory validation, clean-database test gate, schema/history assertions, dan safe repair policy. |

**Akhir dokumen — PRD v2.1**

---

# 29. CodeIgniter 4 Migration Naming, Discovery, dan Clean-Database Test Gate

Bagian ini menetapkan aturan wajib untuk seluruh migration aplikasi dan module namespace. Tujuannya memastikan migration benar-benar ditemukan oleh `MigrationRunner`, dijalankan pada urutan yang deterministik, dan tidak menghasilkan false-positive pada full-suite test.

## 29.1 Format nama migration yang kompatibel

**MUST**
1. Semua migration CI4 menggunakan format timestamp yang diterima `MigrationRunner`: `YYYY-MM-DD-HHMMSS_DescriptiveMigrationName.php`.
2. Contoh valid: `2026-12-18-091530_CreateFontsTable.php` dan `2026-12-18-091531_AddFontStatusToFonts.php`.
3. Bagian waktu harus memuat enam digit `HHMMSS` (jam, menit, detik). Format empat digit `HHMM` tidak valid untuk pola filename migration CI4 dan dilarang.
4. Nama class migration harus sesuai dengan konvensi class yang dihasilkan oleh versi CI4 yang dipakai. Jangan mengubah class name hanya berdasarkan rename file; verifikasi autoload, namespace, dan class declaration.
5. Gunakan `php spark make:migration` dengan namespace/module option yang sesuai bila tersedia pada versi CI4 proyek. Generator framework menjadi sumber format nama, bukan generator custom yang belum diuji.
6. Format timestamp harus konsisten dengan pola parser `MigrationRunner` pada versi CI4 yang terkunci di `composer.lock`. Konfigurasi `timestampFormat` untuk generator tidak boleh dianggap otomatis mengubah regex/discovery parser.
7. Timestamp harus unik untuk seluruh migration yang dapat dijalankan bersama (`migrate --all`), termasuk migration lintas namespace. Hindari dua migration dengan version prefix sama; gunakan detik berbeda dan verifikasi urutan.

**MUST NOT**
- Membuat migration baru dengan prefix `YYYY-MM-DD-HHMM_`.
- Menganggap file migration telah dijalankan hanya karena file berada di folder module.
- Menganggap konfigurasi timestamp generator dapat menerima format yang tidak didukung parser.
- Mengubah isi migration historis yang sudah pernah dijalankan pada environment bersama/production untuk memperbaiki discovery. Perbaikan filename historis harus mengikuti kebijakan migration proyek dan mempertimbangkan isi tabel `migrations`.

## 29.2 Module namespace dan discovery

1. Setiap module migration directory harus terdaftar pada namespace/path discovery yang digunakan CI4.
2. Tetapkan satu strategi eksplisit: migration berada pada namespace module yang didaftarkan dan ditemukan oleh `migrate --all`, atau migration dijalankan melalui konfigurasi/runner khusus yang terdokumentasi.
3. Jangan mengandalkan asumsi bahwa CI4 otomatis memindai semua folder module hanya karena folder tersebut ada di repository.
4. CI pipeline wajib menjalankan migration discovery/status untuk seluruh namespace yang menjadi bagian aplikasi.
5. `php spark migrate:status` dan `php spark migrate --all` harus dijalankan dengan environment, database group, dan konfigurasi yang sama dengan full-suite test.
6. CI harus gagal jika ada migration file yang tidak memenuhi filename pattern, tidak ditemukan, namespace tidak terdaftar, atau migration yang diharapkan belum tercatat setelah migrate.
7. Jangan gunakan silent migration mode pada CI test gate jika mode tersebut dapat menyembunyikan kegagalan migration.

## 29.3 Migration inventory dan validation

Buat automated migration inventory test/script yang:
- Memindai semua direktori migration aplikasi dan module yang didaftarkan.
- Memvalidasi prefix filename terhadap pola yang digunakan versi CI4 proyek.
- Memastikan bagian timestamp memiliki enam digit jam-menit-detik.
- Memastikan nama class, namespace, dan filename konsisten.
- Mendeteksi duplicate timestamp/version prefix dan duplicate class.
- Memastikan setiap module migration path terdaftar pada konfigurasi discovery.
- Melaporkan file invalid sebagai error yang membuat CI gagal; tidak boleh hanya warning.

Contoh pola filename untuk baseline CI4:
```regex
^\d{4}[-_]?\d{2}[-_]?\d{2}[-_]?\d{6}_[A-Za-z0-9_]+\.php$
```
Pola ini harus diverifikasi terhadap source `MigrationRunner` dari versi CI4 aktual yang terkunci di proyek; regex tersebut bukan pengganti pemeriksaan framework.

## 29.4 Clean database migration test gate

Setiap full-suite test wajib memiliki tahap migration pada database disposable/clean, bukan database developer yang berisi schema lama.

```text
Provision isolated test database
  -> Assert database/schema is clean
  -> Run migration discovery/status for all registered namespaces
  -> Validate migration inventory and filename patterns
  -> Run php spark migrate --all
  -> Assert expected tables/indexes/constraints exist
  -> Assert expected migration history rows exist
  -> Run migration status again; no pending migrations
  -> Run full test suite
  -> Capture migration + test logs
  -> Destroy isolated test database
```

**MUST**
1. CI menggunakan database test terisolasi dan disposable; jangan drop database bersama atau database production.
2. Clean-state assertion memeriksa tidak ada application tables/schema tersisa sebelum migrasi dimulai, selain system metadata yang memang diizinkan.
3. Setelah migrate, verifikasi tabel inti dari seluruh module, foreign keys, indexes, unique constraints, dan migration history.
4. Bandingkan migration inventory yang ditemukan dengan migration history yang tercatat; file yang diharapkan tidak boleh diam-diam hilang dari runner.
5. Jalankan `migrate:status` sebelum dan sesudah migrate; hasil akhir tidak boleh memiliki pending migration.
6. Jalankan full test suite hanya setelah seluruh migration gate lulus.
7. Simpan output `migrate:status`, daftar migration yang ditemukan, migration history, database schema assertion, dan full-suite report sebagai CI artifacts.
8. Test harus membuktikan database benar-benar dibangun dari nol; test yang hanya lulus pada database yang sudah pernah dimigrasikan tidak memenuhi acceptance criteria.

## 29.5 Migration repair dan data safety

1. Sebelum rename migration, periksa apakah migration pernah dijalankan pada environment mana pun dan apakah version prefix tercatat pada tabel `migrations`.
2. Pada database disposable/local yang belum memiliki history, rename file ke format valid dapat dilakukan lalu jalankan ulang dari clean state.
3. Pada shared/staging/production, jangan rename prefix secara langsung jika akan mengubah migration version identity yang telah tersimpan. Buat keputusan repair yang kompatibel dengan migration history dan dokumentasikan melalui ADR/repair plan.
4. Jangan truncate tabel `migrations`, menghapus history, atau menjalankan ulang destructive migration pada environment berisi data hanya untuk membuat test lulus.
5. Perbaikan migration harus backward-safe, direview, dan memiliki backup/rollback/recovery plan sesuai dampak schema/data.

## 29.6 Acceptance criteria

| ID | Acceptance Criteria |
|---|---|
| MIG-NAME-01 | Semua migration file memakai filename pattern yang diterima versi CI4 proyek, dengan komponen `HHMMSS` enam digit. |
| MIG-NAME-02 | Tidak ada filename migration dengan format empat digit `HHMM`. |
| MIG-DISC-01 | Seluruh module migration namespace/path terdaftar dan ditemukan oleh migration runner. |
| MIG-DISC-02 | Duplicate timestamp/version prefix, duplicate class, dan invalid filename menyebabkan CI gagal. |
| MIG-CLEAN-01 | Migration dijalankan pada database test disposable yang dibuktikan clean sebelum migrate. |
| MIG-CLEAN-02 | Setelah `migrate --all`, semua tabel/index/constraint dan migration history yang diharapkan tersedia. |
| MIG-CLEAN-03 | `migrate:status` setelah migrate menunjukkan tidak ada pending migration. |
| MIG-CLEAN-04 | Full-suite hanya dijalankan setelah migration gate lulus. |
| MIG-SAFE-01 | Rename migration historis tidak mengubah identity yang telah tercatat tanpa repair plan dan reconciliation. |
| MIG-EVIDENCE-01 | CI menyimpan migration inventory, status sebelum/sesudah, schema assertions, dan full-suite report. |

## 29.7 Engineering evidence wajib

Setiap PR/checkpoint yang menambah atau mengubah migration harus menyertakan daftar file dan namespace yang ditemukan, bukti filename validation enam digit `HHMMSS`, output `migrate:status` sebelum/sesudah, bukti `migrate --all` pada clean disposable database, schema assertions, migration history, dan full-suite report setelah migration gate lulus.

Tanpa bukti tersebut, checkpoint berstatus `NEEDS_REVIEW`, bukan `DONE`.

---

**Akhir dokumen — PRD v2.2**
