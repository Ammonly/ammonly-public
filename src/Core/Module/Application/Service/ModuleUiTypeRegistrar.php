<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Registry\UiTypeRegistry;
use App\Core\Engine\Application\Registry\UiTypeTemplateResolver;
use App\Core\Module\Domain\Contract\UiTypeProviderManifestInterface;
use App\Core\Module\Infrastructure\Repository\SqlModuleUiTypeRepository;
use InvalidArgumentException;
use PDO;

/**
 * Registers and safely unregisters module-provided UiTypes by unique machine `name`.
 *
 * Delegates persistence to `SqlModuleUiTypeRepository`, which assigns surrogate IDs `>= 10,000`
 * while treating machine `name` (with `owner_module` protection) as the logical identity.
 *
 * @package App\Core\Module\Application\Service
 */
final readonly class ModuleUiTypeRegistrar
{
    /**
     * Registers all UiTypes declared by a module manifest.
     *
     * @return int Number of UiType records inserted or updated.
     */
    public static function registerForModule(
        PDO $pdo,
        string $tablePrefix,
        string $moduleName,
        UiTypeProviderManifestInterface $manifest,
        int $userId = 1,
    ): int {
        $uitypes = $manifest->getUiTypes();
        if ($uitypes === []) {
            return 0;
        }
        $ownerModule = trim($moduleName);
        if ($ownerModule === '') {
            throw new InvalidArgumentException('Module name cannot be empty when registering UiTypes.');
        }

        $repo = new SqlModuleUiTypeRepository($pdo, $tablePrefix);
        $count = 0;
        foreach ($uitypes as $rawName => $spec) {
            $name = UiTypeRegistry::assertValidName((string) $rawName);
            $repo->upsert($ownerModule, $name, self::normalizeSpec($name, $spec), $userId);
            $count++;
        }

        return $count;
    }

    /**
     * Disables or deletes UiTypes owned by a module only when no field references them.
     *
     * @return int Number of removed UiType records.
     */
    public static function unregisterUnusedForModule(PDO $pdo, string $tablePrefix, string $moduleName): int
    {
        return (new SqlModuleUiTypeRepository($pdo, $tablePrefix))->unregisterUnused($moduleName);
    }

    /**
     * @param array<string, mixed> $spec
     * @return array{
     *     label: string,
     *     category: string,
     *     db_type: string,
     *     form_render_path: string|null,
     *     search_render_path: string|null,
     *     icon_class: string|null,
     *     example: string|null,
     *     description: string|null,
     *     is_searchable_type: int,
     *     supports_placeholder: int
     * }
     */
    private static function normalizeSpec(string $name, array $spec): array
    {
        return [
            'label' => trim((string) ($spec['label'] ?? $name)),
            'category' => trim((string) ($spec['category'] ?? 'textual')) ?: 'textual',
            'db_type' => trim((string) ($spec['db_type'] ?? 'VARCHAR(255)')) ?: 'VARCHAR(255)',
            'form_render_path' => self::validateOptionalTemplate($spec['form_render_path'] ?? null, 'form'),
            'search_render_path' => self::validateOptionalTemplate($spec['search_render_path'] ?? null, 'search'),
            'icon_class' => isset($spec['icon_class']) ? trim((string) $spec['icon_class']) : null,
            'example' => isset($spec['example']) ? trim((string) $spec['example']) : null,
            'description' => isset($spec['description']) ? trim((string) $spec['description']) : null,
            'is_searchable_type' => !empty($spec['is_searchable_type']) ? 1 : 0,
            'supports_placeholder' => !array_key_exists('supports_placeholder', $spec)
                || !empty($spec['supports_placeholder']) ? 1 : 0,
        ];
    }

    private static function validateOptionalTemplate(mixed $rawPath, string $surface): ?string
    {
        if (!is_string($rawPath) || trim($rawPath) === '') {
            return null;
        }

        return UiTypeTemplateResolver::assertSafeTemplatePath($rawPath, $surface);
    }
}
