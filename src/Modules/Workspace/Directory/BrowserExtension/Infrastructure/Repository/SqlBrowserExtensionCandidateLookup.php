<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Repository\BrowserExtensionCandidateLookupInterface;
use PDO;

/**
 * MariaDB implementation of candidate duplicate contact and company matching in Tier 3 (`crm`).
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Infrastructure\Repository
 */
final readonly class SqlBrowserExtensionCandidateLookup implements BrowserExtensionCandidateLookupInterface
{
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo,
        string $tablePrefix = AppTier::PREFIX_WORKSPACE,
    ) {
        $this->tablePrefix = $tablePrefix !== '' ? $tablePrefix : AppTier::PREFIX_WORKSPACE;
    }

    /** {@inheritdoc} */
    public function findCandidateContactDuplicates(array $emails, array $phones): array
    {
        $table = $this->resolveQuotedTable('mod_contacts_records');
        $cleanEmails = $this->sanitizeNonEmptyList($emails, 50);
        $cleanPhones = $this->sanitizeNonEmptyList($phones, 50);
        if ($table === null || $this->pdo === null || ($cleanEmails === [] && $cleanPhones === [])) {
            return [];
        }

        $clauses = [];
        $params = [':active' => SpecialAccess::AVAILABLE];
        if ($cleanEmails !== []) {
            $clauses[] = '`email` IN (' . $this->bindList($cleanEmails, 'em', $params) . ')';
        }
        if ($cleanPhones !== []) {
            $clauses[] = '`phone` IN (' . $this->bindList($cleanPhones, 'ph', $params) . ')';
        }

        $coSelect = (new \App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn())
            ->selectOrNull($this->pdo, trim($table, '`'), $table);
        $sql = "SELECT `id`, `first_name`, `last_name`, `email`, `phone`, `owner`, {$coSelect}, "
            . "`shared_with`, `special_access` FROM {$table} WHERE `special_access` = :active AND ("
            . implode(' OR ', $clauses) . ') LIMIT 100';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function findCandidateCompanies(array $taxIds, array $domains, array $names): array
    {
        $table = $this->resolveQuotedTable('mod_companies_records');
        $cleanTax = $this->sanitizeNonEmptyList($taxIds, 50);
        $cleanDomains = $this->sanitizeNonEmptyList($domains, 25);
        $cleanNames = $this->sanitizeNonEmptyList($names, 50);
        $allEmpty = $cleanTax === [] && $cleanDomains === [] && $cleanNames === [];
        if ($table === null || $this->pdo === null || $allEmpty) {
            return [];
        }

        $clauses = [];
        $params = [':active' => SpecialAccess::AVAILABLE];
        if ($cleanTax !== []) {
            $inTax = $this->bindList($cleanTax, 'tx', $params);
            $inTaxNorm = $this->bindList($cleanTax, 'txn', $params);
            $expr = "REPLACE(REPLACE(`tax_identifier`, '-', ''), ' ', '')";
            $clauses[] = "(`tax_identifier` IN ({$inTax}) OR {$expr} IN ({$inTaxNorm}))";
        }
        if ($cleanNames !== []) {
            $clauses[] = '`name` IN (' . $this->bindList($cleanNames, 'nm', $params) . ')';
        }
        foreach ($cleanDomains as $idx => $dom) {
            $keyEm = ":domEm{$idx}";
            $keyWeb = ":domWeb{$idx}";
            $escaped = SqlParameterSanitizer::escapeLikeWildcards($dom);
            $params[$keyEm] = '%@' . $escaped;
            $params[$keyWeb] = '%' . $escaped . '%';
            $clauses[] = "(`email` LIKE {$keyEm} OR `website` LIKE {$keyWeb})";
        }

        $coSelect = (new \App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn())
            ->selectOrNull($this->pdo, trim($table, '`'), $table);
        $sql = "SELECT `id`, `name`, `tax_identifier`, `email`, `website`, `owner`, {$coSelect}, "
            . "`shared_with`, `special_access` FROM {$table} WHERE `special_access` = :active AND ("
            . implode(' OR ', $clauses) . ') LIMIT 100';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<string>         $values
     * @param array<string, mixed> $params
     */
    private function bindList(array $values, string $prefix, array &$params): string
    {
        $placeholders = [];
        foreach ($values as $idx => $val) {
            $key = ":{$prefix}{$idx}";
            $placeholders[] = $key;
            $params[$key] = $val;
        }

        return implode(', ', $placeholders);
    }

    /**
     * @param list<string> $items
     * @return list<string>
     */
    private function sanitizeNonEmptyList(array $items, int $limit): array
    {
        $clean = [];
        foreach ($items as $item) {
            $val = strtolower(trim($item));
            if ($val !== '' && !in_array($val, $clean, true)) {
                $clean[] = $val;
                if (count($clean) >= $limit) {
                    break;
                }
            }
        }

        return $clean;
    }

    private function resolveQuotedTable(string $suffix): ?string
    {
        if ($this->pdo === null) {
            return null;
        }
        $rawTable = $this->tablePrefix . $suffix;
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable) === []) {
            return null;
        }

        return SqlIdentifierValidator::quote($rawTable);
    }
}
