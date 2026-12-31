<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;

/**
 * Builds the template context for the `Default Views Configuration` studio tab on `/panel/system/modules/{id}`,
 * hydrating the managed target module's metadata, fields, sections, and stored `view_defaults_json`.
 */
final readonly class ManagedModuleStudioContextBuilder
{
    /**
     * @param array<string, mixed> $moduleRecordRow
     * @return array<string, mixed>|null
     */
    public static function build(
        MetadataRepositoryInterface $metadataRepo,
        array $moduleRecordRow,
        ?string $level = null,
    ): ?array {
        $targetId = (int) ($moduleRecordRow['id'] ?? 0);
        $targetName = trim((string) ($moduleRecordRow['name'] ?? ''));
        if ($targetId <= 0 || $targetName === '') {
            return null;
        }
        $targetModule = ModuleMetadata::fromRow($moduleRecordRow);
        $tierSlug = self::resolveTargetTierSlug($moduleRecordRow, $targetModule, $level);
        $fields = [];
        $sections = [];
        try {
            $fields = $metadataRepo->findFields($targetId);
            $sections = $metadataRepo->findSections($targetId);
        } catch (Exception $e) {
            error_log('[ManagedModuleStudioContextBuilder] Metadata lookup failed: ' . $e->getMessage());
        }
        $rawDefaults = $moduleRecordRow['view_defaults_json'] ?? null;
        $decoded = (is_string($rawDefaults) && trim($rawDefaults) !== '')
            ? json_decode($rawDefaults, true)
            : $rawDefaults;
        $viewDefaults = is_array($decoded) ? $decoded : [];

        return [
            'module'        => $targetModule,
            'fields'        => $fields,
            'sections'      => $sections,
            'tier'          => $tierSlug,
            'view_defaults' => $viewDefaults,
        ];
    }

    /** @param array<string, mixed> $row */
    private static function resolveTargetTierSlug(
        array $row,
        ModuleMetadata $targetModule,
        ?string $level,
    ): string {
        $byTierId = isset($row['tier_id']) && is_numeric($row['tier_id'])
            ? AppTier::tryFromTierId((int) $row['tier_id'])
            : null;
        $byRowSlug = is_string($row['tier'] ?? null) && trim($row['tier']) !== ''
            ? AppTier::tryFromProfile(trim($row['tier']))
            : null;
        $byLevel = $level !== null && trim($level) !== ''
            ? AppTier::tryFromProfile(trim($level))
            : null;

        return ($byTierId ?? $byRowSlug ?? $byLevel ?? $targetModule->getTier())->value;
    }
}
