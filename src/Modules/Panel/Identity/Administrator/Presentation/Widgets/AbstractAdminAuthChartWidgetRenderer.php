<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Presentation\Widgets;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Grid\Widget\Application\Service\UserColorPalette;
use App\Core\Grid\Widget\DeclarativeWidgetInterface;
use App\Modules\Panel\Identity\Administrator\Domain\Repository\AdminAuthStatisticsRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Base widget renderer for administrator authentication chart widgets.
 *
 * @package App\Modules\Panel\Identity\Administrator\Presentation\Widgets
 */
abstract readonly class AbstractAdminAuthChartWidgetRenderer implements DeclarativeWidgetInterface
{
    protected const string DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        protected AdminAuthStatisticsRepositoryInterface $repository,
        protected TwigEnvironment $twig,
        protected ?PermissionGuard $guard = null
    ) {
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context
    ): string {
        if ($this->guard === null || !$this->guard->canView($context, 'logs_auth', 'logs_auth')) {
            return '';
        }

        $queryParams = $request->getQueryParams();
        $range = (string) ($queryParams['range'] ?? $relation->widgetParams['date_range'] ?? '30d');
        $chartType = (string) ($queryParams['chart_type']
            ?? $relation->widgetParams['chart_type']
            ?? $this->getDefaultChartType());
        $labelMode = (string) ($queryParams['label_mode'] ?? $relation->widgetParams['label_mode'] ?? 'full');

        $params = array_merge($relation->widgetParams, ['label_mode' => $labelMode]);
        $chartData = $this->computeData($params, $range);

        return $this->twig->render('engine/partials/widget_chart_tile.twig', [
            'relation'           => $relation,
            'chart_data'         => $chartData,
            'chart_type'         => $chartType,
            'icon_class'         => $this->getIconClass(),
            'active_range'       => $range,
            'active_range_label' => self::resolveRangeLabel($range),
            'active_label_mode'  => $labelMode,
        ]);
    }

    /**
     * Computes chart dataset payload with administrator color mapping.
     *
     * @param array<string, mixed> $params
     * @param string|null          $range
     * @return array{
     *     labels: list<string>,
     *     full_labels: list<string>,
     *     avatars: list<string|null>,
     *     initials: list<string>,
     *     label_mode: string,
     *     datasets: list<array<string, mixed>>
     * }
     */
    public function computeData(array $params = [], ?string $range = '30d'): array
    {
        $activeRange = $range !== null && $range !== '' ? $range : (string) ($params['date_range'] ?? '30d');
        $labelMode = (string) ($params['label_mode'] ?? 'full');
        $cutoff = self::resolveCutoffDate($activeRange);

        $rows = $this->fetchRows($cutoff, 20);

        return $this->formatPayload($rows, $labelMode);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param string                     $labelMode
     * @return array{
     *     labels: list<string>,
     *     full_labels: list<string>,
     *     avatars: list<string|null>,
     *     initials: list<string>,
     *     label_mode: string,
     *     datasets: list<array<string, mixed>>
     * }
     */
    protected function formatPayload(array $rows, string $labelMode = 'full'): array
    {
        $labels = [];
        $fullLabels = [];
        $avatars = [];
        $initials = [];
        $data = [];
        $backgroundColors = [];
        $drilldowns = [];

        foreach ($rows as $index => $row) {
            $id = (int) $row['id'];
            $username = (string) $row['username'];
            $firstName = (string) ($row['first_name'] ?? '');
            $lastName = (string) ($row['last_name'] ?? '');
            $fullName = trim($firstName . ' ' . $lastName);
            $displayName = $fullName !== '' ? "{$fullName} ({$username})" : $username;
            $userInitials = !empty($row['initials'])
                ? (string) $row['initials']
                : self::fallbackInitials($firstName, $lastName, $username);
            $avatarUrl = !empty($row['avatar_url']) ? (string) $row['avatar_url'] : null;

            $fullLabels[] = $displayName;
            $avatars[] = $avatarUrl;
            $initials[] = $userInitials;

            $labels[] = match ($labelMode) {
                'initials' => $userInitials,
                default    => $displayName,
            };

            $data[] = (int) $row['cnt'];
            $backgroundColors[] = UserColorPalette::resolveHex((string) ($row['color'] ?? ''), $index);
            $drilldowns[] = [
                'url'   => $this->getDrilldownUrlForRow($id, $username),
                'label' => $this->getDrilldownLabelPrefix() . ': ' . $displayName,
            ];
        }

        return [
            'labels'      => $labels,
            'full_labels' => $fullLabels,
            'avatars'     => $avatars,
            'initials'    => $initials,
            'label_mode'  => $labelMode,
            'datasets'    => [
                [
                    'label'           => $this->getDatasetLabel(),
                    'data'            => $data,
                    'backgroundColor' => $backgroundColors,
                    'drilldown'       => $drilldowns,
                ],
            ],
        ];
    }

    /**
     * Computes fallback initials if initials field is unset in user record.
     */
    public static function fallbackInitials(string $firstName, string $lastName, string $username): string
    {
        return UserColorPalette::fallbackInitials($firstName, $lastName, $username);
    }

    /**
     * Resolves date boundary cutoff string based on selected range token.
     */
    public static function resolveCutoffDate(string $range): ?string
    {
        return match ($range) {
            '7d'    => date(self::DATE_FORMAT, strtotime('-7 days')),
            '14d'   => date(self::DATE_FORMAT, strtotime('-14 days')),
            '60d'   => date(self::DATE_FORMAT, strtotime('-60 days')),
            '90d'   => date(self::DATE_FORMAT, strtotime('-90 days')),
            '180d'  => date(self::DATE_FORMAT, strtotime('-180 days')),
            '365d'  => date(self::DATE_FORMAT, strtotime('-365 days')),
            'all'   => null,
            default => date(self::DATE_FORMAT, strtotime('-30 days')),
        };
    }

    /**
     * Resolves human-readable label for range token.
     */
    public static function resolveRangeLabel(string $range): string
    {
        return match ($range) {
            '7d'    => '7 days',
            '14d'   => '14 days',
            '60d'   => '60 days',
            '90d'   => '90 days',
            '180d'  => '180 days',
            '365d'  => '1 year',
            'all'   => 'All',
            default => '30 days',
        };
    }

    /**
     * Fetches rows from the repository for the given cutoff and limit.
     *
     * @return list<array<string, mixed>>
     */
    abstract protected function fetchRows(?string $cutoff, int $limit): array;

    abstract protected function getDatasetLabel(): string;

    abstract protected function getDrilldownUrl(int $userId): string;

    /**
     * Resolves drilldown URL for an aggregated row, supporting unmatched/unknown login identifiers (`userId === 0`).
     */
    protected function getDrilldownUrlForRow(int $userId, string $username): string
    {
        return $this->getDrilldownUrl($userId);
    }

    protected function getDrilldownLabelPrefix(): string
    {
        return $this->getDatasetLabel();
    }

    abstract protected function getDefaultChartType(): string;

    abstract protected function getIconClass(): string;
}
