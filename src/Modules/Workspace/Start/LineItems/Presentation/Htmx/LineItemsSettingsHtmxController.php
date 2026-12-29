<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\LineItems\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\LineItemsApplicationService;
use App\Core\Engine\Domain\Model\PermissionContext;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * HTMX controller for interactive inventory fields management partials and modals.
 */
final readonly class LineItemsSettingsHtmxController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';

    public function __construct(
        private LineItemsApplicationService $inventoryService,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /** Renders inventory fields table partial (GET /htmx/line-item-fields/{moduleId:\d+}/table). */
    public function table(ServerRequestInterface $request, int $moduleId): ResponseInterface
    {
        $denied = $this->requireModuleBuilderCapability($request);
        if ($denied !== null) {
            return $denied;
        }

        $module = $this->inventoryService->findModuleById($moduleId);
        $fields = $this->inventoryService->getLineItemFields($moduleId);

        return $this->htmlResponse($this->twig->render('line_items/partials/fields_table.twig', [
            'module' => $module,
            'fields' => $fields,
        ]));
    }

    /** Renders add/edit inventory field modal (GET /htmx/line-item-fields/{moduleId:\d+}/modal). */
    public function modal(ServerRequestInterface $request, int $moduleId): ResponseInterface
    {
        $denied = $this->requireModuleBuilderCapability($request);
        if ($denied !== null) {
            return $denied;
        }

        $module = $this->inventoryService->findModuleById($moduleId);

        return $this->htmlResponse($this->twig->render('line_items/partials/field_modal.twig', [
            'module' => $module,
        ]));
    }

    /** Saves new inventory field via HTMX form submission (POST /htmx/line-item-fields/{moduleId:\d+}/save). */
    public function save(ServerRequestInterface $request, int $moduleId): ResponseInterface
    {
        $denied = $this->requireModuleBuilderCapability($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }

        $body = RequestValidationService::extractBody($request);

        try {
            $fieldKey = trim((string) ($body['field_key'] ?? ''));
            $label = trim((string) ($body['label'] ?? ''));
            $uitypeId = (int) ($body['uitype_id'] ?? 1);
            $isMandatory = !empty($body['is_mandatory']) ? 1 : 0;
            $sortOrder = (int) ($body['sort_order'] ?? 50);

            $this->inventoryService->addLineItemField($moduleId, [
                'field_key'    => $fieldKey,
                'label'        => $label,
                'uitype_id'    => $uitypeId,
                'is_mandatory' => $isMandatory,
                'sort_order'   => $sortOrder,
                'is_system'    => 0,
                'status'       => 'active',
            ], $ctx);

            return $this->table($request, $moduleId);
        } catch (Exception $e) {
            error_log('[LineItemsSettingsHtmxController] Save field failed: ' . $e->getMessage());
            $alert = "<div class='alert alert-danger mb-3'>Invalid inventory field definition.</div>";

            return $this->htmlResponse($alert, 400);
        }
    }

    /** Toggles field active/inactive status (POST /htmx/line-item-fields/{moduleId:\d+}/toggle/{fieldId:\d+}). */
    public function toggle(ServerRequestInterface $request, int $moduleId, int $fieldId): ResponseInterface
    {
        $denied = $this->requireModuleBuilderCapability($request);
        if ($denied !== null) {
            return $denied;
        }

        $fields = $this->inventoryService->getLineItemFields($moduleId);
        foreach ($fields as $field) {
            if ((int) ($field['id'] ?? 0) === $fieldId) {
                $newStatus = (($field['status'] ?? '') === 'active') ? 'inactive' : 'active';
                $this->inventoryService->updateLineItemField($fieldId, ['status' => $newStatus]);
                break;
            }
        }

        return $this->table($request, $moduleId);
    }

    /** Deletes user-defined inventory field (DELETE /htmx/line-item-fields/{moduleId:\d+}/delete/{fieldId:\d+}). */
    public function delete(ServerRequestInterface $request, int $moduleId, int $fieldId): ResponseInterface
    {
        $denied = $this->requireModuleBuilderCapability($request);
        if ($denied !== null) {
            return $denied;
        }

        $fields = $this->inventoryService->getLineItemFields($moduleId);
        foreach ($fields as $field) {
            if ((int) ($field['id'] ?? 0) === $fieldId && (int) ($field['is_system'] ?? 0) === 0) {
                $this->inventoryService->deleteLineItemField($fieldId);
                break;
            }
        }

        return $this->table($request, $moduleId);
    }

    private function requireModuleBuilderCapability(
        ServerRequestInterface $request,
        ?PermissionContext &$resolvedContext = null
    ): ?ResponseInterface {
        $attr = $request->getAttribute(PermissionContext::class);
        $resolvedContext = $attr instanceof PermissionContext
            ? $attr
            : $this->contextFactory?->createFromRequest($request);

        if ($resolvedContext === null || !$resolvedContext->isAuthenticated()) {
            return $this->htmlResponse(
                "<div class='alert alert-danger mb-3'>Authentication required.</div>",
                401
            );
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canTool($resolvedContext, 'module_builder')) {
            return $this->htmlResponse(
                "<div class='alert alert-danger mb-3'>Forbidden: module_builder tool capability required.</div>",
                403
            );
        }

        return null;
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
