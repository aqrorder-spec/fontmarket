<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Common\Authorization\Permissions;
use Modules\Asset\Application\DTO\DownloadDecision;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Signer;
use Modules\Delivery\Application\Commands\RequestDownload;
use Modules\Delivery\Application\Queries\EntitlementAuthorizationQuery;
use Tests\Support\Delivery\FakeAssetVersionRepository;
use Tests\Support\Asset\S3FakeTransport;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\Delivery\FakeLicenseEntitlementQuery;
use Tests\Support\Delivery\FixedDeliveryPolicy;
use Tests\Support\Delivery\InMemoryDownloadEventRepository;
use Tests\Support\Delivery\InMemoryDownloadGrantRepository;
use Tests\Support\TestCase;

/**
 * S3-M08 (work order §5; AST-S3-08): the PRESIGNED buyer download gains
 * the response overrides — the signed GET's query carries
 * response-content-disposition (attachment + the safe filename),
 * response-content-type (the validated version MIME), and
 * response-cache-control (the private posture), ALL inside the SigV4
 * canonical query (a tampered override flips the signature).
 *
 * @covers S3-M08
 */
final class PresignedResponseOverridesTest extends TestCase
{
    private const OBJECT_KEY = 'private-master/0123456789abcdefghijXZ.zip';

    public function testThePresignedDownloadUrlCarriesTheSignedResponseOverrides(): void
    {
        $overrides = [
            'response-content-disposition' => 'attachment; filename="Beautiful-Serif-Pro.zip"',
            'response-content-type'         => 'application/zip',
            'response-cache-control'        => 'private, max-age=0, must-revalidate',
        ];

        $presigned = $this->adapter()->presignDownload(self::OBJECT_KEY, 300, $overrides);

        $url = $presigned['url'];
        self::assertStringContainsString('response-content-disposition=attachment%3B%20filename%3D%22Beautiful-Serif-Pro.zip%22', $url, 'The attachment disposition + the safe filename ride the query.');
        self::assertStringContainsString('response-content-type=application%2Fzip', $url, 'The validated MIME rides the query.');
        self::assertStringContainsString('response-cache-control=private%2C%20max-age%3D0%2C%20must-revalidate', $url, 'The private cache posture rides the query.');
        self::assertStringContainsString('X-Amz-Signature=', $url, 'The URL is SigV4-signed.');

        // The signed-query proof: the signature covers the overrides.
        $signatureWith = $this->extractSignature($url);

        $tampered   = $overrides;
        $tampered['response-content-disposition'] = 'inline';

        $presignedTampered = $this->adapter()->presignDownload(self::OBJECT_KEY, 300, $tampered);

        self::assertNotSame($signatureWith, $this->extractSignature($presignedTampered['url']), 'A tampered override flips the signature — the overrides are INSIDE the canonical query.');
    }

    public function testTheOverrideLessPresignDownloadStaysTheFrozenForm(): void
    {
        $presigned = $this->adapter()->presignDownload(self::OBJECT_KEY, 300);

        self::assertStringContainsString('X-Amz-Expires=300', $presigned['url']);
        self::assertStringNotContainsString('response-content-disposition', $presigned['url'], 'The frozen options-less form gains NO override params.');
        self::assertStringNotContainsString('response-content-type', $presigned['url']);
    }

    public function testRequestDownloadIssuesThePresignedUrlWithTheOverridesWhenTheAdapterCanSign(): void
    {
        $version = new AssetVersion(
            id: 55,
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
        );

        $adapter  = $this->adapter();
        $versions = new FakeAssetVersionRepository();
        $versions->add($version);
        $grants   = new InMemoryDownloadGrantRepository();
        $events   = new InMemoryDownloadEventRepository();
        $clock    = new \Tests\Support\Delivery\FixedClock();

        $entitlements = new FakeLicenseEntitlementQuery();
        $entitlements->addRow([
            'id'               => 42,
            'buyer_id'         => 7,
            'status'           => 'active',
            'asset_version_id' => 55,
            'order_number'     => 'FM-PresignedOverrideUnit01',
            'price_minor'      => 1000,
        ]);

        $authorization = new EntitlementAuthorizationQuery($entitlements, $grants, $clock, new FixedDeliveryPolicy(0, 300));

        // RequestDownload's authorization seam is the ASSET-side contract
        // (the Delivery-side interface is a different name).
        $entitled = new class implements \Modules\Asset\Application\Contracts\EntitlementQueryInterface {
            public function authorizeDownload(int $userId, int $assetVersionId): \Modules\Asset\Application\DTO\DownloadDecision
            {
                return DownloadDecision::granted(42, 55);
            }
        };

        $command = new RequestDownload(
            $grants,
            $events,
            $entitled,
            $entitlements,
            $versions,
            $adapter,
            new SpyOutbox(),
            new SpyAuditWriter(),
            $clock,
            new FixedDeliveryPolicy(0, 300),
            new class implements \Modules\Delivery\Application\Contracts\ProductTitleQueryInterface {
                public function displayNameForVersion(int $assetVersionId): ?string
                {
                    return 'Beautiful Serif Pro';
                }
            },
        );

        $access = $command->handle($this->actor(), 42);

        self::assertNotNull($access->url, 'The presigned posture issues the URL.');
        self::assertStringContainsString('response-content-disposition=attachment%3B%20filename%3D%22Beautiful-Serif-Pro.zip%22', $access->url, 'The presigned URL carries the attachment override with the safe policy filename.');
        self::assertStringContainsString('response-content-type=application%2Fzip', $access->url, 'The presigned URL carries the validated MIME override.');
        self::assertStringContainsString('response-cache-control=private', $access->url, 'The private cache posture rides the query.');
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    private function adapter(): S3SigV4Adapter
    {
        return new S3SigV4Adapter(
            'example-bucket',
            'us-east-1',
            new S3SigV4Signer('AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1'),
            new S3FakeTransport(),
        );
    }

    private function extractSignature(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return (string) ($query['X-Amz-Signature'] ?? '');
    }

    private function actor(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(7, ['buyer'], [Permissions::DOWNLOADS_REQUEST]);
    }
}
