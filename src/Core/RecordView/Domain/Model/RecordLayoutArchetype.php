<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative responsive column layout archetypes for single-record 360° and operational detail views.
 *
 * @package App\Core\RecordView\Domain\Model
 */
enum RecordLayoutArchetype: string
{
    case WorkspaceThreeColumn = 'workspace_three_column';
    case OpsTwoColumn = 'ops_two_column';
    case WorkspaceFull = 'workspace_full';

    public static function fromConfigValue(?string $raw, self $fallback = self::WorkspaceThreeColumn): self
    {
        if ($raw === null || trim($raw) === '') {
            return $fallback;
        }

        return self::tryFrom(strtolower(trim($raw))) ?? $fallback;
    }

    /**
     * @return list<string>
     */
    public function allowedZones(): array
    {
        return match ($this) {
            self::WorkspaceThreeColumn => ['left_profile', 'center_stream', 'right_relations', 'bottom_full'],
            self::OpsTwoColumn         => ['main_col', 'side_rail', 'bottom_full'],
            self::WorkspaceFull        => ['full_stage'],
        };
    }

    public function defaultRelationsZone(): string
    {
        return match ($this) {
            self::WorkspaceThreeColumn => 'right_relations',
            self::OpsTwoColumn         => 'side_rail',
            self::WorkspaceFull        => 'full_stage',
        };
    }

    public function defaultStreamZone(): string
    {
        return match ($this) {
            self::WorkspaceThreeColumn => 'center_stream',
            self::OpsTwoColumn         => 'main_col',
            self::WorkspaceFull        => 'full_stage',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::WorkspaceThreeColumn => '3-Column Workspace (Fields | Communication | Relations)',
            self::OpsTwoColumn         => '2-Column Operational (Main | Related Rail)',
            self::WorkspaceFull        => 'Full-Width Stage (12/12)',
        };
    }
}
