<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * n8n-Inspired Workflow Templates & Blueprints Catalog (`#65 Workflows`).
 *
 * Loads ready-to-use, 1-click workflow blueprints from declarative `config/automation/workflow_blueprints.php`.
 *
 * @package App\Modules\Panel\Automation\Workflows\Domain\Service
 */
final readonly class WorkflowBlueprintCatalog
{
    /**
     * Returns all available workflow blueprints indexed by `blueprint_key`.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getAll(): array
    {
        $file = dirname(__DIR__, 7) . '/config/automation/workflow_blueprints.php';
        $loaded = is_file($file) ? require $file : [];

        return is_array($loaded) ? $loaded : [];
    }

    /**
     * Returns all available workflow blueprints as a sequential list.
     *
     * @return list<array<string, mixed>>
     */
    public static function listAll(): array
    {
        return array_values(self::getAll());
    }

    /**
     * Returns a single blueprint by key, or null if not found.
     *
     * @return array<string, mixed>|null
     */
    public static function findByKey(string $key): ?array
    {
        $all = self::getAll();

        return $all[$key] ?? null;
    }
}
