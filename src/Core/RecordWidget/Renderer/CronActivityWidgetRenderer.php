<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Renderer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Cron\Application\Service\CronActivityQueryService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Domain\Model\RecordWidgetMetadata;
use App\Core\RecordWidget\RecordWidgetRendererInterface;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Single-Record Widget Renderer for CRON Task Execution Activity and Performance Chart.
 *
 * @package App\Core\RecordWidget\Renderer
 */
final readonly class CronActivityWidgetRenderer implements RecordWidgetRendererInterface
{
    public const string WIDGET_NAME = 'record_cron_activity';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        private TwigEnvironment $twig,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /** {@inheritdoc} */
    public function supports(RecordWidgetMetadata $widget): bool
    {
        return $widget->name === self::WIDGET_NAME
            || $widget->handlerClass === self::class
            || $widget->handlerClass === 'App\\Core\\RecordWidget\\Renderer\\CronActivityWidgetRenderer';
    }

    /** {@inheritdoc} */
    public function render(
        RecordWidgetMetadata   $widget,
        array                  $record,
        ServerRequestInterface $request,
        PermissionContext      $context
    ): string {
        $queryParams = $request->getQueryParams();
        $range = (string) ($queryParams['range'] ?? $widget->defaultParams['date_range'] ?? '24h');
        $chartType = (string) ($queryParams['chart_type'] ?? $widget->defaultParams['chart_type'] ?? 'bar');

        $jobId = (int) ($record['id'] ?? 0);
        $service = new CronActivityQueryService($this->pdo, $this->tablePrefix);
        $cronData = $jobId > 0 ? $service->getActivityPayload($jobId, $range, $chartType) : [];

        return $this->twig->render('engine/partials/widget_cron_activity_tile.twig', [
            'widget'     => $widget,
            'record'     => $record,
            'record_id'  => $jobId,
            'cron_data'  => $cronData,
            'chart_type' => $chartType,
            'range'      => $range,
        ]);
    }
}
