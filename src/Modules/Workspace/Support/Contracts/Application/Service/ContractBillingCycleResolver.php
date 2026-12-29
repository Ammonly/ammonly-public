<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Contracts\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Resolves active billing cycle `[start, end]` timestamps for a service contract.
 *
 * @package App\Modules\Workspace\Support\Contracts\Application\Service
 */
final readonly class ContractBillingCycleResolver
{
    /**
     * Resolves active billing cycle `[start, end]` timestamps for a contract and reference date.
     *
     * @param array<string, mixed>|null $contract
     * @return array{0: string|null, 1: string|null}
     */
    public function resolve(?array $contract, ?string $referenceDate): array
    {
        if ($contract === null || $referenceDate === null || (int) ($contract['hours_rollover'] ?? 0) === 1) {
            return [null, null];
        }
        $ts = strtotime($referenceDate);
        if ($ts === false) {
            return [null, null];
        }

        $dt = (new DateTimeImmutable())->setTimestamp($ts);
        $frequency = strtolower(trim((string) ($contract['billing_frequency'] ?? 'monthly')));
        $year = (int) $dt->format('Y');
        $month = (int) $dt->format('n');

        return match ($frequency) {
            'quarterly', 'quarter'      => $this->buildQuarterCycle($year, $month),
            'semi_annual', 'half_yearly' => $this->buildSemiAnnualCycle($year, $month),
            'yearly', 'annual'          => [
                sprintf('%04d-01-01 00:00:00', $year),
                sprintf('%04d-12-31 23:59:59', $year),
            ],
            'one_time', 'contract'      => $this->buildFullContractCycle($contract),
            default                     => [
                $dt->modify('first day of this month')->format('Y-m-01 00:00:00'),
                $dt->modify('last day of this month')->format('Y-m-d 23:59:59'),
            ],
        };
    }

    /** @return array{0: string, 1: string} */
    private function buildQuarterCycle(int $year, int $month): array
    {
        $qStartMonth = ((int) floor(($month - 1) / 3) * 3) + 1;
        $qEndMonth = $qStartMonth + 2;
        $endDt = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $qEndMonth));

        return [
            sprintf('%04d-%02d-01 00:00:00', $year, $qStartMonth),
            $endDt->modify('last day of this month')->format('Y-m-d 23:59:59'),
        ];
    }

    /** @return array{0: string, 1: string} */
    private function buildSemiAnnualCycle(int $year, int $month): array
    {
        if ($month <= 6) {
            return [sprintf('%04d-01-01 00:00:00', $year), sprintf('%04d-06-30 23:59:59', $year)];
        }

        return [sprintf('%04d-07-01 00:00:00', $year), sprintf('%04d-12-31 23:59:59', $year)];
    }

    /**
     * @param array<string, mixed> $contract
     * @return array{0: string|null, 1: string|null}
     */
    private function buildFullContractCycle(array $contract): array
    {
        $start = trim((string) ($contract['start_date'] ?? ''));
        $end = trim((string) ($contract['end_date'] ?? ''));
        if ($start === '' || $end === '') {
            return [null, null];
        }

        return [$start . ' 00:00:00', $end . ' 23:59:59'];
    }
}
