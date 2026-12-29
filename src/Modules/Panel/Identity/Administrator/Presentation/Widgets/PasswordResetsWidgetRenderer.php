<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Presentation\Widgets;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\WidgetMetadata;

/**
 * Renders horizontal bar chart displaying password reset requests per administrator.
 *
 * @package App\Modules\Panel\Identity\Administrator\Presentation\Widgets
 */
final readonly class PasswordResetsWidgetRenderer extends AbstractAdminAuthChartWidgetRenderer
{
    public const string WIDGET_NAME = 'admin_password_resets_chart';

    /** {@inheritdoc} */
    public static function getWidgetDefinition(): array
    {
        return [
            'name'             => self::WIDGET_NAME,
            'label'            => 'Administrator Password Resets',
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
            'description'      => 'Horizontal bar chart of password reset requests broken down by administrator.',
            'default_params'   => [
                'chart_type'    => 'horizontal_bar',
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
                . 'PasswordResetsWidgetRenderer';
    }

    protected function fetchRows(?string $cutoff, int $limit): array
    {
        return $this->repository->getPasswordResetsSummary($cutoff, $limit);
    }

    protected function getDatasetLabel(): string
    {
        return 'Password Resets';
    }

    protected function getDrilldownUrl(int $userId): string
    {
        return "/panel/security/password-resets?filter[user_id]={$userId}";
    }


    protected function getDefaultChartType(): string
    {
        return 'horizontal_bar';
    }

    protected function getIconClass(): string
    {
        return 'bi bi-key text-warning';
    }
}
