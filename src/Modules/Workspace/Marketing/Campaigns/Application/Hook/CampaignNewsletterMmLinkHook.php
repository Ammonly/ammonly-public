<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Campaigns\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\RelationMmLinkHookInterface;
use App\Core\Engine\Domain\Contract\RelationMmUnlinkHookInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Modules\Workspace\Marketing\Campaigns\Application\Service\CampaignNewsletterMmLinkSynchronizer;
use PDO;

/**
 * Bridges campaign-to-contact M:M link and unlink events bidirectionally into `#145 Forms`.
 */
final readonly class CampaignNewsletterMmLinkHook implements RelationMmLinkHookInterface, RelationMmUnlinkHookInterface
{
    private CampaignNewsletterMmLinkSynchronizer $synchronizer;

    public function __construct(PDO $pdo, MetadataRepositoryInterface $metadata)
    {
        $this->synchronizer = new CampaignNewsletterMmLinkSynchronizer($pdo, $metadata);
    }

    /** @return array<string, mixed>|null */
    public function beforeLink(
        ModuleMetadata $sourceModule,
        int $sourceRecordId,
        ModuleMetadata $targetModule,
        int $targetRecordId,
        ?PermissionContext $context = null,
    ): ?array {
        unset($context);
        $pair = $this->synchronizer->matchCampaignContactPair(
            $sourceModule,
            $sourceRecordId,
            $targetModule,
            $targetRecordId
        );
        if ($pair === null) {
            return null;
        }
        $nwlCamp = $this->synchronizer->assertLinkAllowed($pair['campaign_module'], $pair['campaign_id']);
        if ($nwlCamp === null) {
            return null;
        }

        return [
            'newsletter_campaign' => $nwlCamp,
            'contact_module'      => $pair['contact_module'],
            'contact_id'          => $pair['contact_id'],
        ];
    }

    /** @param array<string, mixed> $state */
    public function afterLink(array $state, ?PermissionContext $context = null): void
    {
        $nwlCamp = $state['newsletter_campaign'] ?? null;
        $contactModule = $state['contact_module'] ?? null;
        $contactId = $state['contact_id'] ?? null;
        if (is_array($nwlCamp) && $contactModule instanceof ModuleMetadata && is_int($contactId)) {
            /** @var array{id: int, public_name: ?string} $nwlCamp */
            $this->synchronizer->recordManualConfirmationIfNeeded($nwlCamp, $contactModule, $contactId, $context);
        }
    }

    /** @return array<string, mixed>|null */
    public function beforeUnlink(
        ModuleMetadata $sourceModule,
        int $sourceRecordId,
        ModuleMetadata $targetModule,
        int $targetRecordId,
        ?PermissionContext $context = null,
    ): ?array {
        unset($context);
        $pair = $this->synchronizer->matchCampaignContactPair(
            $sourceModule,
            $sourceRecordId,
            $targetModule,
            $targetRecordId
        );
        if ($pair === null) {
            return null;
        }
        $nwlCamp = $this->synchronizer->resolveUnlinkTarget($pair['campaign_module'], $pair['campaign_id']);
        if ($nwlCamp === null) {
            return null;
        }

        return [
            'newsletter_campaign' => $nwlCamp,
            'contact_module'      => $pair['contact_module'],
            'contact_id'          => $pair['contact_id'],
        ];
    }

    /** @param array<string, mixed> $state */
    public function afterUnlink(array $state, ?PermissionContext $context = null): void
    {
        $nwlCamp = $state['newsletter_campaign'] ?? null;
        $contactModule = $state['contact_module'] ?? null;
        $contactId = $state['contact_id'] ?? null;
        if (is_array($nwlCamp) && $contactModule instanceof ModuleMetadata && is_int($contactId)) {
            /** @var array{id: int, public_name: ?string} $nwlCamp */
            $this->synchronizer->recordManualUnsubscribeIfNeeded($nwlCamp, $contactModule, $contactId, $context);
        }
    }
}
