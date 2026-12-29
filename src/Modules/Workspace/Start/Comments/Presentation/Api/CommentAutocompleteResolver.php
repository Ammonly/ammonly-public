<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Search\Application\Service\GlobalSearchServiceInterface;
use App\Core\Search\Domain\Model\SearchMode;
use App\Core\Search\Domain\Model\SearchQuery;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentMentionCompanyScopeRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentStructureMentionRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Infrastructure\Repository\SqlCommentMentionCompanyScopeRepository;
use App\Modules\Workspace\Start\Comments\Infrastructure\Repository\SqlCommentStructureMentionRepository;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use Exception;
use PDO;

/**
 * Resolves @mentions and #records autocomplete suggestions for comment inputs.
 *
 * @package App\Modules\Workspace\Start\Comments\Presentation\Api
 */
final readonly class CommentAutocompleteResolver
{
    private ?UserRepositoryInterface $userRepository;
    private ?CommentStructureMentionRepositoryInterface $structureMentionRepo;
    private ?CommentMentionCompanyScopeRepositoryInterface $companyScopeRepo;

    public function __construct(
        mixed $userRepository = null,
        private ?GlobalSearchServiceInterface $searchService = null,
        mixed $pdo = null,
        ?CommentStructureMentionRepositoryInterface $structureMentionRepo = null,
        ?CommentMentionCompanyScopeRepositoryInterface $companyScopeRepo = null,
    ) {
        $this->userRepository = $userRepository instanceof UserRepositoryInterface ? $userRepository : null;
        $db = $pdo instanceof PDO ? $pdo : null;
        $this->structureMentionRepo = $structureMentionRepo
            ?? ($db !== null ? new SqlCommentStructureMentionRepository($db) : null);
        $this->companyScopeRepo = $companyScopeRepo
            ?? ($db !== null ? new SqlCommentMentionCompanyScopeRepository($db) : null);
    }

    /**
     * Resolves matching users for @mentions or matching records for #record references.
     *
     * @param string             $type  Suggestion type ('mention', 'record', 'hash').
     * @param string             $query Query search string.
     * @param int                $limit Maximum results to return.
     * @param PermissionContext  $ctx   Actor permission context.
     * @return array<int, array<string, mixed>>
     */
    public function resolve(string $type, string $query, int $limit, PermissionContext $ctx): array
    {
        if ($type === 'record' || $type === 'hash') {
            return $this->searchRecords($query, $limit, $ctx);
        }

        return $this->searchMentions($query, $limit, $ctx);
    }

    /**
     * Searches active users and organizational structure nodes for @mention autocompletion.
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchMentions(string $query, int $limit, ?PermissionContext $ctx = null): array
    {
        if ($ctx !== null && AppTier::tryFromTierId($ctx->actorTierId)?->hasCapability('cms') === true) {
            return [];
        }
        if ($ctx !== null && TierAccessPolicy::hasCompanyIsolationForContext($ctx)) {
            return $this->resolveHelpdeskCompanyMentions($query, $limit, $ctx);
        }

        $results = $this->resolveStructureMentions($query);
        $userLimit = max(1, $limit - count($results));
        $userResults = $this->resolveUserMentions($query, $userLimit);

        return array_merge($results, $userResults);
    }

    /**
     * Strictly isolates Helpdesk (`tier_id = 2`) customer autocomplete by `company_id`.
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveHelpdeskCompanyMentions(string $query, int $limit, PermissionContext $ctx): array
    {
        $actorCompanyId = $this->companyScopeRepo?->findActiveUserCompanyId($ctx->actorUserId) ?? 0;
        if ($actorCompanyId <= 0 || $this->companyScopeRepo === null) {
            return [];
        }

        if ($this->userRepository !== null) {
            $candidates = $this->userRepository->searchAutocomplete($query, $limit);
            $scoped = array_values(array_filter(
                $candidates,
                fn(array $user): bool => $this->resolveHelpdeskCandidateCompanyId($user) === $actorCompanyId
            ));

            return $this->formatUserMentions($scoped);
        }

        return $this->formatUserMentions(
            $this->companyScopeRepo->searchCompanyUsers($actorCompanyId, $query, $limit)
        );
    }

    /** @param array<string, mixed> $user */
    private function resolveHelpdeskCandidateCompanyId(array $user): int
    {
        if (array_key_exists('company_id', $user)) {
            return (int) $user['company_id'];
        }

        return $this->companyScopeRepo !== null
            ? $this->companyScopeRepo->findUserCompanyId((int) ($user['id'] ?? 0))
            : 0;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function resolveStructureMentions(string $query): array
    {
        if ($this->structureMentionRepo === null) {
            return [];
        }

        $nodes = $this->structureMentionRepo->searchStructureNodes($query, 4);
        $results = [];
        foreach ($nodes as $node) {
            $name = (string) ($node['name'] ?? '');
            $results[] = [
                'id'           => 'struct_' . $node['id'],
                'username'     => $name,
                'name'         => $name,
                'email'        => 'Department / Team',
                'initials'     => 'DZ',
                'icon_class'   => 'bi bi-diagram-3-fill',
                'is_structure' => true,
                'tag'          => '@' . str_replace(' ', '_', $name),
                'label'        => $name . ' (Department)',
            ];
        }

        return $results;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function resolveUserMentions(string $query, int $limit): array
    {
        if ($this->userRepository === null) {
            return [];
        }

        return $this->formatUserMentions($this->userRepository->searchAutocomplete($query, $limit));
    }

    /**
     * @param array<int, array<string, mixed>> $users
     * @return array<int, array<string, mixed>>
     */
    private function formatUserMentions(array $users): array
    {
        $results = [];
        foreach ($users as $user) {
            $username = (string) ($user['username'] ?? '');
            $email = (string) ($user['email'] ?? '');
            $results[] = [
                'id'           => $user['id'],
                'username'     => $username,
                'name'         => $username,
                'email'        => $email,
                'initials'     => mb_strtoupper(mb_substr($username, 0, 2)),
                'is_structure' => false,
                'tag'          => '@' . $username,
                'label'        => $username . ($email !== '' ? ' (' . $email . ')' : ''),
            ];
        }

        return $results;
    }

    /**
     * Searches records across modules for #record autocompletion.
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchRecords(string $query, int $limit, PermissionContext $ctx): array
    {
        if ($this->searchService === null || $query === '') {
            return [];
        }

        try {
            $searchQuery = new SearchQuery($query, SearchMode::SMART, [], $limit);
            $resultSet = $this->searchService->search($searchQuery, $ctx);
            $results = [];

            foreach ($resultSet->groups as $group) {
                foreach ($group->results as $record) {
                    $rawTitle = trim($record->title);
                    $cleanTitle = (string) preg_replace(
                        '/[^\p{L}\p{N}_\.\-\/]/u',
                        '',
                        str_replace(' ', '_', $rawTitle)
                    );
                    $cleanTitle = trim($cleanTitle, '_');
                    $tagTitle = $cleanTitle !== '' ? $cleanTitle : (string) $record->id;
                    $tag = '#' . $tagTitle;

                    $results[] = [
                        'id'           => $record->id,
                        'module_name'  => $record->moduleName,
                        'module_label' => $record->moduleLabel,
                        'icon_class'   => $record->iconClass,
                        'title'        => $record->title,
                        'tag'          => $tag,
                        'label'        => $record->title . ' (' . $record->moduleLabel . ')',
                    ];
                    if (count($results) >= $limit) {
                        break 2;
                    }
                }
            }

            return $results;
        } catch (Exception $e) {
            error_log('Search records autocomplete failed: ' . $e->getMessage());

            return [];
        }
    }
}
