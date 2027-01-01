<?php

declare(strict_types=1);

namespace Tests\Support\CommerceE2E;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Modules\Asset\Config\Services as AssetServices;
use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Notification\Config\Services as NotificationServices;
use Modules\Payment\Config\Services as PaymentServices;
use ReflectionProperty;
use Tests\Support\Mysql\MysqlLane;

/**
 * WO Phase 4 (§7.1) — the CommerceE2E lane's environment: REAL application
 * composition on the REAL engine.
 *
 * It runs on the MySQL 8.4 schema `spark migrate --all` produced (CI's
 * service container, a dedicated local database) — never on SQLite: the
 * journey's FULLTEXT search, InnoDB transactions and ledger invariants ARE
 * the evidence. Without FONTMARKET_MYSQL_* the lane SKIPS visibly (the
 * MysqlConcurrency rule): a green SQLite run is not commerce evidence.
 *
 * Everything inside the boundary is production: the module registries
 * (`registerModules()`, the registrar pre_system fires), the Database*
 * repositories, the event wiring, the OutboxProcessor, the local filesystem
 * adapter (pointed at a per-test directory), the payment gateway selected by
 * `payment.provider` (the `fake` adapter that lives in production code and
 * signs real webhooks). Fakes exist at TWO external boundaries only: the mail
 * transport (`RecordingEmail` at service('email')) and, where a lane asks
 * for it, the virus scanner binding.
 *
 * Data safety: rows are wiped from every table except the migration history
 * and `settings`, before AND after each test — so the lane refuses any
 * database whose name does not say it is a test database.
 */
abstract class CommerceTestEnvironment extends CIUnitTestCase
{
    use FeatureTestTrait;

    /** Tables whose rows are never wiped: migration history + app settings. */
    // Configuration survives the per-run wipe: the migration bookkeeping,
    // the vendor settings, and the MOM-02 marketplace operating-mode tables
    // (the v1 seed the migrations plant is CONFIGURATION — wiping it would
    // fail-close the whole capability plane mid-run; found as the browser-
    // smoke account-page 500 class, run 53061656722).
    private const KEEP_TABLES = [
        'migrations', 'settings',
        'marketplace_settings', 'marketplace_setting_versions',
        'marketplace_capability_overrides', 'marketplace_mode_transitions',
    ];

    /**
     * A minimal structurally valid SFNT font (header + directory + one
     * table) — the same fixture the Asset upload lanes use; the deep content
     * gate parses it (S3-M05).
     */
    public const FONT_BYTES = "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x004HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX";

    private static ?RecordingEmail $mail = null;

    private static bool $repointed = false;

    /** The password of every user {@see actor()} creates (a seeded test identity). */
    public const ACTOR_PASSWORD = 'CommerceE2e!2345';

    private string $assetBaseDir = '';

    protected function setUp(): void
    {
        if (! MysqlLane::envPresent()) {
            $this->markTestSkipped(
                'CommerceE2E lane unavailable (FONTMARKET_MYSQL_* not set) — it runs against a migrated MySQL 8.4 '
                . 'database only (CI service / dedicated local db); a SQLite run is not commerce-E2E evidence (WO §7.1).',
            );
        }

        parent::setUp();

        // ONCE per process, like production's one connection per process: a
        // second repoint would mint a NEW shared connection while shared
        // module instances (models, repositories) keep the first — and
        // ProductRepository::update() reads its verdict off db(). The split
        // connection answers every later optimistic lock "raced".
        if (! self::$repointed) {
            MysqlLane::repoint();
            self::$repointed = true;
        }

        $db = db_connect();

        $this->assertSame('MySQLi', $db->DBDriver, 'CommerceE2E runs on the MySQLi driver — the production engine.');
        $this->assertMatchesRegularExpression(
            '/\A(?:fontmarket_)?(?:ci|e2e|test|browser)\z/',
            (string) $db->query('SELECT DATABASE() AS db')->getRowArray()['db'],
            'The lane wipes rows: it refuses any database whose name does not declare itself a test database.',
        );

        // CI4 strict-mode transaction poison + silent-swallow trap: the
        // repositories were authored against exception semantics on the
        // shared connection (Tests\Support\TestCase does the same).
        $db->resetTransStatus()->transException(true);

        $this->wipeRows();

        \Config\Services::registerModules();

        // Boundary: the REAL local filesystem adapter, at a per-test directory.
        // The asset bindings are re-asserted from the environment first (the
        // registrar's own per-request gesture), so a scanner a previous lane
        // swapped in never leaks.
        $this->assetBaseDir = $this->assetStorageDirectory();
        AssetServices::register();
        AssetServices::reset();
        $this->pointStorageAt($this->assetBaseDir);

        // Boundary: the mail transport. Injected before the Notification
        // handler is first resolved (a lazy shared instance) and kept for the
        // process; the capture is reset per test.
        self::$mail ??= new RecordingEmail();
        self::$mail->captured = [];
        self::$mail->accepts  = true;
        self::$mail->rejects  = false;
        \Config\Services::injectMock('email', self::$mail);

        // Request-scoped shared instances survive between simulated requests
        // (Tests\Support\TestCase's isolation notes): every test starts as a
        // guest with clean renderer/response/throttle state.
        $this->actAsGuest();
    }

    protected function tearDown(): void
    {
        $this->restoreProvider();

        if ($this->cleansUpAfterTest()) {
            if (MysqlLane::envPresent()) {
                $this->wipeRows();
            }

            $this->removeStorageDirectory();
        }

        parent::tearDown();
    }

    private function removeStorageDirectory(): void
    {
        if ($this->assetBaseDir !== '' && is_dir($this->assetBaseDir)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->assetBaseDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $path) {
                $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
            }

            rmdir($this->assetBaseDir);
        }
    }

    /** Messages the application handed the mail transport during this test. */
    protected function mailed(): array
    {
        return self::$mail->captured;
    }

    /** The mail transport double (an outage is `->accepts = false`). */
    protected function mailTransport(): RecordingEmail
    {
        return self::$mail;
    }

    /** Where the real local adapter put an object during this test. */
    protected function storedPath(string $objectKey): string
    {
        return rtrim($this->assetBaseDir, '/') . '/' . $objectKey;
    }

    /**
     * A user created through the real auth/role persistence path (Shield
     * user + group row). Permissions come from the group matrix — only the
     * group the scenario needs is granted.
     */
    protected function actor(string $group, string $prefix): User
    {
        $suffix = bin2hex(random_bytes(4));
        $users  = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new User();
        $user->fill([
            'username' => $prefix . '-' . $suffix,
            'email'    => $prefix . '-' . $suffix . '@example.test',
            'password' => self::ACTOR_PASSWORD,
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup($group);

        return $user;
    }

    /** A real Shield session login — the next simulated request is this user's. */
    protected function loginAs(User $user): void
    {
        $this->actAsGuest();

        auth()->login($user);
    }

    /** The next simulated request carries no session — a guest. */
    protected function actAsGuest(): void
    {
        foreach (['authorizer', 'actorContext', 'renderer', 'response', 'throttler'] as $name) {
            \Config\Services::resetSingle($name);
        }

        $this->resetShieldSession();
    }

    protected function postCsrf(string $uri, array $data = []): TestResponse
    {
        return $this->post($uri, $data + [csrf_token() => csrf_hash()]);
    }

    /**
     * Run the ACTUAL OutboxProcessor on the production module registry until
     * it finds nothing due — a bounded barrier, never a sleep: handlers may
     * append follow-up events (license.entitlement_granted, order.fulfilled)
     * that only the next pass publishes.
     */
    protected function drainOutbox(int $maxPasses = 5): int
    {
        $processor = NotificationServices::outboxProcessor();
        $published = 0;

        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $count = $processor->process(100);
            $published += $count;

            if ($count === 0) {
                return $published;
            }
        }

        $this->fail('The outbox did not drain within ' . $maxPasses . ' passes — events keep being appended.');

        return $published;
    }

    protected function countRows(string $table, array $where = []): int
    {
        return (int) db()->table($table)->where($where)->countAllResults();
    }

    /** @return array<string, mixed>|null */
    protected function row(string $table, array $where, ?string $order = null)
    {
        $query = db()->table($table)->where($where);

        if ($order !== null) {
            $query->orderBy($order, 'desc');
        }

        $row = $query->get(1)->getRowArray();

        return $row === false ? null : $row;
    }

    // ------------------------------------------------------------------
    // Journey actions (WO §7.2, in order). Each is ONE production step —
    // HTTP route, or the very application service the controller invokes —
    // and returns what the next step needs. Assertions live in the tests.
    // ------------------------------------------------------------------

    /** A license template through its admin route. Requires nothing of the caller — logs in as the admin. @return int the template id */
    protected function createLicenseTemplate(User $admin, string $slug): int
    {
        $this->loginAs($admin);
        $this->postCsrf('admin/licenses/store', [
            'name' => 'E2E License ' . $slug, 'slug' => $slug, 'desktop_limit' => '5', 'is_active' => '1',
        ])->assertRedirect();

        return (int) $this->row('license_templates', ['slug' => $slug])['id'];
    }

    /** @return array{id: int, slug: string} */
    protected function createProductDraft(User $creator, string $slug, string $title): array
    {
        $this->loginAs($creator);
        $this->postCsrf('creator/products', [
            'slug' => $slug, 'display_name' => $title, 'family_name' => 'E2E ' . $title, 'foundry' => 'E2E Foundry',
            'short_description' => 'A golden-path fixture typeface.',
        ])->assertRedirect();

        $product = $this->row('products', ['slug' => $slug]);

        $this->assertNotNull($product, 'The product draft exists.');

        return ['id' => (int) $product['id'], 'slug' => $slug];
    }

    /**
     * Step 2–3: the upload intent over HTTP, the bytes through the two
     * services the controller invokes (CI4's test client cannot multipart —
     * the Asset lanes' documented seam). Throws whatever the scan boundary
     * throws; the caller asserts the persisted state.
     *
     * @return array{sessionId: int, assetId: int, versionId: int}
     */
    protected function uploadMaster(User $creator, int $productId, string $bytes, string $extension = 'otf'): array
    {
        $this->loginAs($creator);
        $this->postCsrf('creator/assets/upload-intents', [
            'asset_class' => 'private-master', 'kind' => 'font-file', 'extension' => $extension,
            'declared_size' => (string) strlen($bytes), 'declared_checksum' => hash('sha256', $bytes),
            'original_filename' => 'golden.' . $extension, 'product_id' => (string) $productId,
        ])->assertRedirect();

        $session = $this->row('asset_upload_sessions', ['user_id' => $creator->id], 'id');

        $this->assertNotNull($session, 'The upload intent is persisted.');

        $tempPath = tempnam(sys_get_temp_dir(), 'fm-e2e-');
        file_put_contents($tempPath, $bytes);

        $actorContext = service('actorContext');

        service('completeUploadSession')->handle($actorContext, (int) $session['id'], $tempPath);
        unlink($tempPath);
        service('processUploadSession')->handle($actorContext, (int) $session['id']);

        $session = $this->row('asset_upload_sessions', ['id' => $session['id']]);

        return ['sessionId' => (int) $session['id'], 'assetId' => (int) $session['asset_id'], 'versionId' => (int) $session['asset_version_id']];
    }

    /** Link the ready master to the product — the use case has NO HTTP surface (inventory §14). */
    protected function attachMaster(User $creator, int $assetId, int $versionId, int $productId): void
    {
        $this->loginAs($creator);
        service('attachProductAsset')->handle(service('actorContext'), $assetId, $versionId, $productId, 'master');
    }

    /** Price + license option through the creator route. @return int the option id */
    protected function setPricing(User $creator, int $productId, int $templateId, string $priceMajor, string $currency = 'USD'): int
    {
        $this->loginAs($creator);
        $this->postCsrf("creator/products/{$productId}/pricing", [
            'price' => $priceMajor, 'currency' => $currency,
            'options' => [$templateId => ['price' => $priceMajor, 'is_default' => '1']],
        ])->assertRedirect();

        $optionId = (int) $this->row('product_license_options', ['product_id' => $productId])['id'];

        $this->assertGreaterThan(0, $optionId, 'The product has a license option.');

        return $optionId;
    }

    protected function submitForReview(User $creator, int $productId): void
    {
        $this->loginAs($creator);
        $this->postCsrf("creator/products/{$productId}/submit", ['note' => 'Golden path submission.'])->assertRedirect();
    }

    /** Moderator pickup + approve, creator publish — the moderation routes. */
    protected function approveAndPublish(User $moderator, User $creator, int $productId): void
    {
        $this->loginAs($moderator);
        $this->postCsrf("admin/moderation/products/{$productId}/pickup")->assertRedirect();
        $this->postCsrf("admin/moderation/products/{$productId}/approve", ['note' => 'Golden path approval.'])->assertRedirect();

        $this->loginAs($creator);
        $this->postCsrf("creator/products/{$productId}/publish")->assertRedirect();
    }

    protected function addToCart(User $buyer, string $slug, int $optionId, int $quantity = 1): void
    {
        $this->loginAs($buyer);
        $this->postCsrf('cart/items', [
            'product_slug' => $slug, 'license_option_id' => (string) $optionId, 'quantity' => (string) $quantity,
        ])->assertRedirect();
    }

    /** @return string the checkout session reference */
    protected function startCheckout(User $buyer): string
    {
        $this->loginAs($buyer);

        $start = $this->postCsrf('checkout/sessions');
        $start->assertRedirect();

        return basename((string) parse_url((string) $start->getRedirectUrl(), PHP_URL_PATH));
    }

    protected function confirmCheckout(User $buyer, string $ref): TestResponse
    {
        $this->loginAs($buyer);

        $confirm = $this->postCsrf("checkout/sessions/{$ref}/confirm");
        $confirm->assertRedirect();

        return $confirm;
    }

    /**
     * A signed fake-provider webhook over the REAL webhook route, signed by
     * the gateway the registry selected. Never the payment command directly.
     *
     * @param array<string, mixed> $order the orders row
     */
    protected function postPaymentWebhook(array $order, string $eventKind, string $eventId, ?int $amountMinor = null): TestResponse
    {
        $rawBody = (string) json_encode([
            'event_id' => $eventId, 'transaction_id' => 'ftxn-' . $eventId, 'event_kind' => $eventKind,
            'order_reference' => $order['order_number'], 'amount_minor' => $amountMinor ?? (int) $order['total_minor'],
            'currency' => $order['currency'],
        ], JSON_THROW_ON_ERROR);

        $this->actAsGuest();

        return $this
            ->withHeaders(['X-Fake-Signature' => PaymentServices::paymentGateway()->sign($rawBody)])
            ->withBody($rawBody)
            ->post('webhooks/payments/fake');
    }

    /**
     * A published, priced product with a ready master — §7.2 steps 1–5 in
     * one call, for the lanes whose subject is a later step.
     *
     * @return array{id: int, slug: string, optionId: int, versionId: int, objectKey: string, title: string, templateId: int}
     */
    protected function publishedProduct(User $admin, User $creator, User $moderator, string $priceMajor = '25.00', string $currency = 'USD'): array
    {
        $suffix    = bin2hex(random_bytes(3));
        $title     = 'E2E Golden Serif ' . $suffix;
        $slug      = 'e2e-' . $suffix;
        $template  = $this->createLicenseTemplate($admin, 'e2e-license-' . $suffix);
        $product   = $this->createProductDraft($creator, $slug, $title);
        $master    = $this->uploadMaster($creator, $product['id'], self::FONT_BYTES);
        $optionId  = $this->setPricing($creator, $product['id'], $template, $priceMajor, $currency);

        $this->attachMaster($creator, $master['assetId'], $master['versionId'], $product['id']);
        $this->submitForReview($creator, $product['id']);
        $this->approveAndPublish($moderator, $creator, $product['id']);
        $this->drainOutbox();

        return $product + [
            'optionId' => $optionId, 'versionId' => $master['versionId'], 'title' => $title, 'templateId' => $template,
            'objectKey' => (string) $this->row('asset_versions', ['id' => $master['versionId']])['object_key'],
        ];
    }

    /**
     * §7.2 steps 7–12: cart → checkout → confirm, stopping BEFORE payment.
     *
     * @return array{order: array<string, mixed>, ref: string}
     */
    protected function placedOrder(User $buyer, array $product): array
    {
        $this->addToCart($buyer, $product['slug'], $product['optionId']);
        $ref = $this->startCheckout($buyer);
        $this->confirmCheckout($buyer, $ref);

        $order = $this->row('orders', ['buyer_id' => $buyer->id], 'id');

        $this->assertNotNull($order, 'The order exists.');

        return ['order' => $order, 'ref' => $ref];
    }

    /** Swap the virus-scanner binding (an external provider boundary) for the rest of this test. */
    protected function useScanner(string $concrete): void
    {
        AssetServices::bind(AssetScannerInterface::class, $concrete);
        AssetServices::reset();
        $this->pointStorageAt($this->assetBaseDir);
    }

    private function pointStorageAt(string|StorageAdapterInterface $adapter): void
    {
        $instances = new ReflectionProperty(AssetServices::class, 'instances');
        $instances->setAccessible(true);
        $instances->setValue(null, array_merge(
            (array) $instances->getValue(),
            ['storageAdapter' => is_string($adapter) ? new LocalFilesystemAdapter($adapter) : $adapter],
        ));
    }

    // ------------------------------------------------------------------
    // Failure-lane levers (each a boundary, never an internal seam)
    // ------------------------------------------------------------------

    /** @var array{env: ?string, server: ?string}|null */
    private ?array $providerBefore = null;

    /**
     * Select the payment provider the way the environment does (the
     * CheckoutConfirmPaymentRouteTest recipe): the gateway adapter is chosen
     * at seam-build time, an unregistered id refuses at resolution.
     */
    protected function useProvider(string $provider): void
    {
        $this->providerBefore = ['env' => $_ENV['payment.provider'] ?? null, 'server' => $_SERVER['payment.provider'] ?? null];

        $_ENV['payment.provider'] = $provider;
        unset($_SERVER['payment.provider']);

        try {
            PaymentServices::initiatePayment(true);
        } catch (\Modules\Payment\Domain\Exceptions\GatewayUnavailable) {
            // Deliberate: an unknown provider refuses at resolution; the
            // pre-order preflight reads the env at call time and refuses
            // the route BEFORE any order exists.
        }
    }

    protected function restoreProvider(): void
    {
        if ($this->providerBefore === null) {
            return;
        }

        if ($this->providerBefore['env'] !== null) {
            $_ENV['payment.provider'] = $this->providerBefore['env'];
        } else {
            unset($_ENV['payment.provider']);
        }

        if ($this->providerBefore['server'] !== null) {
            $_SERVER['payment.provider'] = $this->providerBefore['server'];
        } else {
            unset($_SERVER['payment.provider']);
        }

        PaymentServices::initiatePayment(true);

        $this->providerBefore = null;
    }

    /**
     * Swap the storage boundary (the transport an external provider would
     * be). The module's shared command instances capture the adapter when
     * they are built, so every cached instance is dropped with it — the
     * next resolution builds on the new transport.
     */
    protected function useStorage(StorageAdapterInterface $adapter): void
    {
        AssetServices::reset();
        $this->pointStorageAt($adapter);
    }

    /** The storage transport refuses every write for the rest of this test. */
    protected function failStorageWrites(): void
    {
        $this->useStorage(new FailingPutStorage($this->assetBaseDir));
    }

    /**
     * Time-travel barrier for the outbox's exponential backoff: make every
     * rescheduled row due again NOW, so the retry ladder can be walked
     * without a single sleep.
     */
    protected function makeRescheduledOutboxDue(): void
    {
        db()->table('outbox_events')
            ->where('status', 'pending')
            ->where('next_attempt_at IS NOT NULL', null, false)
            ->update(['next_attempt_at' => date('Y-m-d H:i:s')]);
    }

    /** The directory the REAL local adapter stores this test's objects in. */
    protected function assetStorageDirectory(): string
    {
        return sys_get_temp_dir() . '/fontmarket-e2e-' . bin2hex(random_bytes(4));
    }

    /**
     * Whether tearDown wipes the rows and removes the storage directory. A
     * seed lane turns this off: its rows and bytes are the point.
     */
    protected function cleansUpAfterTest(): bool
    {
        return true;
    }

    private function wipeRows(): void
    {
        $db     = db_connect();
        $keep   = implode(', ', array_fill(0, count(self::KEEP_TABLES), '?'));
        $tables = $db->query(
            'SELECT TABLE_NAME AS name FROM information_schema.TABLES '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\' AND TABLE_NAME NOT IN (' . $keep . ')',
            self::KEEP_TABLES,
        )->getResultArray();

        $db->query('SET FOREIGN_KEY_CHECKS = 0');

        foreach ($tables as $table) {
            $db->table($table['name'])->emptyTable();
        }

        $db->query('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * Blank the session payload and drop Shield's cached authenticators: the
     * session service and the Authentication instance cache both survive
     * between simulated requests, and a stale login would short-circuit the
     * next guest request (Tests\Support\TestCase::loginShieldUser's notes).
     */
    private function resetShieldSession(): void
    {
        helper('auth');

        session()->remove(setting('Auth.sessionConfig')['field'] ?? 'user');
        session()->destroy();

        $auth = service('auth');

        if ($auth instanceof \CodeIgniter\Shield\Auth) {
            $prop           = new ReflectionProperty($auth, 'authenticate');
            $authentication = $prop->getValue($auth);

            if ($authentication !== null) {
                (new ReflectionProperty($authentication, 'instances'))->setValue($authentication, []);
            }
        }
    }
}
