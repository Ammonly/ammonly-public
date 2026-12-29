<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\Column;
use App\Core\Grid\FilterType;
use App\Core\Grid\GridRequest;
use App\Core\Grid\GridResult;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\About\Application\Service\ComposerPackagesLoader;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * About Licenses REST API Controller.
 *
 * Exposes /api/v1/about/licenses JSON endpoint reading Composer installed packages
 * with fail-close authentication, Panel-tier isolation, and CBAC enforcement.
 *
 * @package App\Modules\Panel\Server\About\Presentation\Api
 */
final readonly class AboutLicensesApiController
{
    use ApiResponseTrait;

    /**
     * @param ResponseFactoryInterface      $responseFactory   PSR-7 Response factory.
     * @param PermissionGuard|null          $permissionGuard   Centralized capability guard.
     * @param PermissionContextFactory|null $contextFactory    Permission context factory.
     * @param string|null                   $installedJsonPath Optional explicit path to installed.json.
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?string $installedJsonPath = null,
    ) {
    }

    /**
     * Handles API request to fetch licenses list.
     *
     * @param ServerRequestInterface $request PSR-7 Server request.
     * @param PermissionContext|null $context Optional resolved permission context.
     * @return ResponseInterface PSR-7 JSON response.
     */
    public function index(ServerRequestInterface $request, ?PermissionContext $context = null): ResponseInterface
    {
        $denied = $this->authorize($request, $context);
        if ($denied !== null) {
            return $denied;
        }

        $gridRequest = GridRequest::fromRequest($request, 'name');
        $result = $this->fetchGridResult($request);

        return $this->jsonSuccess($this->responseFactory, [
            'total_records' => $result->totalRecords,
            'total_pages'   => $result->totalPages,
            'page'          => $gridRequest->page,
            'limit'         => $gridRequest->limit,
            'rows'          => $result->rows,
        ], 200);
    }

    /**
     * Returns configured column definitions for the licenses DataGrid.
     *
     * @return list<Column>
     */
    public function getColumns(): array
    {
        return [
            new Column(key: 'id', label: 'ID', isSortable: true, isFilterable: true),
            new Column(
                key: 'name',
                label: 'Package',
                isSortable: true,
                isFilterable: true,
                formatter: static fn(mixed $val): string => (string) ($val ?? ''),
            ),
            new Column(
                key: 'version',
                label: 'Version',
                isSortable: true,
                isFilterable: true,
                formatter: static fn(mixed $val): string => $val !== null && $val !== '' ? 'v' . (string) $val : '',
            ),
            new Column(
                key: 'license',
                label: 'License',
                isSortable: true,
                isFilterable: true,
                formatter: static function (mixed $val, array $row): string {
                    $license = $val ?? $row['license'] ?? 'Proprietary';

                    return is_array($license) ? implode(', ', $license) : (string) $license;
                },
                filterType: FilterType::SELECT,
                filterOptions: [
                    'MIT'          => 'MIT',
                    'BSD-3-Clause' => 'BSD-3-Clause',
                    'Apache-2.0'   => 'Apache-2.0',
                    'Proprietary'  => 'Proprietary',
                ],
            ),
            new Column(
                key: 'type',
                label: 'Type',
                isSortable: true,
                isFilterable: true,
                formatter: static fn(mixed $val): string => (string) ($val ?? 'library'),
            ),
            new Column(
                key: 'description',
                label: 'Description',
                isSortable: true,
                isFilterable: true,
                formatter: static fn(mixed $val): string => (string) ($val ?? '-'),
            ),
        ];
    }

    /**
     * Executes Composer licenses parsing, filtering, sorting, and pagination.
     *
     * @param ServerRequestInterface $request PSR-7 Server request.
     * @return GridResult Calculated GridResult object.
     */
    public function fetchGridResult(ServerRequestInterface $request): GridResult
    {
        $gridRequest = GridRequest::fromRequest($request, 'name');
        $packages = ComposerPackagesLoader::load($this->installedJsonPath);

        $filtered = array_filter(
            $packages,
            static fn(array $pkg): bool => array_all(
                $gridRequest->filters,
                static fn(mixed $val, int|string $col): bool => (string) $val === ''
                    || ComposerPackagesLoader::matchPackageFilter($pkg, (string) $col, (string) $val)
            )
        );

        $sortColumn = $gridRequest->sortColumn ?? 'name';
        $sortDirection = strtoupper($gridRequest->sortDirection) === 'ASC' ? 1 : -1;

        usort($filtered, static function (array $a, array $b) use ($sortColumn, $sortDirection): int {
            $valA = (string) ($a[$sortColumn] ?? '');
            $valB = (string) ($b[$sortColumn] ?? '');

            if ($sortColumn === 'id') {
                return ((int) $valA <=> (int) $valB) * $sortDirection;
            }

            return strnatcasecmp($valA, $valB) * $sortDirection;
        });

        $totalRecords = count($filtered);
        $limit = max(1, min($gridRequest->limit, 200));
        $totalPages = (int) ceil($totalRecords / $limit);
        $page = max(1, min($gridRequest->page, max(1, $totalPages)));
        $offset = ($page - 1) * $limit;
        $pagedRows = array_slice($filtered, $offset, $limit);

        return new GridResult(
            rows: $pagedRows,
            totalRecords: $totalRecords,
            gridRequest: new GridRequest(
                $page,
                $limit,
                $sortColumn,
                $gridRequest->sortDirection,
                $gridRequest->filters
            ),
            columns: $this->getColumns(),
        );
    }

    private function authorize(ServerRequestInterface $request, ?PermissionContext $context): ?ResponseInterface
    {
        $ctx = $this->resolvePermissionContext($request, $context);
        if (!$ctx->isAuthenticated()) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }

        $reqTier = $request->getAttribute('request_tier') ?? $request->getAttribute('tier');
        $isPanel = !($reqTier instanceof AppTier && $reqTier !== AppTier::panel())
            && $ctx->actorTierId === AppTier::panel()->tierId();
        $canView = $isPanel
            && $this->permissionGuard !== null
            && ($this->permissionGuard->canView($ctx, 'about_licenses')
                || $this->permissionGuard->canView($ctx, 'about'));

        return $canView
            ? null
            : $this->jsonError($this->responseFactory, 'Access denied: insufficient permissions.', 403);
    }

    private function resolvePermissionContext(
        ServerRequestInterface $request,
        ?PermissionContext $context
    ): PermissionContext {
        if ($context !== null) {
            return $context;
        }

        $attrContext = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request->getAttribute('permission_context');
        if ($attrContext instanceof PermissionContext) {
            return $attrContext;
        }

        return ($this->contextFactory ?? new PermissionContextFactory())->createFromRequest($request);
    }
}
