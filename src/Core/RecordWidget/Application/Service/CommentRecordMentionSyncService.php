<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\CompanyIsolationKeyPolicy;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordWidget\Infrastructure\Repository\SqlCommentRecordMentionRepository;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Extracts `#record` reference tokens (`#[Title]`, `#module:id`, `#Record_Title`) from comment text
 * and coordinates CBAC-verified reverse mention persistence via `SqlCommentRecordMentionRepository`.
 */
final readonly class CommentRecordMentionSyncService
{
    private ?SqlCommentRecordMentionRepository $repository;

    public function __construct(
        private ?PDO $pdo = null,
        private ?PermissionGuard $guard = null,
        ?SqlCommentRecordMentionRepository $repository = null,
    ) {
        $this->repository = $repository ?? ($pdo !== null ? new SqlCommentRecordMentionRepository($pdo) : null);
    }

    /**
     * Extracts distinct `#record` tokens outside code blocks, inline code, and Markdown URLs.
     *
     * @return list<string>
     */
    public static function extractTokens(string $content): array
    {
        $stripped = (string) preg_replace('/```[\s\S]*?```|`[^`\n]+`/u', ' ', $content);
        $stripped = (string) preg_replace('/\[[^\]\n]+\]\([^)\s"<>]+\)/u', ' ', $stripped);
        $found = [];

        if (preg_match_all('/(?<=^|\s)#\[([^\]\r\n]{1,191})\]/u', $stripped, $bracketMatches) > 0) {
            foreach ($bracketMatches[1] as $raw) {
                $clean = trim(strip_tags($raw));
                if ($clean !== '') {
                    $found[] = $clean;
                }
            }
            $stripped = (string) preg_replace('/(?<=^|\s)#\[[^\]\r\n]{1,191}\]/u', ' ', $stripped);
        }

        if (preg_match_all('/(?<=^|\s)#([\p{L}\p{N}_:\.\-\/]{2,191})/u', $stripped, $stdMatches) > 0) {
            foreach ($stdMatches[1] as $raw) {
                $clean = trim($raw, " \t\n\r\0\x0B.,;:!?");
                if ($clean !== '' && !ctype_digit($clean)) {
                    $found[] = $clean;
                }
            }
        }

        return array_values(array_unique(array_slice($found, 0, 20)));
    }

    /**
     * Synchronizes `{prefix}mod_comments_records_mentions` for a persisted comment row.
     *
     * @param array{comment_id: int, source_module: string, source_record_id: int, content: string} $commentScope
     * @return list<array{target_module: string, target_record_id: int, token: string}>
     */
    public function syncForComment(
        string $prefix,
        array $commentScope,
        ?PermissionContext $context = null,
    ): array {
        $commentId = $commentScope['comment_id'];
        $mentionsTable = $prefix . 'mod_comments_records_mentions';
        $canPersist = $this->pdo !== null
            && $this->repository !== null
            && $commentId > 0
            && TierRegistry::isValidPrefix($prefix)
            && SqlIdentifierValidator::isValid($mentionsTable)
            && SqlTableSchemaHelper::tableExists($this->pdo, $mentionsTable)
            && ($this->guard === null || ($context !== null && $context->isAuthenticated()));
        if (!$canPersist) {
            return [];
        }

        $tokens = self::extractTokens($commentScope['content']);
        $resolved = $tokens === []
            ? []
            : $this->resolveAuthorizedTargets($prefix, $tokens, $commentScope, $context);
        $this->repository->replaceMentionRows($mentionsTable, $commentId, $resolved);

        return $resolved;
    }

    /**
     * @param list<string>                                                                          $tokens
     * @param array{comment_id: int, source_module: string, source_record_id: int, content: string} $scope
     * @return list<array{target_module: string, target_record_id: int, token: string}>
     */
    private function resolveAuthorizedTargets(
        string $prefix,
        array $tokens,
        array $scope,
        ?PermissionContext $context,
    ): array {
        $modules = $this->loadCandidateTierModules($prefix, $context);
        if ($modules === []) {
            return [];
        }

        $seen = [];
        $targets = [];
        $srcKey = strtolower($scope['source_module']) . ':' . $scope['source_record_id'];

        foreach ($tokens as $token) {
            foreach ($this->resolveSingleToken($prefix, $token, $modules, $context) as $hit) {
                $hitKey = $hit['target_module'] . ':' . $hit['target_record_id'];
                if ($hitKey !== $srcKey && !isset($seen[$hitKey])) {
                    $seen[$hitKey] = true;
                    $targets[] = $hit;
                }
            }
        }

        return $targets;
    }

    /**
     * @param array<string, string> $modules
     * @return list<array{target_module: string, target_record_id: int, token: string}>
     */
    private function resolveSingleToken(
        string $prefix,
        string $token,
        array $modules,
        ?PermissionContext $context,
    ): array {
        if (preg_match('/^([a-z0-9_]+):(\d+)$/i', $token, $explicit) === 1) {
            $mod = strtolower($explicit[1]);
            $id = (int) $explicit[2];
            $table = $modules[$mod] ?? null;

            return ($table !== null && $this->isRecordAuthorized($prefix, $mod, $table, $id, $context))
                ? [['target_module' => $mod, 'target_record_id' => $id, 'token' => $token]]
                : [];
        }

        return $this->searchTokenAcrossModules($prefix, $token, $modules, $context);
    }

    /**
     * @param array<string, string> $modules
     * @return list<array{target_module: string, target_record_id: int, token: string}>
     */
    private function searchTokenAcrossModules(
        string $prefix,
        string $token,
        array $modules,
        ?PermissionContext $context,
    ): array {
        if ($this->repository === null) {
            return [];
        }
        $spaced = trim(str_replace('_', ' ', $token));
        $hits = [];

        foreach ($modules as $mod => $table) {
            $id = $this->repository->findMatchingRecordIdInTable($table, $token, $spaced);
            if ($id > 0 && $this->isRecordAuthorized($prefix, $mod, $table, $id, $context)) {
                $hits[] = ['target_module' => $mod, 'target_record_id' => $id, 'token' => $token];
            }
        }

        return $hits;
    }

    private function isRecordAuthorized(
        string $prefix,
        string $mod,
        string $table,
        int $recordId,
        ?PermissionContext $context,
    ): bool {
        $row = ($this->pdo !== null && $recordId > 0)
            ? (new RecordSecurityRowReader())->fetch($this->pdo, $table, $recordId)
            : null;
        if ($row === null || (int) ($row['special_access'] ?? 1) !== 1) {
            return false;
        }
        if ($this->guard === null || $context === null) {
            return $this->guard === null;
        }

        return $this->passesHelpdeskIsolation($prefix, $mod, $row, $context)
            && $this->guard->canRecord($context, $row + ['module_name' => $mod], 'read');
    }

    /** @param array<string, mixed> $row */
    private function passesHelpdeskIsolation(
        string $prefix,
        string $mod,
        array $row,
        PermissionContext $context,
    ): bool {
        $isCompanyScoped = TierAccessPolicy::hasCompanyIsolationForContext($context)
            || TierAccessPolicy::hasCompanyIsolationForPrefix($prefix);
        if (!$isCompanyScoped || ($this->guard !== null && $this->guard->canView($context, 'all_companies', $mod))) {
            return true;
        }

        return $context->actorCompanyId !== null
            && $context->actorCompanyId > 0
            && CompanyIsolationKeyPolicy::recordBelongsToCompany($mod, $row, $context->actorCompanyId);
    }

    /** @return array<string, string> */
    private function loadCandidateTierModules(string $prefix, ?PermissionContext $context): array
    {
        $rows = $this->repository !== null
            ? $this->repository->fetchModuleCatalogRows($prefix . 'core_module_records')
            : [];
        $map = [];
        foreach ($rows as $row) {
            $name = strtolower(trim((string) ($row['name'] ?? '')));
            if (!$this->isEligibleMentionTargetModule($name, $row, $context)) {
                continue;
            }
            $table = $this->resolveModuleTable($prefix, $name, (string) ($row['table_name'] ?? ''));
            if ($table !== null) {
                $map[$name] = $table;
            }
        }

        return $map;
    }

    /** @param array<string, mixed> $row */
    private function isEligibleMentionTargetModule(
        string $name,
        array $row,
        ?PermissionContext $context,
    ): bool {
        if ($name === '' || $name === 'comments') {
            return false;
        }
        $isActive = ((int) ($row['is_active'] ?? 1) === 1) && ((int) ($row['special_access'] ?? 1) === 1);
        $isCrud = strtolower(trim((string) ($row['type'] ?? 'crud'))) !== 'log';
        $canView = $this->guard === null
            || ($context !== null && $this->guard->canView($context, 'module', $name));

        return $isActive && $isCrud && $canView;
    }

    private function resolveModuleTable(string $prefix, string $modName, string $rawTable): ?string
    {
        if ($this->pdo === null) {
            return null;
        }
        $candidates = [];
        if ($rawTable !== '') {
            $candidates[] = TierRegistry::replaceTablePrefix($rawTable, $prefix);
        }
        $candidates[] = $prefix . 'mod_' . $modName . '_records';
        foreach (array_unique($candidates) as $cand) {
            if (SqlIdentifierValidator::isValid($cand) && SqlTableSchemaHelper::tableExists($this->pdo, $cand)) {
                return $cand;
            }
        }

        return null;
    }
}
