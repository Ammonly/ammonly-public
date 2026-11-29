<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Search\Application\Service\GlobalSearchServiceInterface;
use App\Core\Search\Domain\Model\SearchMode;
use App\Core\Search\Domain\Model\SearchQuery;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Comments\Domain\Repository\CommentMentionCompanyScopeRepositoryInterface;
use App\Modules\Comments\Domain\Repository\CommentStructureMentionRepositoryInterface;
use App\Modules\Comments\Infrastructure\Factory\CommentRepositoryFactory;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use Exception;

/**
 * Application service resolving tier-isolated @mentions and #records autocomplete suggestions.
 *
 * @package App\Modules\Comments\Application\Service
 */
final readonly class CommentAutocompleteService implements CommentAutocompleteServiceInterface
{
    public function __construct(
        private ?UserRepositoryInterface $userRepository = null,
        private ?GlobalSearchServiceInterface $searchService = null,
        private ?CommentStructureMentionRepositoryInterface $structureMentionRepo = null,
        private ?CommentMentionCompanyScopeRepositoryInterface $companyScopeRepo = null,
    ) {
    }

    /**
     * Creates an instance from legacy connection bridge objects without exposing PDO to Presentation.
     */
    public static function fromConnection(
        ?UserRepositoryInterface $userRepository = null,
        ?GlobalSearchServiceInterface $searchService = null,
        mixed $connection = null,
        ?CommentStructureMentionRepositoryInterface $structureMentionRepo = null,
        ?CommentMentionCompanyScopeRepositoryInterface $companyScopeRepo = null,
    ): self {
        return new self(
            userRepository:       $userRepository,
            searchService:        $searchService,
            structureMentionRepo: $structureMentionRepo
                ?? CommentRepositoryFactory::createStructureMentionRepository($connection),
            companyScopeRepo:     $companyScopeRepo
                ?? CommentRepositoryFactory::createCompanyScopeRepository($connection),
        );
    }

    /** {@inheritdoc} */
    public function resolve(string $type, string $query, int $limit, PermissionContext $ctx): array
    {
        if (!$ctx->isAuthenticated()) {
            return [];
        }

        if ($type === 'record' || $type === 'hash') {
            return $this->searchRecords($query, $limit, $ctx);
        }

        return $this->searchMentions($query, $limit, $ctx);
    }

    /** @return array<int, array<string, mixed>> */
    private function searchMentions(string $query, int $limit, PermissionContext $ctx): array
    {
        if ($ctx->actorTierId === AppTier::from('shop')->tierId()) {
            return [];
        }
        if ($ctx->actorTierId === AppTier::from('helpdesk')->tierId()) {
            return $this->resolveHelpdeskCompanyMentions($query, $limit, $ctx);
        }

        $activeTier = AppTier::tryFromTierId($ctx->actorTierId);
        $results = $this->resolveStructureMentions($query, $activeTier);
        $userLimit = max(1, $limit - count($results));
        $userResults = $this->resolveUserMentions($query, $userLimit);

        return array_merge($results, $userResults);
    }

    /** @return array<int, array<string, mixed>> */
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

    /** @return array<int, array<string, mixed>> */
    private function resolveStructureMentions(string $query, ?AppTier $activeTier): array
    {
        if ($this->structureMentionRepo === null) {
            return [];
        }

        $nodes = $this->structureMentionRepo->searchStructureNodes($query, 4, $activeTier);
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

    /** @return array<int, array<string, mixed>> */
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

    /** @return array<int, array<string, mixed>> */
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

                    $results[] = [
                        'id'           => $record->id,
                        'module_name'  => $record->moduleName,
                        'module_label' => $record->moduleLabel,
                        'icon_class'   => $record->iconClass,
                        'title'        => $record->title,
                        'tag'          => '#' . $tagTitle,
                        'label'        => $record->title . ' (' . $record->moduleLabel . ')',
                    ];
                    if (count($results) >= $limit) {
                        break 2;
                    }
                }
            }

            return $results;
        } catch (Exception $e) {
            error_log('[CommentAutocompleteService] Search records autocomplete failed: ' . $e->getMessage());

            return [];
        }
    }
}
