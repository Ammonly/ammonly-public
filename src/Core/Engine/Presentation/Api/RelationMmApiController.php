<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\RelationMmManager;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\Dto\LinkRelationMmRequestDto;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Relation M:M REST and HTMX API Controller.
 *
 * Handles Many-to-Many record association operations:
 * - Listing linked records in detail tabs
 * - Rendering modal picker of candidates to link
 * - Creating association links (link)
 * - Removing association links (unlink)
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class RelationMmApiController
{
    use ApiResponseTrait;

    private RequestValidationService $validationService;

    public function __construct(
        private RelationMmManager $relationManager,
        private TwigEnvironment   $twig,
        private Psr17Factory      $psr17,
        private ?PermissionGuard  $permissionGuard = null,
        ?RequestValidationService $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Lists linked records and renders the partial HTML tab table. */
    public function list(
        string $sourceModuleName,
        int    $sourceRecordId,
        string $targetModuleName,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $sourceMod = SqlIdentifierValidator::assertIdentifier($sourceModuleName);
        $targetMod = SqlIdentifierValidator::assertIdentifier($targetModuleName);

        if ($err = $this->guardRecordAccess($context, $sourceMod, $sourceRecordId, 'read')) {
            return $err;
        }
        $relation = $this->relationManager->resolveMmRelation($sourceMod, $targetMod);
        $data = $this->relationManager->fetchRelatedRecords($sourceMod, $sourceRecordId, $targetMod, $context);

        $params = array_merge($data, [
            'relation'           => $relation,
            'allowed_actions'    => $relation !== null ? $relation->allowedActions : ['create', 'select', 'refresh'],
            'source_module_name' => $sourceModuleName,
            'source_record_id'   => $sourceRecordId,
            'target_module_name' => $targetModuleName,
        ]);

        return $this->htmlResponse($this->twig->render('engine/partials/relation_mm_tab_content.twig', $params));
    }

    /** Renders the candidate picker modal content or table rows. */
    public function picker(
        ServerRequestInterface $request,
        string                 $sourceModuleName,
        int                    $sourceRecordId,
        string                 $targetModuleName,
        ?PermissionContext     $context = null,
    ): ResponseInterface {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $sourceMod = SqlIdentifierValidator::assertIdentifier($sourceModuleName);
        $targetMod = SqlIdentifierValidator::assertIdentifier($targetModuleName);

        if ($err = $this->guardRecordAccess($context, $sourceMod, $sourceRecordId, 'read')) {
            return $err;
        }

        $queryParams = $request->getQueryParams();
        $result = $this->relationManager->fetchAvailableRecordsToLink(
            $sourceMod,
            $sourceRecordId,
            $targetMod,
            [
                'page'           => isset($queryParams['page']) ? (int) $queryParams['page'] : 1,
                'per_page'       => isset($queryParams['limit']) ? (int) $queryParams['limit'] : 10,
                'sort_field'     => isset($queryParams['sort']) ? (string) $queryParams['sort'] : 'id',
                'sort_order'     => isset($queryParams['order']) ? (string) $queryParams['order'] : 'DESC',
                'column_filters' => $this->extractColumnFilters($queryParams),
                'general_query'  => isset($queryParams['q']) ? (string) $queryParams['q'] : '',
            ],
            $context
        );

        $isPartial = isset($queryParams['partial']) && (string) $queryParams['partial'] === '1';
        $template = $isPartial
            ? 'engine/partials/modal_relation_mm_picker_rows.twig'
            : 'engine/partials/modal_relation_mm_picker.twig';

        $html = $this->twig->render($template, array_merge($result, [
            'source_module_name' => $sourceModuleName,
            'source_record_id'   => $sourceRecordId,
            'target_module_name' => $targetModuleName,
        ]));

        return $this->htmlResponse($html);
    }

    /** Links a target record to the source record and returns updated tab HTML. */
    public function link(
        ServerRequestInterface $request,
        string                 $sourceModuleName,
        int                    $sourceRecordId,
        string                 $targetModuleName,
        ?PermissionContext     $context = null,
    ): ResponseInterface {
        $sourceMod = SqlIdentifierValidator::assertIdentifier($sourceModuleName);
        $targetMod = SqlIdentifierValidator::assertIdentifier($targetModuleName);
        if ($err = $this->guardRecordAccess($context, $sourceMod, $sourceRecordId, 'edit')) {
            return $err;
        }
        $valResult = $this->validationService->validateRequest($request, LinkRelationMmRequestDto::class);
        $dto = $valResult->getDto();
        $targetErr = (!$valResult->isValid() || !($dto instanceof LinkRelationMmRequestDto) || $dto->targetId <= 0)
            ? $this->jsonResponse(['error' => 'Missing target record ID.'], 422)
            : $this->guardRecordAccess($context, $targetMod, $dto->targetId, 'read');
        if ($targetErr !== null) {
            return $targetErr;
        }
        assert($dto instanceof LinkRelationMmRequestDto);
        $this->relationManager->linkRecords($sourceMod, $sourceRecordId, $targetMod, $dto->targetId, $context);

        return $this->list($sourceMod, $sourceRecordId, $targetMod, $context);
    }

    /** Unlinks a target record from the source record and returns updated tab HTML. */
    public function unlink(
        string $sourceModuleName,
        int    $sourceRecordId,
        string $targetModuleName,
        int    $targetRecordId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $sourceMod = SqlIdentifierValidator::assertIdentifier($sourceModuleName);
        $targetMod = SqlIdentifierValidator::assertIdentifier($targetModuleName);

        if ($err = $this->guardRecordAccess($context, $sourceMod, $sourceRecordId, 'edit')) {
            return $err;
        }
        if ($err = $this->guardRecordAccess($context, $targetMod, $targetRecordId, 'read')) {
            return $err;
        }

        $this->relationManager->unlinkRecords($sourceMod, $sourceRecordId, $targetMod, $targetRecordId, $context);

        return $this->list($sourceMod, $sourceRecordId, $targetMod, $context);
    }

    private function guardRecordAccess(
        ?PermissionContext $context,
        string $module,
        int $id,
        string $op
    ): ?ResponseInterface {
        if ($context === null || !$context->isAuthenticated()) {
            return $this->psr17->createResponse(401);
        }
        $permitted = false;
        if ($this->permissionGuard !== null && $this->isModuleTierPermitted($module, $context)) {
            $record = $this->permissionGuard->canView($context, $module)
                ? $this->relationManager->fetchRecordRow($module, $id)
                : null;
            if ($record !== null) {
                $record['module_name'] = $module;
                $permitted = $this->permissionGuard->canRecord($context, $record, $op);
            }
        }

        return $permitted ? null : $this->psr17->createResponse(403);
    }

    private function isModuleTierPermitted(string $module, PermissionContext $context): bool
    {
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($module, $context);
            return true;
        } catch (PermissionDeniedException) {
            return false;
        }
    }

    /**
     * Extracts column filters from query parameters.
     *
     * @param array<string, mixed> $queryParams
     * @return array<string, string>
     */
    private function extractColumnFilters(array $queryParams): array
    {
        $filters = [];
        $rawFilters = $queryParams['filter'] ?? ($queryParams['filters'] ?? []);
        if (is_array($rawFilters)) {
            foreach ($rawFilters as $key => $val) {
                $cleanKey = trim((string) $key);
                $cleanVal = trim((string) $val);
                if ($cleanKey !== '' && $cleanVal !== '') {
                    $filters[$cleanKey] = $cleanVal;
                }
            }
        }
        foreach ($queryParams as $key => $val) {
            if (str_starts_with((string) $key, 'filter_') && is_scalar($val)) {
                $field = substr((string) $key, 7);
                $cleanVal = trim((string) $val);
                if ($field !== '' && $cleanVal !== '') {
                    $filters[$field] = $cleanVal;
                }
            }
        }

        return $filters;
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->psr17->createResponse($status)->withHeader('Content-Type', 'text/html; charset=UTF-8');
        $response->getBody()->write($html);

        return $response;
    }

    /** @param array<string, mixed> $payload */
    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        return $this->buildJsonResponse($this->psr17, $payload, $status);
    }
}
