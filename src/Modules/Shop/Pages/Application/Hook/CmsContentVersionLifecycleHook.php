<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Pages\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Modules\Shop\Pages\Application\Service\ContentVersionManagerService;
use App\Modules\Shop\Pages\Infrastructure\Repository\SqlContentVersionRepository;
use PDO;
use PDOException;

/**
 * Automatically captures immutable content snapshots in `{prefix}core_content_versions`
 * whenever a CMS Page (`shop_pages`/`pages`) or Plugin (`layout_widgets`) is created or updated.
 *
 * @package App\Modules\Shop\Pages\Application\Hook
 */
final readonly class CmsContentVersionLifecycleHook implements RecordLifecycleHookInterface
{
    private const array SNAPSHOT_FIELDS = [
        'title',
        'subtitle',
        'excerpt',
        'content',
        'meta_title',
        'meta_description',
        'content_html',
        'params_json',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    public function supportsModule(string $moduleName, string $phase): bool
    {
        return ContentVersionManagerService::resolveEntityType($moduleName) !== null
            && in_array($phase, ['after_create', 'after_update'], true);
    }

    public function handle(RecordLifecycleHookContext $context): array
    {
        $recordId = $context->recordId ?? 0;
        $entityType = ContentVersionManagerService::resolveEntityType($context->module->name);
        if ($recordId <= 0 || $entityType === null) {
            return $context->payload;
        }

        $merged = array_merge($context->snapshot ?? [], $context->payload);
        $snapshot = [];
        foreach (self::SNAPSHOT_FIELDS as $field) {
            if (array_key_exists($field, $merged) && is_scalar($merged[$field])) {
                $snapshot[$field] = (string) $merged[$field];
            }
        }
        if ($snapshot === []) {
            return $context->payload;
        }

        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($context->module->tableName))) ?? 's_';
        $note = $context->phase === 'after_create' ? 'Initial version' : null;
        try {
            $manager = new ContentVersionManagerService(new SqlContentVersionRepository($this->pdo, $prefix));
            $manager->captureSnapshot(
                $entityType,
                $recordId,
                $snapshot,
                max(1, $context->actorContext->actorUserId),
                $note
            );
        } catch (PDOException $e) {
            $sqlState = (string) $e->getCode();
            if ($sqlState !== '42S02' && $sqlState !== 'HY000') {
                throw $e;
            }
        }

        return $context->payload;
    }
}
