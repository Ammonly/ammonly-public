<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative bootstrap SLA business-hour schedule windows, risk thresholds, and public holiday calendars.
 *
 * Runtime overrides live in `#8 settings_parameters` (`sla.default_schedule`, `sla.default_holiday_country`,
 * `sla_at_risk_threshold_seconds`, `sla.schedules_json`, `sla.holidays_json`).
 *
 * @return array<string, mixed>
 */
return [
    'default_schedule'              => 'business_8_16',
    'default_holiday_country'       => 'PL',
    'sla_at_risk_threshold_seconds' => 3600,
    'max_scan_days'                 => 366,
    'schedules'               => [
        'business_8_16' => [
            'start_hour'   => 8,
            'end_hour'     => 16,
            'working_days' => [1, 2, 3, 4, 5],
            'is_24_7'      => false,
        ],
        'business_8_20' => [
            'start_hour'   => 8,
            'end_hour'     => 20,
            'working_days' => [1, 2, 3, 4, 5],
            'is_24_7'      => false,
        ],
        'weekends'      => [
            'start_hour'   => 8,
            'end_hour'     => 20,
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'is_24_7'      => false,
        ],
        '24_7'          => [
            'start_hour'   => 0,
            'end_hour'     => 24,
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'is_24_7'      => true,
        ],
    ],
    'holiday_calendars'       => [
        'COMMON' => [
            'fixed' => [
                '01-01' => "New Year's Day",
                '05-01' => 'Labour Day',
                '12-25' => 'Christmas Day',
                '12-26' => 'Second Day of Christmas',
            ],
            'easter_offsets' => [
                0 => 'Easter Sunday',
                1 => 'Easter Monday',
            ],
            'conditional_from_year' => [],
        ],
        'EU' => [
            'inherits' => 'COMMON',
            'fixed' => [],
            'easter_offsets' => [],
            'conditional_from_year' => [],
        ],
        'PL' => [
            'inherits' => 'COMMON',
            'fixed' => [
                '01-06' => 'Epiphany',
                '05-03' => 'Constitution Day',
                '08-15' => 'Assumption of Mary',
                '11-01' => "All Saints' Day",
                '11-11' => 'Independence Day',
            ],
            'easter_offsets' => [
                49 => 'Pentecost Sunday',
                60 => 'Corpus Christi',
            ],
            'conditional_from_year' => [
                ['from_year' => 2025, 'mm_dd' => '12-24', 'name' => 'Christmas Eve'],
            ],
        ],
    ],
];
