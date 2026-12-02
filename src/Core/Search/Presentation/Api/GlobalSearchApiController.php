<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Search\Application\Service\GlobalSearchServiceInterface;
use App\Core\Search\Domain\Exception\SearchException;
use App\Core\Search\Domain\Model\SearchMode;
use App\Core\Search\Domain\Model\SearchQuery;
use JsonException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Global Search REST API Controller.
 *
 * Exposes GET /api/v1/search endpoint for querying records across all accessible CRUD modules.
 *
 * @package App\Core\Search\Presentation\Api
 */
final readonly class GlobalSearchApiController
{
    /**
     * GlobalSearchApiController constructor.
     *
     * @param GlobalSearchServiceInterface $searchService  Search application service.
     * @param PermissionContextFactory     $contextFactory Security context factory.
     * @param ResponseFactoryInterface     $factory        PSR-7 response factory.
     */
    public function __construct(
        private GlobalSearchServiceInterface $searchService,
        private PermissionContextFactory     $contextFactory,
        private ResponseFactoryInterface     $factory
    ) {
    }

    public function getSearchService(): GlobalSearchServiceInterface
    {
        return $this->searchService;
    }

    /**
     * Handles search execution request.
     *
     * @param ServerRequestInterface $request HTTP server request.
     * @return ResponseInterface JSON API response.
     */
    public function search(ServerRequestInterface $request): ResponseInterface
    {
        $attr = $request->getAttribute('permission_context');
        $context = $attr instanceof PermissionContext
            ? $attr
            : $this->contextFactory->createFromRequest($request);
        if (!$context->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => 'Authentication required.'], 401);
        }

        $params = $request->getQueryParams();
        $term = isset($params['q']) ? trim((string) $params['q']) : '';
        $resolvedMode = SearchMode::fromInput(isset($params['mode']) ? (string) $params['mode'] : null);

        if ($term === '') {
            return $this->jsonResponse([
                'success' => true,
                'data'    => [
                    'query'             => '',
                    'mode'              => $resolvedMode->value,
                    'total_results'     => 0,
                    'modules_count'     => 0,
                    'execution_time_ms' => 0.0,
                    'groups'            => [],
                ],
            ]);
        }

        return $this->executeSearch($params, $term, $resolvedMode, $context);
    }

    /**
     * Executes search query with parsed options and context.
     *
     * @param array<string, mixed> $params  Query parameters.
     * @param string               $term    Sanitized search term.
     * @param SearchMode           $mode    Resolved search mode.
     * @param PermissionContext    $context User permission context.
     * @return ResponseInterface JSON API response.
     */
    private function executeSearch(
        array $params,
        string $term,
        SearchMode $mode,
        PermissionContext $context
    ): ResponseInterface {

        $modules = [];
        if (isset($params['modules']) && is_string($params['modules']) && $params['modules'] !== '') {
            $modules = array_filter(array_map('trim', explode(',', $params['modules'])));
        }

        $rawLimit = isset($params['limit']) ? (int) $params['limit'] : SearchQuery::DEFAULT_LIMIT_PER_MODULE;
        $limit = min(100, max(1, $rawLimit));

        try {
            $query = new SearchQuery($term, $mode, array_values($modules), $limit);
            $resultSet = $this->searchService->search($query, $context);

            return $this->jsonResponse([
                'success' => true,
                'data'    => $resultSet->jsonSerialize(),
            ]);
        } catch (SearchException $e) {
            return $this->jsonResponse(
                ['success' => false, 'error' => DatabaseErrorSanitizer::sanitizeMessage($e)],
                $e->getCode() === 500 ? 500 : 400
            );
        }
    }

    /**
     * Builds standard JSON response.
     *
     * @param array<string, mixed> $payload Response data.
     * @param int                  $status  HTTP status code.
     * @return ResponseInterface Formatted PSR-7 response.
     */
    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        $response = $this->factory->createResponse($status);
        try {
            $response->getBody()->write((string) json_encode($payload, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            $response->getBody()->write('{"success":false,"error":"JSON encoding error"}');
        }

        return $response->withHeader('Content-Type', 'application/json; charset=UTF-8');
    }
}
