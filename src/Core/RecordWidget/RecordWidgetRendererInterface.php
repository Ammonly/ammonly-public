<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Domain\Model\RecordWidgetMetadata;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Record Widget Renderer Contract.
 *
 * Provides rendering implementation for single-record detail/edit widgets
 * inside the 12-column responsive Gridstack canvas.
 *
 * @package App\Core\RecordWidget
 */
interface RecordWidgetRendererInterface
{
    /**
     * Determines whether this renderer supports the given record widget definition.
     *
     * @param RecordWidgetMetadata $widget Record widget metadata.
     * @return bool True if supported.
     */
    public function supports(RecordWidgetMetadata $widget): bool;

    /**
     * Renders the HTML content for this widget tile.
     *
     * @param RecordWidgetMetadata      $widget  Record widget definition.
     * @param array<string, mixed>      $record  Active record data payload.
     * @param ServerRequestInterface    $request Active PSR-7 HTTP request.
     * @param PermissionContext         $context Current user security context.
     * @return string Rendered HTML content.
     */
    public function render(
        RecordWidgetMetadata   $widget,
        array                  $record,
        ServerRequestInterface $request,
        PermissionContext      $context
    ): string;
}
