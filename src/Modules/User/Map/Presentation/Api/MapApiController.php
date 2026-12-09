<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Map\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Map\Application\Service\{
    MapAccessGuardHelper, MapGeocodingService, MapGpxExportService,
    MapRoutingService, MapSpatialQueryService, MapTileProxyService,
};
use App\Modules\Map\Domain\Model\GeoPoint;
use App\Modules\Map\Domain\Repository\IpGeolocationServiceInterface;
use App\Modules\Map\Infrastructure\Provider\SmartMapLoadBalancer;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};

/**
 * Map REST API Controller with fail-closed authentication, CBAC (`canView` + `geocode` action),
 * BOLA, server-side raster tile proxy, and input bounds across all 10 actions.
 */
final readonly class MapApiController
{
    private const string ERROR_DB_NOT_CONFIGURED = 'Database connection not configured.';
    private const string ERROR_ACCESS_DENIED = 'Access denied.';
    private const string ERROR_UNSUPPORTED_MODULE = 'Unsupported module.';
    private const float MAX_RADIUS_KM = 500.0;
    private const int MAX_BATCH_IDS = 200;
    private const array SUPPORTED_SPATIAL_MODULES = [
        'companies', 'partners', 'contacts', 'leads', 'structure', 'system_structure',
    ];

    private MapSpatialQueryService $spatialQueryService;
    private ?PermissionGuard $guard;
    private MapGpxExportService $gpxService;
    private MapTileProxyService $tileProxyService;
    private bool $hasDb;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private MapGeocodingService $geocodingService,
        private MapRoutingService $routingService,
        private mixed $db = null,
        private ?IpGeolocationServiceInterface $ipGeoService = null,
        private ?SmartMapLoadBalancer $loadBalancer = null,
        ?MapSpatialQueryService $spatialQueryService = null,
        ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?MapGpxExportService $gpxService = null,
        ?MapTileProxyService $tileProxyService = null,
    ) {
        $this->hasDb = $this->db !== null || $spatialQueryService !== null;
        $this->guard = MapAccessGuardHelper::resolveGuard($permissionGuard, $this->db);
        $pdo = $this->db instanceof \PDO ? $this->db : null;
        $this->spatialQueryService = $spatialQueryService
            ?? new MapSpatialQueryService($pdo, $this->ipGeoService, $this->guard);
        $this->gpxService = $gpxService ?? new MapGpxExportService();
        $this->tileProxyService = $tileProxyService ?? new MapTileProxyService($this->responseFactory, $loadBalancer);
    }

    public function actionGeocode(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $auth = $this->requireMapsGeocodeAccess($request, $ctx);
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }
        $p = $request->getQueryParams();
        $query = (string) ($p['q'] ?? '');
        $limit = min(50, max(1, (int) ($p['limit'] ?? 5)));
        $country = isset($p['country']) && trim((string) $p['country']) !== '' ? trim((string) $p['country']) : null;
        $lang = isset($p['lang']) && trim((string) $p['lang']) !== '' ? trim((string) $p['lang']) : null;
        $results = $this->geocodingService->searchAddress($query, $limit, $country, $lang);

        return $this->jsonResponse([
            'results' => array_map(static fn(GeoPoint $pt): array => $pt->toArray(), $results),
            'enabled' => $this->geocodingService->isEnabled(),
        ]);
    }

    public function actionReverse(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $auth = $this->requireMapsGeocodeAccess($request, $ctx);
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }
        $p = $request->getQueryParams();
        $valid = isset($p['lat'], $p['lon']) && is_numeric($p['lat']) && is_numeric($p['lon'])
            && $this->gpxService->isValidCoordinate((float) $p['lat'], (float) $p['lon']);
        if (!$valid) {
            return $this->jsonResponse(['error' => 'Missing or invalid lat/lon parameters.'], 400);
        }
        $result = $this->geocodingService->getAddressFromCoordinates((float) $p['lat'], (float) $p['lon']);

        return $result !== null
            ? $this->jsonResponse(['point' => $result->toArray()])
            : $this->jsonResponse(['error' => 'Address not found.'], 404);
    }

    public function actionRoute(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $auth = $this->requireMapsGeocodeAccess($request, $ctx);
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }
        $p = $request->getQueryParams();
        $pair = $this->parseOriginAndDest((string) ($p['origin'] ?? ''), (string) ($p['destination'] ?? ''));
        if ($pair === null) {
            return $this->jsonResponse(['error' => 'Invalid origin or destination coordinates.'], 400);
        }
        $route = $this->routingService->calculateRoute($pair[0], $pair[1]);

        return $route !== null
            ? $this->jsonResponse(['route' => $route->toArray()])
            : $this->jsonResponse(['error' => 'No route found between coordinates.'], 404);
    }

    public function actionTrip(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $auth = $this->requireMapsGeocodeAccess($request, $ctx);
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }
        $p = $request->getQueryParams();
        $geoPoints = $this->gpxService->parseTripGeoPoints((string) ($p['points'] ?? ''));
        if (count($geoPoints) < 2) {
            return $this->jsonResponse(['error' => 'At least two stop points are required for trip.'], 400);
        }
        $roundtrip = !isset($p['roundtrip']) || (int) $p['roundtrip'] === 1;
        $trip = $this->routingService->optimizeTrip($geoPoints, $roundtrip);

        return $trip !== null
            ? $this->jsonResponse(['trip' => $trip->toArray()])
            : $this->jsonResponse(['error' => 'Unable to optimize trip for given coordinates.'], 404);
    }

    public function actionNearby(ServerRequestInterface $request, ?PermissionContext $context = null): ResponseInterface
    {
        $ctx = $this->requireMapsAccess($request, $context);
        if ($ctx instanceof ResponseInterface) {
            return $ctx;
        }
        $p = $request->getQueryParams();
        $lat = isset($p['lat']) && is_numeric($p['lat']) ? (float) $p['lat'] : null;
        $lon = isset($p['lon']) && is_numeric($p['lon']) ? (float) $p['lon'] : null;
        $radiusKm = isset($p['radius_km']) ? min(self::MAX_RADIUS_KM, max(0.1, (float) $p['radius_km'])) : 25.0;
        $module = (string) ($p['module'] ?? 'companies');
        $limit = isset($p['limit']) ? max(1, min((int) $p['limit'], 200)) : 50;

        $error = $this->validateNearbyPreconditions($lat, $lon, $module)
            ?? (!$this->isModuleAuthorized($ctx, $module)
                ? $this->jsonResponse(['error' => self::ERROR_ACCESS_DENIED], 403) : null);
        if ($error !== null) {
            return $error;
        }
        $result = $this->spatialQueryService->findNearbyRecords(
            (float) $lat, (float) $lon, $radiusKm, $module, $limit, $ctx, $this->guard
        );

        return $result !== null
            ? $this->jsonResponse($result)
            : $this->jsonResponse(['error' => self::ERROR_UNSUPPORTED_MODULE], 400);
    }

    public function actionPoints(ServerRequestInterface $request, ?PermissionContext $context = null): ResponseInterface
    {
        $ctx = $this->requireMapsAccess($request, $context);
        if ($ctx instanceof ResponseInterface) {
            return $ctx;
        }
        $p = $request->getQueryParams();
        $module = (string) ($p['module'] ?? 'companies');
        $ids = array_slice(
            array_values(array_filter(array_map('intval', explode(',', (string) ($p['ids'] ?? ''))))),
            0,
            self::MAX_BATCH_IDS
        );
        $error = $this->validateDbAndModule($module, true)
            ?? (!$this->isModuleAuthorized($ctx, $module)
                ? $this->jsonResponse(['error' => self::ERROR_ACCESS_DENIED], 403) : null);
        if ($error !== null) {
            return $error;
        }
        $records = $this->spatialQueryService->fetchModulePoints($module, $ids, $ctx, $this->guard);

        return $records !== null
            ? $this->jsonResponse(['module' => $module, 'records' => $records])
            : $this->jsonResponse(['error' => self::ERROR_UNSUPPORTED_MODULE], 400);
    }

    public function actionProviders(
        ?ServerRequestInterface $request = null, ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->requireMapsAccess($request, $context);
        if ($ctx instanceof ResponseInterface) {
            return $ctx;
        }

        return $this->loadBalancer === null
            ? $this->jsonResponse(['providers' => []])
            : $this->jsonResponse($this->loadBalancer->exportTileTemplates());
    }

    public function actionTile(
        string $provider, string $theme, int $z, int $x, int $y,
        ?ServerRequestInterface $request = null, ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->requireMapsAccess($request, $context);

        return $ctx instanceof ResponseInterface
            ? $ctx
            : $this->tileProxyService->proxyTile($provider, $theme, $z, $x, $y);
    }

    public function actionHierarchy(
        ServerRequestInterface $request, ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->requireMapsAccess($request, $context);
        if ($ctx instanceof ResponseInterface) {
            return $ctx;
        }
        $p = $request->getQueryParams();
        $module = (string) ($p['module'] ?? 'companies');
        $id = isset($p['id']) ? (int) $p['id'] : 0;
        $error = $this->validateHierarchyPreconditions($ctx, $module, $id);
        if ($error !== null) {
            return $error;
        }
        $result = $this->spatialQueryService->fetchHierarchyPoints($module, $id, $ctx, $this->guard);

        return $result !== null
            ? $this->jsonResponse($result)
            : $this->jsonResponse(['error' => 'Invalid module or record ID.'], 400);
    }

    public function actionGpx(ServerRequestInterface $request, ?PermissionContext $context = null): ResponseInterface
    {
        $ctx = $this->requireMapsAccess($request, $context);
        if ($ctx instanceof ResponseInterface) {
            return $ctx;
        }
        $p = $request->getQueryParams();
        $routeName = trim((string) ($p['name'] ?? 'Ammonly Route')) ?: 'Ammonly Route';
        $points = $this->gpxService->parseCoordinatePairs((string) ($p['points'] ?? ''));
        if (count($points) < 2) {
            return $this->jsonResponse(['error' => 'At least two coordinate points are required.'], 400);
        }
        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($this->gpxService->buildGpxXml($routeName, $points));

        return $response
            ->withHeader('Content-Type', 'application/gpx+xml; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="ammonly_route.gpx"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
    }

    /** @return array{0: GeoPoint, 1: GeoPoint}|null */
    private function parseOriginAndDest(string $originStr, string $destStr): ?array
    {
        $o = explode(',', $originStr);
        $d = explode(',', $destStr);
        $numeric = count($o) >= 2 && count($d) >= 2
            && is_numeric(trim($o[0])) && is_numeric(trim($o[1]))
            && is_numeric(trim($d[0])) && is_numeric(trim($d[1]));
        if (!$numeric) {
            return null;
        }
        [$oLat, $oLon, $dLat, $dLon] = [(float) $o[0], (float) $o[1], (float) $d[0], (float) $d[1]];

        $validCoords = $this->gpxService->isValidCoordinate($oLat, $oLon)
            && $this->gpxService->isValidCoordinate($dLat, $dLon);

        return $validCoords ? [new GeoPoint($oLat, $oLon), new GeoPoint($dLat, $dLon)] : null;
    }

    private function validateHierarchyPreconditions(
        PermissionContext $ctx, string $module, int $id
    ): ?ResponseInterface {
        if (!$this->hasDb) {
            return $this->jsonResponse(['error' => self::ERROR_DB_NOT_CONFIGURED], 500);
        }
        if ($id <= 0 || !in_array($module, self::SUPPORTED_SPATIAL_MODULES, true)) {
            return $this->jsonResponse(['error' => 'Invalid module or record ID.'], 400);
        }

        return !$this->isModuleAuthorized($ctx, $module)
            ? $this->jsonResponse(['error' => self::ERROR_ACCESS_DENIED], 403) : null;
    }

    private function requireMapsGeocodeAccess(
        ?ServerRequestInterface $request, ?PermissionContext $context
    ): PermissionContext|ResponseInterface {
        $ctx = $this->requireMapsAccess($request, $context);
        if ($ctx instanceof ResponseInterface) {
            return $ctx;
        }

        return ($this->guard === null || !$this->guard->canAction($ctx, 'geocode', 'maps'))
            ? $this->jsonResponse(['error' => self::ERROR_ACCESS_DENIED], 403)
            : $ctx;
    }

    private function requireMapsAccess(
        ?ServerRequestInterface $request, ?PermissionContext $context
    ): PermissionContext|ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['error' => 'Authentication required.'], 401);
        }
        if ($this->guard === null || !$this->guard->canView($ctx, 'maps', 'maps')) {
            return $this->jsonResponse(['error' => self::ERROR_ACCESS_DENIED], 403);
        }

        return $ctx;
    }

    private function isModuleAuthorized(PermissionContext $ctx, string $module): bool
    {
        if ($this->guard === null) {
            return false;
        }
        if ($module === 'logs_auth') {
            return $ctx->actorTierId === AppTier::panel()->tierId()
                && $this->guard->canView($ctx, 'logs_auth', 'logs_auth');
        }

        return MapAccessGuardHelper::canViewModule($this->guard, $ctx, $module);
    }

    private function validateNearbyPreconditions(?float $lat, ?float $lon, string $module): ?ResponseInterface
    {
        if (!$this->hasDb) {
            return $this->jsonResponse(['error' => self::ERROR_DB_NOT_CONFIGURED], 500);
        }
        if ($lat === null || $lon === null || !$this->gpxService->isValidCoordinate($lat, $lon)) {
            return $this->jsonResponse(['error' => 'Missing or invalid origin lat/lon parameters.'], 400);
        }

        return !in_array($module, self::SUPPORTED_SPATIAL_MODULES, true)
            ? $this->jsonResponse(['error' => self::ERROR_UNSUPPORTED_MODULE], 400) : null;
    }

    private function validateDbAndModule(string $module, bool $allowLogsAuth): ?ResponseInterface
    {
        if (!$this->hasDb) {
            return $this->jsonResponse(['error' => self::ERROR_DB_NOT_CONFIGURED], 500);
        }
        $isAllowed = ($allowLogsAuth && $module === 'logs_auth')
            || in_array($module, self::SUPPORTED_SPATIAL_MODULES, true);

        return !$isAllowed ? $this->jsonResponse(['error' => self::ERROR_UNSUPPORTED_MODULE], 400) : null;
    }

    private function resolveContext(
        ?ServerRequestInterface $request, ?PermissionContext $context = null
    ): ?PermissionContext {
        $attr = $request !== null
            ? ($request->getAttribute(PermissionContext::class) ?? $request->getAttribute('permission_context'))
            : null;
        $explicit = $context ?? ($attr instanceof PermissionContext ? $attr : null);
        if ($explicit !== null || $request === null) {
            return $explicit;
        }
        if ($this->contextFactory !== null) {
            return $this->contextFactory->createFromRequest($request);
        }
        $session = SecurityAndTemplateConfigurator::getActiveSession();

        return ($session !== null || is_array($request->getAttribute('user')))
            ? MapAccessGuardHelper::createContextFromStorage($request, $session, $this->db)
            : null;
    }

    /** @param array<string, mixed> $data */
    private function jsonResponse(array $data, int $status = 200): ResponseInterface
    {
        if ($status >= 400 && !array_key_exists('success', $data)) {
            $data = ['success' => false] + $data;
        }
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write((string) json_encode($data, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
