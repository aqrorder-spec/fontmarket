<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Notification;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Notification\Database\Migrations\CreateNotificationTables;
use Tests\Support\TestCase;

/**
 * NOT-002 residual (wave 4): the admin template preview renders the
 * persisted body_html — a raw HTML injection point (stored-XSS vector
 * through admin-authored template bodies: a template body carrying
 * <script> executed in EVERY admin's session on the preview screen).
 *
 * The remediation renders the preview inside a SANDBOXED iframe
 * (sandbox attr with NO allow-scripts / no allow-same-origin — the
 * visual preview is preserved, script execution is impossible) and an
 * ESCAPED source block beside it; no raw HTML may reach the admin
 * document DOM.
 *
 * @covers \Modules\Notification\Presentation\Admin\TemplatesController
 * @covers NOT-002
 */
final class TemplatePreviewSandboxTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private ?CreateNotificationTables $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = new CreateNotificationTables();

        if (! \Tests\Support\Table::exists('notification_attempts')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testThePreviewRendersTemplateBodiesInsideASandboxedFrameAndNeverRaw(): void
    {
        $this->loginAs('admin');

        // The hostile body: a script tag (stored-XSS payload) plus a
        // legitimate HTML fragment the preview should still show.
        $body = '<script>alert("xss")</script><p>Order {order_id} confirmed</p>';

        $this->post('admin/notifications/templates', $this->withCsrf([
            'template_key' => 'email.preview_sandbox',
            'name'        => 'Preview sandbox probe',
            'subject'     => 'Subject {order_id}',
            'body_html'   => $body,
            'is_active'   => '1',
        ]))->assertRedirect();

        $page = $this->get('admin/notifications/templates?preview=email.preview_sandbox');

        $page->assertOK();
        $page->assertSee('Sample preview — email.preview_sandbox');

        $html = (string) $page->response()->getBody();

        // (1) The preview body rides a SANDBOXED iframe (sandbox with
        // NO allow-scripts / no allow-same-origin): the attribute must
        // be present and carry no relaxation tokens.
        self::assertStringContainsString('<iframe', $html, 'the preview must render in an iframe (NOT-002)');
        self::assertStringContainsString('sandbox', $html, 'the preview iframe must be sandboxed (NOT-002)');
        self::assertStringContainsString('srcdoc=', $html, 'the preview body rides the srcdoc attribute (NOT-002)');

        $sandboxAttributes = [];
        preg_match_all('/<iframe[^>]*\ssandbox([^>]*)>/', $html, $sandboxAttributes);

        self::assertNotEmpty($sandboxAttributes[0], 'the sandboxed preview iframe must exist');

        foreach ($sandboxAttributes[1] as $attributeTail) {
            self::assertStringNotContainsStringIgnoringCase('allow-scripts', $attributeTail);
            self::assertStringNotContainsStringIgnoringCase('allow-same-origin', $attributeTail);
        }


        // (2) The body NEVER reaches the admin document as raw HTML:
        // every <script> occurrence in the document is an ESCAPED
        // entity (&lt;script&gt;) — inside the srcdoc attribute or the
        // source block — never a live element.
        self::assertStringNotContainsString('<script>alert', $html, 'raw script HTML must never reach the document (NOT-002)');
        self::assertStringContainsString('&lt;script&gt;', $html, 'the escaped source view keeps the body visible as text');

        // (3) The visual preview itself is preserved: the body content
        // (escaped into the srcdoc attribute) is present.
        self::assertStringContainsString('Order {order_id} confirmed', $html);
    }

    // --------------------------------------------------------------------
    // Helpers (TemplateAdminAccessTest pattern)
    // --------------------------------------------------------------------

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }

    private function loginAs(string $group): void
    {
        $suffix = bin2hex(random_bytes(4));

        helper('auth');

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => $group . '_' . $suffix,
            'email'    => $group . '_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup($group);

        $this->loginShieldUser($user);
    }
}
