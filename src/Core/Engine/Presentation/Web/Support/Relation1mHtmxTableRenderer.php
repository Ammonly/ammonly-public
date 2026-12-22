<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\ActiveTierRequestResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Application\Transformer\CounterpartyRolesTransformer;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\Relation1mMetadata;
use App\Core\Grid\GridRequest;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Renders CBAC-scoped 1:M child record tables for Detail View extension tabs via `UniversalCrudService`.
 *
 * @package App\Core\Engine\Presentation\Web\Support
 */
final readonly class Relation1mHtmxTableRenderer
{
    public function __construct(
        private UniversalCrudServiceInterface $crudService,
        private ResponseFactoryInterface $responseFactory,
    ) {
    }

    public function render(
        ServerRequestInterface $request,
        string $sourceModule,
        int $sourceId,
        string $targetModule,
        PermissionContext $context,
    ): ResponseInterface {
        $validInput = $sourceId > 0
            && SqlIdentifierValidator::isValid($sourceModule)
            && SqlIdentifierValidator::isValid($targetModule)
            && $this->crudService instanceof UniversalCrudService;
        if (!$validInput) {
            return $this->htmlResponse('', 400);
        }

        try {
            /** @var UniversalCrudService $crud */
            $crud = $this->crudService;
            $html = $this->buildAuthorizedTable($crud, $request, $sourceModule, $sourceId, $targetModule, $context);
            $status = 200;
        } catch (PermissionDeniedException) {
            $html = '<div class="p-3 text-danger small">Access denied.</div>';
            $status = 403;
        } catch (ModuleNotFoundException | RecordNotFoundException) {
            $html = '<div class="p-3 text-secondary small">Related module not found.</div>';
            $status = 404;
        }

        return $this->htmlResponse($html, $status);
    }

    private function buildAuthorizedTable(
        UniversalCrudService $crud,
        ServerRequestInterface $request,
        string $sourceModule,
        int $sourceId,
        string $targetModule,
        PermissionContext $context,
    ): string {
        $crud->read($sourceModule, $sourceId, $context);
        $meta = $crud->getMetadataRepository();
        $srcMeta = $meta->findModule($sourceModule);
        $tgtMeta = $meta->findModule($targetModule);
        $query = $request->getQueryParams();
        $fkKey = $this->resolveTargetFieldKey(
            $meta->findRelationsBySourceModule($srcMeta->id),
            $targetModule,
            (int) ($query['rel_id'] ?? 0),
            trim((string) ($query['field'] ?? ''))
        );
        if ($fkKey === null) {
            return '<div class="p-3 text-secondary small">No relation mapping found.</div>';
        }

        $allFields = $meta->findFields($tgtMeta->id);
        $fkField = array_find($allFields, static fn(FieldMetadata $f): bool => $f->fieldKey === $fkKey);
        $filterVal = ($fkField !== null && $fkField->uitypeName === 'relation_polymorphic')
            ? ($sourceModule . ':' . $sourceId)
            : (string) $sourceId;

        $result = $crud->list(
            $targetModule,
            new GridRequest(page: 1, limit: 25, filters: [$fkKey => $filterVal]),
            $context
        );
        $guard = $crud->getPermissionGuard();
        $readableFields = array_values(array_filter(
            $allFields,
            static fn(FieldMetadata $f): bool => $guard->canField($context, $targetModule, $f->fieldKey, 'read')
        ));
        $cols = $this->selectDisplayColumns($readableFields, $fkKey);
        $basePath = $this->resolveBasePath($request, $context);
        $slug = $tgtMeta->routeUrl !== '' ? $tgtMeta->routeUrl : str_replace('_', '-', $targetModule);
        $targetRoute = $basePath . '/' . ltrim($slug, '/');
        $canCreate = $crud->getPermissionGuard()->canAction($context, 'create', $targetModule);
        $createUrl = sprintf(
            '%s/create?source_module=%s&source_id=%d&%s=%s',
            $targetRoute,
            rawurlencode($sourceModule),
            $sourceId,
            rawurlencode($fkKey),
            rawurlencode($filterVal)
        );
        $label = $tgtMeta->label !== '' ? $tgtMeta->label : $targetModule;

        $showRoleCol = $sourceModule === 'companies' && $fkField?->uitypeName === 'counterparty_roles';

        return $this->renderTableHtml(
            $label,
            $cols,
            $result->rows,
            $result->totalRecords,
            $targetRoute,
            $canCreate ? $createUrl : null,
            $showRoleCol ? $sourceId : 0
        );
    }

    /**
     * @param array<int, Relation1mMetadata> $relations
     */
    private function resolveTargetFieldKey(
        array $relations,
        string $targetModule,
        int $relId,
        string $requestedField,
    ): ?string {
        foreach ($relations as $rel) {
            if ($relId > 0 && $rel->id === $relId && SqlIdentifierValidator::isValid($rel->targetFieldKey)) {
                return $rel->targetFieldKey;
            }
        }
        foreach ($relations as $rel) {
            if ($rel->targetModuleName === $targetModule && SqlIdentifierValidator::isValid($rel->targetFieldKey)) {
                return $rel->targetFieldKey;
            }
        }

        return ($requestedField !== '' && SqlIdentifierValidator::isValid($requestedField)) ? $requestedField : null;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @return list<FieldMetadata>
     */
    private function selectDisplayColumns(array $fields, string $excludeFk): array
    {
        $cols = [];
        foreach ($fields as $f) {
            if ($f->isSystem || $f->fieldKey === $excludeFk) {
                continue;
            }
            if ($f->isTitle || $f->isSubtitle || $f->isSummary || count($cols) < 5) {
                $cols[] = $f;
            }
            if (count($cols) >= 6) {
                break;
            }
        }

        return $cols;
    }

    private function resolveBasePath(ServerRequestInterface $request, PermissionContext $context): string
    {
        $attr = $request->getAttribute('base_path');
        if (is_string($attr) && $attr !== '') {
            return rtrim($attr, '/');
        }
        $tier = ActiveTierRequestResolver::resolve($request, null, $context->actorTierId);

        return rtrim($tier->baseUri($request->getUri()->getHost()), '/');
    }

    /**
     * @param list<FieldMetadata>        $cols
     * @param list<array<string, mixed>> $rows
     */
    private function renderTableHtml(
        string $title,
        array $cols,
        array $rows,
        int $total,
        string $targetRoute,
        ?string $createUrl,
        int $roleContextCompanyId = 0,
    ): string {
        $addBtn = $createUrl !== null
            ? sprintf(
                '<a href="%s" class="btn btn-sm btn-primary"><i class="bi bi-plus-lg me-1"></i>Add</a>',
                $this->esc($createUrl)
            )
            : '';
        $toolbar = sprintf(
            '<div class="card-header py-2 px-3 d-flex justify-content-between align-items-center bg-body-tertiary">'
            . '<div class="fw-semibold">%s <span class="badge bg-secondary-lt ms-1">%d</span></div>%s</div>',
            $this->esc($title),
            $total,
            $addBtn
        );
        if ($rows === []) {
            return $toolbar . '<div class="p-4 text-center text-secondary small">No linked records found.</div>';
        }

        $ths = '<th class="w-1">#</th>';
        if ($roleContextCompanyId > 0) {
            $ths .= '<th>Role</th>';
        }
        foreach ($cols as $c) {
            $ths .= '<th>' . $this->esc($c->label) . '</th>';
        }
        $trs = '';
        foreach ($rows as $row) {
            $trs .= $this->renderSingleRowHtml($row, $cols, $targetRoute, $roleContextCompanyId);
        }

        return $toolbar . '<div class="table-responsive"><table class="table table-vcenter table-sm table-hover m-0">'
            . '<thead><tr>' . $ths . '</tr></thead><tbody>' . $trs . '</tbody></table></div>';
    }

    /**
     * @param array<string, mixed> $row
     * @param list<FieldMetadata>  $cols
     */
    private function renderSingleRowHtml(
        array $row,
        array $cols,
        string $targetRoute,
        int $roleContextCompanyId = 0,
    ): string {
        $id = (int) ($row['id'] ?? 0);
        $url = $this->esc($targetRoute . '/' . $id);
        $cells = '<td><a href="' . $url . '" class="fw-semibold">#' . $id . '</a></td>';
        if ($roleContextCompanyId > 0) {
            $roles = CounterpartyRolesTransformer::resolveCompanyRoles($row, $roleContextCompanyId);
            $badges = array_map(
                fn(string $r): string => '<span class="badge bg-primary-subtle text-primary-emphasis me-1">'
                    . $this->esc(ucfirst($r)) . '</span>',
                $roles !== [] ? $roles : ['buyer']
            );
            $cells .= '<td>' . implode('', $badges) . '</td>';
        }
        foreach ($cols as $idx => $c) {
            $raw = $row[$c->fieldKey] ?? '';
            $val = is_scalar($raw) ? (string) $raw : '';
            $displayText = $val !== '' ? $val : ('#' . $id);
            $cell = $idx === 0
                ? '<a href="' . $url . '" class="text-reset fw-medium">' . $this->esc($displayText) . '</a>'
                : $this->esc($val);
            $cells .= '<td>' . $cell . '</td>';
        }

        return '<tr>' . $cells . '</tr>';
    }

    private function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $res = $this->responseFactory->createResponse($status)->withHeader('Content-Type', 'text/html; charset=UTF-8');
        $res->getBody()->write($html);

        return $res;
    }
}
