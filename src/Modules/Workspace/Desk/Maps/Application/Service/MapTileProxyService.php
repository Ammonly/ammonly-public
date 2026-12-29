<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Infrastructure\Provider\AmmonlyLocalMapProvider;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Provider\MapTilerMapProvider;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Provider\SmartMapLoadBalancer;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Server-side raster map tile proxy hiding upstream provider API keys (`?key=...`) from browser clients
 * while enforcing coordinate bounds, PNG magic-byte validation, and `SsrfGuard`-pinned upstream fetches.
 */
final readonly class MapTileProxyService
{
    private const int MAX_ZOOM = 22;
    private const string PNG_MAGIC = "\x89PNG\r\n\x1a\n";
    private const array ALLOWED_PROVIDERS = ['ammonly_local', 'maptiler'];
    private const array ALLOWED_THEMES = ['light', 'dark'];

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?SmartMapLoadBalancer $loadBalancer = null,
    ) {
    }

    public function proxyTile(string $provider, string $theme, int $z, int $x, int $y): ResponseInterface
    {
        $cleanProvider = strtolower(trim($provider));
        $cleanTheme = strtolower(trim($theme));
        $validationOrProviderErr = $this->validateRequestAndProvider($cleanProvider, $cleanTheme, $z, $x, $y);
        if ($validationOrProviderErr !== null) {
            return $validationOrProviderErr;
        }

        $adapter = $this->loadBalancer?->getProvider($cleanProvider);
        $darkMode = $cleanTheme === 'dark';
        $bytes = match (true) {
            $adapter instanceof AmmonlyLocalMapProvider => $adapter->fetchTilePng($z, $x, $y, $darkMode),
            $adapter instanceof MapTilerMapProvider     => $adapter->fetchTilePng($z, $x, $y, $darkMode),
            default                                     => null,
        };
        if ($bytes === null || !str_starts_with($bytes, self::PNG_MAGIC)) {
            return $this->jsonError('Upstream map tile unavailable.', 502);
        }

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($bytes);

        return $response
            ->withHeader('Content-Type', 'image/png')
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('Cache-Control', 'private, max-age=3600');
    }

    private function validateRequestAndProvider(
        string $provider,
        string $theme,
        int $z,
        int $x,
        int $y
    ): ?ResponseInterface {
        if (!$this->areTileParamsValid($provider, $theme, $z, $x, $y)) {
            return $this->jsonError('Invalid tile provider, theme, or coordinates.', 400);
        }
        $adapter = $this->loadBalancer?->getProvider($provider);

        return ($adapter === null || !$adapter->isAvailable())
            ? $this->jsonError('Map tile provider is not available.', 404)
            : null;
    }

    private function areTileParamsValid(string $provider, string $theme, int $z, int $x, int $y): bool
    {
        if (
            !in_array($provider, self::ALLOWED_PROVIDERS, true)
            || !in_array($theme, self::ALLOWED_THEMES, true)
            || $z < 0
            || $z > self::MAX_ZOOM
        ) {
            return false;
        }
        $maxCoord = 1 << $z;

        return $x >= 0 && $x < $maxCoord && $y >= 0 && $y < $maxCoord;
    }

    private function jsonError(string $message, int $status): ResponseInterface
    {
        $res = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
        $res->getBody()->write(
            (string) json_encode(['success' => false, 'error' => $message], JSON_THROW_ON_ERROR)
        );

        return $res;
    }
}
