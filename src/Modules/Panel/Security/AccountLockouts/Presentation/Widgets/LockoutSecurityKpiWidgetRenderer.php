<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Presentation\Widgets;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Modules\Panel\Security\AccountLockouts\Domain\Repository\AccountLockoutStatisticsRepositoryInterface;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Renders top-row KPI cards and active adaptive lockout policy summary (`12x3`).
 */
final readonly class LockoutSecurityKpiWidgetRenderer extends AbstractLockoutMonitoringWidgetRenderer
{
    public const string WIDGET_NAME = 'lockout_security_kpi_summary';

    public function __construct(
        AccountLockoutStatisticsRepositoryInterface|PDO $repository,
        TwigEnvironment $twig,
        ?SettingsRepositoryInterface $settingsRepository = null,
        ?string $tablePrefix = null,
        ?PermissionGuard $permissionGuard = null
    ) {
        parent::__construct($repository, $twig, $settingsRepository, $tablePrefix, $permissionGuard);
    }

    /** {@inheritdoc} */
    public static function getWidgetDefinition(): array
    {
        return [
            'name'              => self::WIDGET_NAME,
            'label'             => 'Lockout KPI & Adaptive Policy',
            'category'          => 'security',
            'target_tier'       => 'all',
            'source_module'     => 'account_lockouts',
            'handler_class'     => self::class,
            'default_w'         => 12,
            'default_h'         => 3,
            'min_w'             => 6,
            'max_w'             => 12,
            'min_h'             => 2,
            'max_h'             => 6,
            'is_resizable'      => 1,
            'is_movable'        => 1,
            'is_active'         => 1,
            'is_system'         => 1,
            'description'       => 'Real-time lockout KPI counters and active adaptive protection thresholds',
            'default_placement' => [
                'module_name' => 'account_lockouts',
                'width'       => 12,
                'height'      => 3,
                'pos_x'       => 0,
                'pos_y'       => 0,
            ],
        ];
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === self::WIDGET_NAME || $widget->handlerClass === self::class;
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context
    ): string {
        if (!$this->canViewLockoutModule($context)) {
            return '';
        }
        $settings = $this->resolveScopedSettings($request, $context);
        $enabledRaw = $settings?->get('auth_lockout_enabled', '1') ?? '1';
        $selfUnlockRaw = $settings?->get('auth_lockout_allow_self_unlock', '1') ?? '1';
        $windowSeconds = $settings?->getInt('auth_lockout_window_seconds', 900) ?? 900;
        $durationSeconds = $settings?->getInt('auth_lockout_duration_seconds', 1800) ?? 1800;
        $maxAttempts = $settings?->getInt('auth_lockout_max_attempts', 10) ?? 10;
        $ipThreshold = $settings?->getInt('auth_lockout_ip_threshold', 25) ?? 25;

        $stats = $this->resolveScopedStats($request, $context)->getKpiSummary($windowSeconds, $ipThreshold);
        $activeTier = $this->resolveActiveTier($request, $context);

        return $this->twig->render('security/widgets/lockout_kpi_summary_tile.twig', [
            'relation' => $relation,
            'kpi'      => $stats,
            'tier'     => $activeTier->value,
            'policy'   => [
                'enabled'          => $enabledRaw === '1' || strtolower($enabledRaw) === 'true',
                'self_unlock'      => $selfUnlockRaw === '1' || strtolower($selfUnlockRaw) === 'true',
                'max_attempts'     => $maxAttempts,
                'window_minutes'   => max(1, (int) round($windowSeconds / 60)),
                'duration_minutes' => max(1, (int) round($durationSeconds / 60)),
                'ip_threshold'     => $ipThreshold,
            ],
        ]);
    }
}
