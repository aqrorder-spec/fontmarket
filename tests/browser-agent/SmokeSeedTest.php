<?php

declare(strict_types=1);

namespace Tests\BrowserAgent;

use CodeIgniter\Cache\Handlers\FileHandler;
use Tests\Support\CommerceE2E\CommerceTestEnvironment;

/**
 * WO Phase 5 (§8.2/§8.3): the seed of the Agent Browser smoke — the isolated
 * local application's fictional data, produced through the SAME production
 * paths the CommerceE2E suite drives (the CommerceTestEnvironment journey
 * actions): a published, priced product with a ready master; a buyer whose
 * paid order is settled, issued and downloadable; a second buyer with an
 * order of their own; a creator with a draft; the moderator and admin.
 *
 * It runs only on request (FONTMARKET_BROWSER_SEED=1) and, unlike every
 * other lane on this environment, LEAVES its rows and bytes behind — the
 * served application reads them. The master bytes land in the directory
 * the served application's own local adapter uses. The identities and ids
 * are written to a JSON file for the smoke script; that file carries the
 * seeded test password and is never published. The application's
 * cache-aside entries (writable/cache, derived data) are flushed too.
 *
 * @covers CHK-003 DLV-001
 */
final class SmokeSeedTest extends CommerceTestEnvironment
{
    protected function assetStorageDirectory(): string
    {
        return WRITEPATH . 'uploads/assets';
    }

    protected function cleansUpAfterTest(): bool
    {
        return false;
    }

    protected function setUp(): void
    {
        if (getenv('FONTMARKET_BROWSER_SEED') !== '1') {
            $this->markTestSkipped(
                'Browser-smoke seed — runs only on request (FONTMARKET_BROWSER_SEED=1) before an Agent Browser smoke; it leaves seeded rows behind.',
            );
        }

        parent::setUp();

        // The served application caches (cache-aside over writable/cache);
        // the test process itself runs over the framework MockCache, so the
        // real store is flushed through a handler pointed at it: a smoke run
        // must read THIS seed, never an entry of an earlier one.
        $config               = clone config('Cache');
        $config->file         = ['storePath' => WRITEPATH . 'cache'];

        // The file handler matches the pattern against names that carry the
        // configured key prefix (CacheAside::flush() explains the pair).
        $store = new FileHandler($config);
        $store->deleteMatching('fm.*');
        $store->deleteMatching($config->prefix . 'fm.*');
    }

    public function testSeedsTheBrowserSmokeData(): void
    {
        $file    = (string) (getenv('FONTMARKET_BROWSER_SEED_FILE') ?: 'artifacts/browser-agent/seed.json');
        $suffix  = bin2hex(random_bytes(3));
        $admin   = $this->actor('admin', 'smoke-admin');
        $creator = $this->actor('creator', 'smoke-creator');
        $moderator = $this->actor('moderator', 'smoke-moderator');
        $buyer   = $this->actor('buyer', 'smoke-buyer');
        $other   = $this->actor('buyer', 'smoke-other');

        $product = $this->publishedProduct($admin, $creator, $moderator, '25.00', 'USD');

        // Buyer: paid → settled → issued → downloadable.
        $order = $this->placedOrder($buyer, $product);
        $this->postPaymentWebhook($order['order'], 'payment_succeeded', 'evt-smoke-' . $suffix)->assertStatus(200);
        $this->drainOutbox();

        $entitlement = $this->row('entitlements', ['buyer_id' => $buyer->id]);
        $this->assertNotNull($entitlement, 'The buyer owns a downloadable entitlement.');

        // The other buyer: an order of their own, unpaid.
        $otherOrder = $this->placedOrder($other, $product);

        // The orders above were placed through carts; left behind, the
        // smoke's own add-to-cart would merge into them (quantity 2).
        db()->query('DELETE FROM cart_items');
        db()->query('DELETE FROM carts');
        $this->assertSame(0, $this->countRows('cart_items'), 'The smoke starts from an empty cart.');

        // Creator: a draft to open in the editor.
        $draft = $this->createProductDraft($creator, 'smoke-draft-' . $suffix, 'Smoke Draft Serif ' . $suffix);
        $this->actAsGuest();

        $seed = [
            'seeded_at'      => date('c'),
            'password'       => self::ACTOR_PASSWORD,
            'users'          => [
                'admin' => $admin->email, 'creator' => $creator->email, 'moderator' => $moderator->email,
                'buyer' => $buyer->email, 'other' => $other->email,
            ],
            'product'        => [
                'id' => $product['id'], 'slug' => $product['slug'], 'title' => $product['title'],
                'option_id' => $product['optionId'], 'price_major' => '25.00', 'currency' => 'USD',
            ],
            'buyer_order'    => ['id' => (int) $order['order']['id'], 'number' => $order['order']['order_number']],
            'other_order'    => ['id' => (int) $otherOrder['order']['id'], 'number' => $otherOrder['order']['order_number']],
            'entitlement_id' => (int) $entitlement['id'],
            'draft_id'       => $draft['id'],
            'draft_title'    => 'Smoke Draft Serif ' . $suffix,
            'master'         => [
                'version_id' => $product['versionId'], 'object_key' => $product['objectKey'],
                'sha256' => hash('sha256', self::FONT_BYTES), 'size' => strlen(self::FONT_BYTES),
            ],
        ];

        if (! is_dir(dirname($file)) && ! mkdir(dirname($file), 0775, true)) {
            $this->fail('Could not create the seed directory: ' . dirname($file));
        }

        file_put_contents($file, json_encode($seed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $this->assertFileExists($file);
        $this->assertFileExists(WRITEPATH . 'uploads/assets/' . $product['objectKey'], 'The master bytes are where the served application streams them from.');
        $this->assertSame('fulfilled', $this->row('orders', ['id' => $order['order']['id']])['status']);
        $this->assertSame('pending_payment', $this->row('orders', ['id' => $otherOrder['order']['id']])['status']);
    }
}
