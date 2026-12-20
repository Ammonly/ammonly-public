<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Seo\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\ActiveTierRequestResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dynamic per-tier Web App Manifest (`/manifest.webmanifest` & `/{tier}/manifest.webmanifest`) responder.
 *
 * Emits tier-isolated `name`, `short_name`, `start_url`, `scope`, theme colors, and brand PNG icons
 * in memory without writing to read-only `public/` filesystems.
 *
 * @package App\Core\Seo\Presentation\Web
 */
final readonly class TierWebManifestResponder
{
    /** Canonical manifest file name shared by routes, the public-route matcher, and this responder. */
    public const string FILE_NAME = 'manifest.webmanifest';

    private const string CONTENT_TYPE = 'application/manifest+json; charset=utf-8';
    private const string DEFAULT_THEME_COLOR = '#206bc4';
    private const string DEFAULT_BG_COLOR = '#0b0f17';

    /** @var array<string, array{name: string, short: string, theme: string, bg: string}> */
    private const array TIER_DEFAULTS = [
        'panel' => [
            'name'  => 'Ammonly Panel',
            'short' => 'Panel',
            'theme' => self::DEFAULT_THEME_COLOR,
            'bg'    => self::DEFAULT_BG_COLOR,
        ],
        'helpdesk' => [
            'name'  => 'Ammonly Helpdesk',
            'short' => 'Helpdesk',
            'theme' => '#0ea5e9',
            'bg'    => self::DEFAULT_BG_COLOR,
        ],
        'crm' => [
            'name'  => 'Ammonly CRM',
            'short' => 'CRM',
            'theme' => self::DEFAULT_THEME_COLOR,
            'bg'    => self::DEFAULT_BG_COLOR,
        ],
        'shop' => [
            'name'  => 'Ammonly Storefront',
            'short' => 'Store',
            'theme' => '#047857',
            'bg'    => '#f7f8fa',
        ],
    ];

    /** @param Closure(AppTier): (?string)|null $tierNameResolver */
    public static function respond(
        ServerRequestInterface $request,
        ResponseFactoryInterface $responseFactory,
        ?string $appProfile = null,
        ?Closure $tierNameResolver = null,
    ): ResponseInterface {
        [$tier, $basePath] = self::resolveTierAndBasePath($request, $appProfile);
        $meta = self::TIER_DEFAULTS[$tier->value] ?? [
            'name'  => 'Ammonly ' . $tier->displayName(),
            'short' => $tier->displayName(),
            'theme' => self::DEFAULT_THEME_COLOR,
            'bg'    => self::DEFAULT_BG_COLOR,
        ];
        $configuredName = $tierNameResolver !== null ? $tierNameResolver($tier) : null;
        $appName = (is_string($configuredName) && trim($configuredName) !== '')
            ? trim($configuredName)
            : $meta['name'];
        $entryUrl = $basePath !== '' ? $basePath . '/' : '/';

        $manifest = [
            'id'               => $entryUrl,
            'name'             => $appName,
            'short_name'       => $meta['short'],
            'start_url'        => $entryUrl,
            'scope'            => $entryUrl,
            'display'          => 'standalone',
            'background_color' => $meta['bg'],
            'theme_color'      => $meta['theme'],
            'icons'            => [
                [
                    'src'     => '/assets/images/brand/icon-192.png',
                    'sizes'   => '192x192',
                    'type'    => 'image/png',
                    'purpose' => 'any maskable',
                ],
                [
                    'src'     => '/assets/images/brand/icon-512.png',
                    'sizes'   => '512x512',
                    'type'    => 'image/png',
                    'purpose' => 'any maskable',
                ],
            ],
        ];

        $response = $responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE)
            ->withHeader('Cache-Control', 'public, max-age=3600');

        if (strtoupper($request->getMethod()) !== 'HEAD') {
            $json = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $response->getBody()->write($json);
        }

        return $response;
    }

    /**
     * @return array{0: AppTier, 1: string}
     */
    private static function resolveTierAndBasePath(ServerRequestInterface $request, ?string $appProfile): array
    {
        $tierAttr = $request->getAttribute('tierName');
        if (is_string($tierAttr) && $tierAttr !== '') {
            $explicit = AppTier::tryFromProfile($tierAttr);
            if ($explicit !== null) {
                return [$explicit, '/' . trim($explicit->folderName(), '/')];
            }
        }

        $uriPath = $request->getUri()->getPath();
        $segments = array_values(array_filter(explode('/', trim($uriPath, '/'))));
        if (count($segments) >= 2 && $segments[1] === self::FILE_NAME) {
            $fromSegment = AppTier::tryFromProfile($segments[0]);
            if ($fromSegment !== null) {
                return [$fromSegment, '/' . trim($fromSegment->folderName(), '/')];
            }
        }

        $tier = ActiveTierRequestResolver::resolve($request, $appProfile);
        $folderPrefix = '/' . trim($tier->folderName(), '/');
        $isFolderMounted = $uriPath === $folderPrefix . '/' . self::FILE_NAME
            || str_starts_with($uriPath, $folderPrefix . '/');

        return [$tier, $isFolderMounted ? $folderPrefix : ''];
    }
}
