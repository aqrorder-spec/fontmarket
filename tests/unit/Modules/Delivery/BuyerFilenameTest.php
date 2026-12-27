<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Delivery;

use Common\Authorization\Permissions;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Modules\Delivery\Application\Commands\RedeemGrant;
use Modules\Delivery\Application\Contracts\ProductTitleQueryInterface;
use Modules\Delivery\Domain\Entities\DownloadGrant;
use Tests\Support\Delivery\FakeAssetVersionRepository;
use Tests\Support\Delivery\FixedClock;
use Tests\Support\Delivery\InMemoryDownloadEventRepository;
use Tests\Support\Delivery\InMemoryDownloadGrantRepository;
use Tests\Support\Delivery\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * S3-M08 (work order §5; AST-S3-08): the buyer's redeemed filename
 * derives from TRUSTED metadata (the product display name + the
 * version's own extension) through the normalization policy — the
 * generic `fontmarket-<grantref>.bin` is gone.
 *
 * @covers S3-M08
 */
final class BuyerFilenameTest extends TestCase
{
    private const BUYER = 7;
    private const ENTITLEMENT = 5;
    private const ASSET_VERSION = 55;
    private const OBJECT_KEY = 'private/mBuyerNameUnit00000000.zip';

    private InMemoryDownloadGrantRepository $grants;

    private FakeAssetVersionRepository $versions;

    private SpyAuditWriter $audit;

    /** @var array{title: ?string} */
    private array $titleState = ['title' => null];

    protected function setUp(): void
    {
        parent::setUp();

        $this->grants = new InMemoryDownloadGrantRepository();
        $this->audit = new SpyAuditWriter();

        $this->versions = new FakeAssetVersionRepository([
            new AssetVersion(
                id: self::ASSET_VERSION,
                assetId: 1,
                versionNo: 1,
                objectKey: ObjectKey::fromString(self::OBJECT_KEY),
                status: UploadStatus::READY,
                checksumSha256: null,
                sizeBytes: null,
                contentType: 'application/zip',
                storageBucket: 'local',
                encryption: null,
                uploadedBy: 2,
                createdAt: '2026-12-18 09:00:00',
                updatedAt: '2026-12-18 09:00:00',
            ),
        ]);
    }

    public function testTheRedeemedFilenameCarriesTheProductTitleAndTheVersionExtension(): void
    {
        $this->titleState['title'] = 'Beautiful Serif Pro';
        $this->seedGrant('DG-1');

        $redeemed = $this->command()->handle($this->actor(), 'DG-1');

        self::assertSame('Beautiful-Serif-Pro.zip', $redeemed->fileName, 'The trusted display name + the version extension replace the generic fontmarket-<ref>.bin.');
        self::assertSame('application/zip', $redeemed->contentType, 'The content type still comes from the version.');
    }

    public function testAMaliciousProductTitleNormalizesOnTheRedeemedFilename(): void
    {
        $this->titleState['title'] = "../../etc/passwd\r\nX-Evil: 1";
        $this->seedGrant('DG-2');

        $redeemed = $this->command()->handle($this->actor(), 'DG-2');

        self::assertSame('etc-passwdX-Evil-1.zip', $redeemed->fileName);
        self::assertDoesNotMatchRegularExpression('/[\x00-\x1F\r\n"\\\\\/]/', $redeemed->fileName);
    }

    public function testTheNoTitleFallbackStaysMeaningful(): void
    {
        $this->titleState['title'] = null;
        $this->seedGrant('DG-3');

        $redeemed = $this->command()->handle($this->actor(), 'DG-3');

        self::assertSame('fontmarket-asset-55.zip', $redeemed->fileName);
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    private function command(): RedeemGrant
    {
        $titleQuery = new class ($this->titleState) implements ProductTitleQueryInterface {
            public function __construct(private readonly array $state)
            {
            }

            public function displayNameForVersion(int $assetVersionId): ?string
            {
                return $this->state['title'];
            }
        };

        return new RedeemGrant(
            $this->grants,
            new InMemoryDownloadEventRepository(),
            $this->versions,
            $this->audit,
            new FixedClock(),
            $titleQuery,
        );
    }

    private function seedGrant(string $grantRef): void
    {
        $this->grants->insert(DownloadGrant::issue(
            $grantRef,
            self::ENTITLEMENT,
            self::BUYER,
            self::ASSET_VERSION,
            self::OBJECT_KEY,
            'proxied',
            null,
            '2026-12-18 12:00:00',
        ));
    }

    private function actor(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(self::BUYER, ['buyer'], [Permissions::DOWNLOADS_REQUEST]);
    }
}
