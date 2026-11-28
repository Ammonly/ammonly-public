<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Provides UI grouping metadata (label, description, icon, badge color, sort order) for parameter categories.
 *
 * @package App\Core\Settings\Domain\Service
 */
final readonly class SettingCategoryCatalog
{
    /** @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: int}> */
    private const array CATEGORY_META = [
        'general' => [
            'General',
            'Core application identity, localization, currency, and pagination defaults.',
            'bi bi-sliders2',
            'primary',
            10,
        ],
        'appearance' => [
            'Appearance & UI',
            'Default visual themes and form section layout preferences.',
            'bi bi-palette',
            'purple',
            20,
        ],
        'auth' => [
            'Authentication & Lockout',
            'Login rate limits, MFA thresholds, and adaptive Fail2Ban account lockout.',
            'bi bi-shield-lock',
            'danger',
            30,
        ],
        'session' => [
            'Session Management',
            'User session inactivity timeout and lifecycle expiration policies.',
            'bi bi-person-check',
            'azure',
            40,
        ],
        'engine' => [
            'Engine & CRUD',
            'Metadata engine runtime behavior and read-operation telemetry.',
            'bi bi-cpu',
            'indigo',
            50,
        ],
        'audit' => [
            'Audit & Retention',
            'Retention windows for CRUD history and security event logs.',
            'bi bi-journal-check',
            'teal',
            60,
        ],
        'cron' => [
            'Cron & Automation',
            'Execution timeouts and safety limits for background tasks.',
            'bi bi-clock-history',
            'warning',
            70,
        ],
        'ai_assistant' => [
            'AI Copilot & Limits',
            'Concurrency caps, circuit breaker, token/request quotas, context windows, and AI log retention.',
            'bi bi-stars',
            'purple',
            75,
        ],
        'mail' => [
            'Mail & Synchronization',
            'Background mailbox polling intervals and communication parameters.',
            'bi bi-envelope-check',
            'info',
            80,
        ],
        'debugging' => [
            'Debugging & Logs',
            'Log drivers, sandboxed log directories, preview limits, and SQL profiling.',
            'bi bi-bug',
            'secondary',
            90,
        ],
        'helpdesk' => [
            'Helpdesk & SLA',
            'Default ticket priorities, intake channels, and SLA alert triggers.',
            'bi bi-headset',
            'teal',
            100,
        ],
        'storefront' => [
            'Storefront & Merchant',
            'Company identity, tax numbers, support contacts, IBAN, and storefront locale.',
            'bi bi-shop',
            'orange',
            110,
        ],
        'shipping' => [
            'Shipping & Delivery',
            'Free delivery threshold and gross courier/parcel locker pricing.',
            'bi bi-truck',
            'success',
            120,
        ],
        'legal' => [
            'Legal & Compliance',
            'Checkout consent, cookie banner, GDPR retention periods, and legal CMS page slugs.',
            'bi bi-file-earmark-check',
            'primary',
            130,
        ],
    ];

    /**
     * Resolves display metadata for a parameter category slug.
     *
     * @return array{code: string, label: string, description: string, icon: string, color: string, order: int}
     */
    public static function describe(string $category): array
    {
        $code = strtolower(trim($category)) ?: 'general';
        [$label, $desc, $icon, $color, $order] = self::CATEGORY_META[$code] ?? [
            ucwords(str_replace(['_', '.', '-'], ' ', $code)),
            'System configuration parameters.',
            'bi bi-gear',
            'secondary',
            500,
        ];

        return [
            'code'        => $code,
            'label'       => $label,
            'description' => $desc,
            'icon'        => $icon,
            'color'       => $color,
            'order'       => $order,
        ];
    }
}
