<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlEmailPrefixMatchRepository;
use PDO;

/**
 * Dynamically matches CRM/Helpdesk entities by `#34 system_prefixes` (`{prefix}core_prefix_records`
 * joined with `{prefix}core_module_records`) embedded in email subject and body content.
 */
final readonly class EmailPrefixMatchService
{
    private const string REGEX_PREFIX_OPEN = '/(?:\[#|\b)(';
    private const string REGEX_SUFFIX_NUMERIC = '(?:[\/-]?\d+)+)(?:\]|\b)/i';
    private const string REGEX_SUFFIX_ALPHANUMERIC = '(?:[\/-]?[A-Za-z0-9]+)+)(?:\]|\b)/i';

    private string $tablePrefix;
    private SqlEmailPrefixMatchRepository $repository;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?SqlEmailPrefixMatchRepository $repository = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = $repository ?? new SqlEmailPrefixMatchRepository($this->pdo);
    }

    /**
     * Dynamically matches any configured module record referenced by its `#34` prefix in email text.
     *
     * @param list<string>|null $candidateModules Optional subset of technical module names.
     * @return array<string, mixed>|null
     */
    public function matchAnyByPrefix(string $content, ?array $candidateModules = null): ?array
    {
        if (trim($content) === '') {
            return null;
        }
        $modules = $candidateModules
            ?? array_map(
                static fn(array $m): string => (string) ($m['name'] ?? ''),
                SqlNumberingPrefixRepository::listAllActiveModulePrefixes($this->pdo, $this->tablePrefix)
            );

        foreach ($modules as $moduleName) {
            if ($moduleName === '') {
                continue;
            }
            $matched = $this->matchModuleByPrefix((string) $moduleName, $content);
            if ($matched !== null) {
                return $matched;
            }
        }

        return null;
    }

    /**
     * Matches a specific module's record using its active `#34` prefixes and `#1` `route_url`.
     *
     * @return array<string, mixed>|null
     */
    public function matchModuleByPrefix(string $moduleName, string $content): ?array
    {
        if (trim($content) === '') {
            return null;
        }
        $meta = SqlNumberingPrefixRepository::findModulePrefixMetadata($moduleName, $this->pdo, $this->tablePrefix);
        $prefixes = SqlNumberingPrefixRepository::findActivePrefixesForModule(
            $moduleName,
            $this->pdo,
            $this->tablePrefix
        );
        $suffix = ($meta['number_match_mode'] ?? 'exact') === 'alphanumeric'
            ? self::REGEX_SUFFIX_ALPHANUMERIC
            : self::REGEX_SUFFIX_NUMERIC;

        foreach ($prefixes as $pfx) {
            $regex = self::REGEX_PREFIX_OPEN . preg_quote($pfx, '/') . $suffix;
            if (!preg_match($regex, $content, $m)) {
                continue;
            }
            $row = $this->repository->findRecordByMatchedToken((string) $meta['table_name'], $meta, $m[1]);
            if ($row !== null) {
                return $this->formatMatchPayload($row, $meta);
            }
        }

        return null;
    }

    /**
     * @return array{id: int, type: string, name: string, url: string, contract_id: ?int, project_id: ?int}|null
     */
    public function matchTicketByPrefix(string $content): ?array
    {
        /** @var array{id: int, type: string, name: string, url: string, contract_id: ?int, project_id: ?int}|null */
        return $this->matchModuleByPrefix('tickets', $content);
    }

    /**
     * @return array{id: int, type: string, name: string, url: string, project_id: ?int, contract_id: ?int}|null
     */
    public function matchTaskByPrefix(string $content): ?array
    {
        /** @var array{id: int, type: string, name: string, url: string, project_id: ?int, contract_id: ?int}|null */
        return $this->matchModuleByPrefix('project_tasks', $content);
    }

    /**
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function matchProjectByPrefix(string $content): ?array
    {
        /** @var array{id: int, type: string, name: string, url: string}|null */
        return $this->matchModuleByPrefix('projects', $content);
    }

    /**
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function matchContractByPrefix(string $content): ?array
    {
        /** @var array{id: int, type: string, name: string, url: string}|null */
        return $this->matchModuleByPrefix('contracts', $content);
    }

    /**
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function matchOpportunityByPrefix(string $content): ?array
    {
        /** @var array{id: int, type: string, name: string, url: string}|null */
        return $this->matchModuleByPrefix('opportunities', $content);
    }

    /**
     * Resolves configured `#34` prefixes for a given module name or returns explicit fallbacks.
     *
     * @param list<string> $fallbacks
     * @return list<string>
     */
    public function loadPrefixesForModule(string $moduleName, array $fallbacks = []): array
    {
        return SqlNumberingPrefixRepository::findActivePrefixesForModule(
            $moduleName,
            $this->pdo,
            $this->tablePrefix,
            $fallbacks
        );
    }

    /**
     * Resolves configured `#34` prefixes by module ID or returns explicit fallbacks.
     *
     * @param list<string> $fallbacks
     * @return list<string>
     */
    public function loadConfiguredPrefixes(int $moduleId, array $fallbacks = []): array
    {
        return SqlNumberingPrefixRepository::findConfiguredPrefixesByModuleId(
            $moduleId,
            $this->pdo,
            $this->tablePrefix,
            $fallbacks
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function formatMatchPayload(array $row, array $meta): array
    {
        $id = (int) $row['id'];
        $fieldKey = (string) ($meta['field_key'] ?? 'id');
        $titleField = (string) ($meta['title_field'] ?? 'name');
        $routeBase = rtrim((string) ($meta['route_url'] ?? ''), '/');
        $displayName = $fieldKey === $titleField
            ? (string) ($row[$titleField] ?? '')
            : trim((string) ($row[$fieldKey] ?? '') . ' ' . (string) ($row[$titleField] ?? ''));

        $payload = [
            'id'   => $id,
            'type' => (string) ($meta['entity_type'] ?? 'record'),
            'name' => $displayName,
            'url'  => $routeBase . '/' . $id,
        ];

        $parentFks = is_array($meta['parent_fk_fields'] ?? null) ? $meta['parent_fk_fields'] : [];
        foreach ($parentFks as $outputKey => $sourceCol) {
            $payload[(string) $outputKey] = ($sourceCol !== null && !empty($row[$sourceCol]))
                ? (int) $row[$sourceCol]
                : null;
        }

        return $payload;
    }
}
