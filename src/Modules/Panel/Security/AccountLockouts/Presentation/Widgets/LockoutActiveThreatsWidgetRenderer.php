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
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use App\Modules\Panel\Security\AccountLockouts\Domain\Repository\AccountLockoutStatisticsRepositoryInterface;

/**
 * Renders live active lockouts queue with instant Unlock button and top aggressive IPs (`12x5`).
 */
final readonly class LockoutActiveThreatsWidgetRenderer extends AbstractLockoutMonitoringWidgetRenderer
{
    public const string WIDGET_NAME = 'lockout_active_threats_list';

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
            'label'             => 'Active Lockouts & Top Blocked IPs',
            'category'          => 'security',
            'target_tier'       => 'all',
            'source_module'     => 'account_lockouts',
            'handler_class'     => self::class,
            'default_w'         => 12,
            'default_h'         => 5,
            'min_w'             => 6,
            'max_w'             => 12,
            'min_h'             => 4,
            'max_h'             => 12,
            'is_resizable'      => 1,
            'is_movable'        => 1,
            'is_active'         => 1,
            'is_system'         => 1,
            'description'       => 'Live active lockouts queue with instant unlock and top aggressive source IPs',
            'default_params'    => [
                'limit' => 10,
            ],
            'default_placement' => [
                'module_name' => 'account_lockouts',
                'width'       => 12,
                'height'      => 5,
                'pos_x'       => 0,
                'pos_y'       => 8,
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
        $limit = max(1, min(25, (int) ($relation->widgetParams['limit'] ?? 10)));
        $overview = $this->resolveScopedStats($request, $context)->getActiveThreatsOverview($limit, 86400);
        $activeTier = $this->resolveActiveTier($request, $context);
        $canUnlock = $this->permissionGuard !== null && (
            $this->permissionGuard->canAction($context, 'unlock_lockout', 'account_lockouts')
            || $this->permissionGuard->canAction($context, 'edit', 'account_lockouts')
            || $this->permissionGuard->canAction($context, 'unlock', 'security_lockouts')
        );

        return $this->twig->render('security/widgets/lockout_active_threats_tile.twig', [
            'relation'        => $relation,
            'active_lockouts' => $overview['active_lockouts'],
            'top_ips'         => $overview['top_ips'],
            'can_unlock'      => $canUnlock,
            'tier'            => $activeTier->value,
        ]);
    }
}
