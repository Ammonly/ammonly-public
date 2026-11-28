<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Application\Service\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Dashboard\Application\Service\Query\CalendarEventQueryBuilder;
use App\Modules\Dashboard\Infrastructure\Repository\SqlDashboardCalendarRepository;
use App\Modules\Dashboard\Infrastructure\Repository\SqlDashboardWidgetCatalogRepository;
use DateTimeImmutable;
use Exception;
use PDO;

/**
 * Enterprise Calendar Widget Data Loader resolving statuses from `#19 calendar_status`
 * (`SqlPicklistSemanticsRepository`) and entity links via `SqlModuleCatalogReader`.
 *
 * @package App\Modules\Dashboard\Application\Service\Widget
 */
final readonly class CalendarWidgetDataLoader
{
    private string $tablePrefix;
    private CalendarEventQueryBuilder $queryBuilder;
    private SqlDashboardCalendarRepository $calendarRepository;
    private SqlDashboardWidgetCatalogRepository $catalogRepository;

    public function __construct(
        ?string $tablePrefix = null,
        ?CalendarEventQueryBuilder $queryBuilder = null,
        ?SqlDashboardCalendarRepository $calendarRepository = null,
        ?SqlDashboardWidgetCatalogRepository $catalogRepository = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix);
        $this->queryBuilder = $queryBuilder ?? new CalendarEventQueryBuilder($this->tablePrefix);
        $this->calendarRepository = $calendarRepository
            ?? new SqlDashboardCalendarRepository($this->tablePrefix, $this->queryBuilder);
        $this->catalogRepository = $catalogRepository
            ?? new SqlDashboardWidgetCatalogRepository($this->tablePrefix);
    }

    /** @return array<int, array<string, mixed>> */
    public function getCurrentCalendarEvents(PDO $pdo, int $userId, int $limit = 5): array
    {
        $rows = $this->calendarRepository->fetchCurrentEvents($pdo, $userId, $limit);

        return $this->mapCalendarRows($pdo, $rows, false);
    }

    public function getCurrentCalendarEventsCount(PDO $pdo, int $userId): int
    {
        return $this->calendarRepository->countCurrentEvents($pdo, $userId);
    }

    /** @return array<int, array<string, mixed>> */
    public function getOverdueCalendarEvents(PDO $pdo, int $userId, int $limit = 5): array
    {
        $rows = $this->calendarRepository->fetchOverdueEvents($pdo, $userId, $limit);

        return $this->mapCalendarRows($pdo, $rows, true);
    }

    public function getOverdueCalendarEventsCount(PDO $pdo, int $userId): int
    {
        return $this->calendarRepository->countOverdueEvents($pdo, $userId);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function mapCalendarRows(PDO $pdo, array $rows, bool $isOverdue): array
    {
        if ($rows === []) {
            return [];
        }

        $routes = [
            'companies'     => $this->catalogRepository->resolveModuleBaseRoute($pdo, 'companies'),
            'projects'      => $this->catalogRepository->resolveModuleBaseRoute($pdo, 'projects'),
            'contracts'     => $this->catalogRepository->resolveModuleBaseRoute($pdo, 'contracts'),
            'tickets'       => $this->catalogRepository->resolveModuleBaseRoute($pdo, 'tickets'),
            'project_tasks' => $this->catalogRepository->resolveModuleBaseRoute($pdo, 'project_tasks'),
        ];

        return array_map(fn(array $row): array => $this->mapSingleCalendarRow($row, $isOverdue, $routes), $rows);
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $routes
     * @return array<string, mixed>
     */
    private function mapSingleCalendarRow(array $row, bool $isOverdue, array $routes): array
    {
        $rawEnd = (string) ($row['end_date'] ?? '');
        $rawStart = (string) ($row['start_date'] ?? '');
        $displayDate = ($isOverdue && $rawEnd !== '') ? $rawEnd : $rawStart;

        if ($isOverdue) {
            $row['overdue_label'] = $this->formatOverdueInterval($rawEnd);
        }
        $row['simplified_date'] = $this->formatSimplifiedDate($displayDate);
        $row['process_name'] = trim((string) ($row['process_name'] ?? ''));
        $row['subprocess_name'] = trim((string) ($row['subprocess_name'] ?? ''));

        $companyId = (int) ($row['company_id'] ?? 0);
        $row['company_url'] = $companyId > 0 ? "{$routes['companies']}/{$companyId}" : null;
        $row['process_url'] = self::resolveFirstLinkedUrl($row, [
            'project_id'  => $routes['projects'],
            'contract_id' => $routes['contracts'],
        ]);
        $row['subprocess_url'] = self::resolveFirstLinkedUrl($row, [
            'ticket_id' => $routes['tickets'],
            'task_id'   => $routes['project_tasks'],
        ]);

        return $row;
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $fkToRoute
     */
    private static function resolveFirstLinkedUrl(array $row, array $fkToRoute): ?string
    {
        foreach ($fkToRoute as $fkCol => $baseRoute) {
            $id = (int) ($row[$fkCol] ?? 0);
            if ($id > 0) {
                return "{$baseRoute}/{$id}";
            }
        }

        return null;
    }

    public function tableExists(PDO $pdo, string $tableName): bool
    {
        return $this->queryBuilder->tableExists($pdo, $tableName);
    }

    public function formatOverdueInterval(string $endDate): string
    {
        if ($endDate === '') {
            return 'Past deadline';
        }

        try {
            $target = new DateTimeImmutable($endDate);
            $diff = (new DateTimeImmutable())->diff($target);

            $label = 'Expired just now';
            if ($diff->days > 0) {
                $label = sprintf('Expired %d %s ago', $diff->days, $diff->days === 1 ? 'day' : 'days');
            } elseif ($diff->h > 0) {
                $label = sprintf('Expired %d %s ago', $diff->h, $diff->h === 1 ? 'hour' : 'hours');
            }

            return $label;
        } catch (Exception) {
            return 'Past deadline';
        }
    }

    /** @return array{0: string, 1: string} */
    public function buildCalendarQueryParts(PDO $pdo): array
    {
        return $this->queryBuilder->buildCalendarQueryParts($pdo, false);
    }

    public function formatSimplifiedDate(string $datetime): string
    {
        if ($datetime === '') {
            return '';
        }

        try {
            $dt = new DateTimeImmutable($datetime);
            $today = (new DateTimeImmutable())->setTime(0, 0, 0);
            $dtDay = $dt->setTime(0, 0, 0);
            $diffDays = (int) $today->diff($dtDay)->format('%r%a');
            $time = $dt->format('H:i');

            return match ($diffDays) {
                0       => sprintf('Today, %s', $time),
                1       => sprintf('Tomorrow, %s', $time),
                -1      => sprintf('Yesterday, %s', $time),
                default => $this->formatStandardCalendarDate($dt, $today, $time),
            };
        } catch (Exception) {
            return substr($datetime, 0, 16);
        }
    }

    private function formatStandardCalendarDate(
        DateTimeImmutable $dt,
        DateTimeImmutable $today,
        string $time
    ): string {
        $monthName = $dt->format('M');
        $day = (int) $dt->format('j');
        if ($dt->format('Y') === $today->format('Y')) {
            return sprintf('%d %s, %s', $day, $monthName, $time);
        }

        return sprintf('%d %s %s, %s', $day, $monthName, $dt->format('Y'), $time);
    }
}
