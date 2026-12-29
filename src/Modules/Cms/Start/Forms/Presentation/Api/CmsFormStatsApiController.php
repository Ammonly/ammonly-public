<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Cms\Domain\Model\CmsFormSchemaDefinition;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller exposing zero-PII CMS Form conversion statistics for Form Studio (`cms_pages`, `pages`).
 *
 * Endpoint:
 * - `GET /api/v1/engine/{module}/{id}/form-stats`
 *
 * Strictly enforces authentication (`401`), cross-tier boundary guards, module `canView` (`403`),
 * and BOLA `canAccessRecord` (`403`/`404`).
 *
 * @package App\Modules\Cms\Start\Forms\Presentation\Api
 */
final readonly class CmsFormStatsApiController
{
    use ApiResponseTrait;

    private const array SUPPORTED_MODULES = ['cms_pages', 'pages'];
    private const string ERR_ACCESS_DENIED = 'Access denied.';

    public function __construct(
        private CmsFormSubmissionIntakeService $intakeService,
        private UniversalCrudServiceInterface $crudService,
        private ResponseFactoryInterface $factory,
        private PermissionGuard $guard,
    ) {
    }

    public function actionStats(
        ServerRequestInterface $request,
        string $module,
        int $recordId,
        PermissionContext $context,
    ): ResponseInterface {
        $preflight = $this->preflightAccess($module, $recordId, $context);
        if ($preflight !== null) {
            return $preflight;
        }

        [$record, $readError] = $this->readTargetRecord($request, $module, $recordId, $context);
        if ($readError !== null || $record === null) {
            return $readError ?? $this->jsonError($this->factory, 'Record not found.', 404);
        }

        $slug = is_string($record['slug'] ?? null) && trim($record['slug']) !== ''
            ? trim($record['slug'])
            : 'page_' . $recordId;
        $rawSchema = $record['form_schema_json'] ?? null;
        $schema = CmsFormSchemaDefinition::fromJsonOrArray(
            is_string($rawSchema) || is_array($rawSchema) ? $rawSchema : null,
            $slug
        );

        $q = $request->getQueryParams();
        $fromDate = isset($q['from']) && is_string($q['from']) ? trim($q['from']) : null;
        $toDate = isset($q['to']) && is_string($q['to']) ? trim($q['to']) : null;

        return $this->jsonSuccess($this->factory, [
            'module'    => $module,
            'record_id' => $recordId,
            'form_key'  => $schema->formKey,
            'form_type' => $schema->formType,
            'is_active' => $schema->isActive,
            'page_hits' => (int) ($record['hits'] ?? 0),
            'stats'     => $this->intakeService->fetchFormStatistics($schema->formKey, $fromDate, $toDate),
        ]);
    }

    /**
     * @return array{0: ?array<string, mixed>, 1: ?ResponseInterface}
     */
    private function readTargetRecord(
        ServerRequestInterface $request,
        string $module,
        int $recordId,
        PermissionContext $context,
    ): array {
        try {
            $level = $this->resolveLevel($request, $module, $context);
            $record = $this->crudService instanceof UniversalCrudService
                ? $this->crudService->read($module, $recordId, $context, $level)
                : $this->crudService->read($module, $recordId, $context);

            return [$record, null];
        } catch (RecordNotFoundException) {
            return [null, $this->jsonError($this->factory, 'Record not found.', 404)];
        } catch (PermissionDeniedException) {
            return [null, $this->jsonError($this->factory, self::ERR_ACCESS_DENIED, 403)];
        }
    }

    private function preflightAccess(string $module, int $recordId, PermissionContext $context): ?ResponseInterface
    {
        $canReadRecord = !$this->crudService instanceof UniversalCrudService
            || $this->crudService->canAccessRecord($module, $recordId, $context, 'read');

        return match (true) {
            $context->actorUserId <= 0
                => $this->jsonError($this->factory, 'Authentication required.', 401),
            !in_array(strtolower($module), self::SUPPORTED_MODULES, true)
                => $this->jsonError($this->factory, 'Form statistics are not enabled for this module.', 404),
            !$this->guard->canView($context, 'module', $module)
                => $this->jsonError($this->factory, self::ERR_ACCESS_DENIED, 403),
            !$canReadRecord
                => $this->jsonError($this->factory, 'Record access denied.', 403),
            default => null,
        };
    }

    private function resolveLevel(
        ServerRequestInterface $request,
        string $module,
        PermissionContext $context,
    ): ?string {
        CrossTierBoundaryGuard::assertModuleTierBoundary($module, $context);
        $raw = SystemLevelResolver::extractRequestTier($request);
        $level = is_string($raw) && trim($raw) !== '' ? trim($raw) : null;

        return CrossTierBoundaryGuard::assertAndResolveLevel($level, $context);
    }
}
