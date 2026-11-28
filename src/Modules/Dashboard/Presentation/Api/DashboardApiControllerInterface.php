<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Contract for Dashboard REST API Controller.
 *
 * @package App\Modules\Dashboard\Presentation\Api
 */
interface DashboardApiControllerInterface
{
    /**
     * Returns catalog of available dashboard widgets with active status for current user.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @param PermissionContext      $context Security permission context.
     * @return ResponseInterface JSON API response.
     */
    public function actionWidgets(ServerRequestInterface $request, PermissionContext $context): ResponseInterface;

    /**
     * Toggles visibility of a dashboard widget for current user.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @param PermissionContext      $context Security permission context.
     * @return ResponseInterface JSON API response.
     */
    public function actionToggle(ServerRequestInterface $request, PermissionContext $context): ResponseInterface;

    /**
     * Returns list of current calendar events for widget.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @param PermissionContext      $context Security permission context.
     * @return ResponseInterface JSON API response.
     */
    public function actionCurrentEvents(
        ServerRequestInterface $request,
        PermissionContext      $context
    ): ResponseInterface;

    /**
     * Returns list of overdue calendar events for widget.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @param PermissionContext      $context Security permission context.
     * @return ResponseInterface JSON API response.
     */
    public function actionOverdueEvents(
        ServerRequestInterface $request,
        PermissionContext      $context
    ): ResponseInterface;

    /**
     * Returns details for a single calendar event.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @param int                    $id      Calendar record ID.
     * @param PermissionContext      $context Security permission context.
     * @return ResponseInterface JSON API response.
     */
    public function actionEventDetails(
        ServerRequestInterface $request,
        int                    $id,
        PermissionContext      $context
    ): ResponseInterface;

    /**
     * Performs a lifecycle action (complete, cancel, postpone) on a calendar event.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @param int                    $id      Calendar record ID.
     * @param PermissionContext      $context Security permission context.
     * @return ResponseInterface JSON API response.
     */
    public function actionEventAction(
        ServerRequestInterface $request,
        int                    $id,
        PermissionContext      $context
    ): ResponseInterface;
}
