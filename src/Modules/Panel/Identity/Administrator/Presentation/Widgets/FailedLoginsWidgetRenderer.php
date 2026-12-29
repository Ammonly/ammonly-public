<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Presentation\Widgets;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\WidgetMetadata;

/**
 * Renders vertical bar chart displaying failed login attempts per administrator.
 *
 * @package App\Modules\Panel\Identity\Administrator\Presentation\Widgets
 */
final readonly class FailedLoginsWidgetRenderer extends AbstractAdminAuthChartWidgetRenderer
{
    public const string WIDGET_NAME = 'admin_failed_logins_chart';

    /** {@inheritdoc} */
    public static function getWidgetDefinition(): array
    {
        return [
            'name'             => self::WIDGET_NAME,
            'label'            => 'Failed Administrator Logins',
            'category'         => 'chart',
            'target_tier'      => 'panel',
            'allowed_profiles' => ['panel'],
            'target_placement' => 'catalog_only',
            'handler_class'    => self::class,
            'default_w'        => 6,
            'default_h'        => 5,
            'min_w'            => 3,
            'max_w'            => 12,
            'min_h'            => 3,
            'max_h'            => 12,
            'is_resizable'     => 1,
            'is_movable'       => 1,
            'is_active'        => 1,
            'is_system'        => 1,
            'description'      => 'Bar chart of failed login attempts broken down by administrator.',
            'default_params'   => [
                'chart_type'    => 'bar',
                'date_range'    => '30d',
                'source_module' => 'logs_auth',
            ],
        ];
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === self::WIDGET_NAME
            || $widget->handlerClass === self::class
            || $widget->handlerClass === 'App\\Modules\\Panel\\Identity\\Administrator\\Widgets\\'
                . 'FailedLoginsWidgetRenderer';
    }

    protected function fetchRows(?string $cutoff, int $limit): array
    {
        return $this->repository->getFailedLoginsSummary($cutoff, $limit);
    }

    protected function getDatasetLabel(): string
    {
        return 'Failed Logins';
    }

    protected function getDrilldownUrl(int $userId): string
    {
        return "/panel/logs/auth?filter[user_id]={$userId}&filter[status]=0";
    }

    protected function getDrilldownUrlForRow(int $userId, string $username): string
    {
        if ($userId <= 0) {
            return '/panel/logs/auth?filter[login_identifier]=' . rawurlencode($username) . '&filter[status]=0';
        }

        return $this->getDrilldownUrl($userId);
    }


    protected function getDefaultChartType(): string
    {
        return 'bar';
    }

    protected function getIconClass(): string
    {
        return 'bi bi-shield-x text-danger';
    }
}
