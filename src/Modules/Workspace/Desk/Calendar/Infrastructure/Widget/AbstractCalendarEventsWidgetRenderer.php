<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Infrastructure\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Grid\Widget\DeclarativeWidgetInterface;
use App\Core\Dashboard\Application\Service\DashboardWidgetsServiceInterface;
use Exception;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Base declarative widget renderer for calendar event listings on dashboards.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Infrastructure\Widget
 */
abstract readonly class AbstractCalendarEventsWidgetRenderer implements DeclarativeWidgetInterface
{
    private const string GENERIC_ERROR_MESSAGE = 'Unable to load calendar events. Please try again later.';

    public function __construct(
        protected DashboardWidgetsServiceInterface $widgetsService,
        protected TwigEnvironment $twig,
        protected ?LoggerInterface $logger = null
    ) {
    }

    /**
     * @inheritDoc
     */
    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context
    ): string {
        unset($request);
        try {
            $limit = isset($relation->widgetParams['limit']) && is_numeric($relation->widgetParams['limit'])
                ? max(1, (int) $relation->widgetParams['limit'])
                : 5;
            $events = $this->fetchEvents($context, $limit);
            $totalCount = $this->fetchEventsCount($context);

            return $this->twig->render($this->getTemplatePath(), [
                'relation'    => $relation,
                'events'      => $events,
                'total_count' => $totalCount,
                'limit'       => $limit,
            ]);
        } catch (Exception $e) {
            $logMessage = sprintf('[%s] %s', static::class, $e->getMessage());
            if ($this->logger !== null) {
                $this->logger->error($logMessage, ['exception' => $e]);
            } else {
                error_log($logMessage);
            }

            return sprintf(
                '<div class="alert alert-danger m-2" role="alert">%s: %s</div>',
                htmlspecialchars($this->getErrorMessagePrefix(), ENT_QUOTES, 'UTF-8'),
                self::GENERIC_ERROR_MESSAGE
            );
        }
    }

    /**
     * @param PermissionContext $context
     * @param int               $limit
     * @return list<array<string, mixed>>
     */
    abstract protected function fetchEvents(PermissionContext $context, int $limit): array;

    abstract protected function fetchEventsCount(PermissionContext $context): int;

    abstract protected function getTemplatePath(): string;

    abstract protected function getErrorMessagePrefix(): string;
}
