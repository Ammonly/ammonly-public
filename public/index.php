<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

define('AMMONLY_APP', true);

use App\Core\Bootstrap\ApplicationBootstrap;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Http\Psr7HostHeaderNormalizer;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Yiisoft\PsrEmitter\SapiEmitter;

require_once __DIR__ . '/../vendor/autoload.php';
\App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader::register(dirname(__DIR__));

const ROUTE_DASHBOARD = '/dashboard';
const CONTENT_TYPE_TEXT_PLAIN = 'text/plain; charset=UTF-8';
const CONTENT_TYPE_JSON = 'application/json';
const BODY_CROSS_TIER_API_MISMATCH = '{"status":"error","message":"Cross-tier API path mismatch."}';

$psr17Factory = new Psr17Factory();
$creator = new ServerRequestCreator($psr17Factory, $psr17Factory, $psr17Factory, $psr17Factory);
$request = Psr7HostHeaderNormalizer::normalize($creator->fromGlobals());

$rootDir = dirname(__DIR__);
$isInstalled = InstanceConfigPaths::isInstalled($rootDir);
$uriPath = $request->getUri()->getPath();
$rawNormalized = '/' . ltrim(
    (string) preg_replace('#/+#', '/', str_replace(["\0", "\r", "\n", '\\'], ['', '', '', '/'], $uriPath)),
    '/'
);
$hasTraversal = preg_match('#(^|/)\.\.(/|$)#', $rawNormalized) === 1;
$safeRelPath = $hasTraversal ? '/' : $rawNormalized;

if (PHP_SAPI === 'cli-server') {
    $staticPath = realpath(__DIR__ . '/' . ltrim($safeRelPath, '/'));
    if (
        !$hasTraversal
        && $staticPath !== false
        && str_starts_with($staticPath, __DIR__ . DIRECTORY_SEPARATOR)
        && is_file($staticPath)
        && strtolower(pathinfo($staticPath, PATHINFO_EXTENSION)) !== 'php'
    ) {
        return false;
    }
}

$isAssetsPath = !$hasTraversal && ($safeRelPath === '/assets' || str_starts_with($safeRelPath, '/assets/'));
if (!$isInstalled && !$isAssetsPath) {
    $response = $psr17Factory->createResponse(503)
        ->withHeader('Content-Type', 'text/html; charset=UTF-8');
    $response->getBody()->write('<!DOCTYPE html><html lang="en"><head><title>503 Service Unavailable</title></head>'
        . '<body>'
        . '<h1>503 - Application Not Installed</h1>'
        . '<p>This instance has not been initialized yet.</p>'
        . '<p>Initialize from the server console using: <code>./install.sh</code>.</p>'
        . '</body></html>');
} elseif ($hasTraversal) {
    $response = $psr17Factory->createResponse(400)
        ->withHeader('Content-Type', CONTENT_TYPE_TEXT_PLAIN);
    $response->getBody()->write('400 Bad Request');
} else {
    $query = str_replace(["\0", "\r", "\n"], '', $request->getUri()->getQuery());
    $querySuffix = $query !== '' ? ('?' . $query) : '';
    $reqHost = strtolower($request->getUri()->getHost());

    $topologyManifest = null;
    $topologyPath = $rootDir . '/storage/topology.php';
    if (is_file($topologyPath) && is_readable($topologyPath)) {
        $loadedTopology = require $topologyPath;
        $topologyManifest = is_array($loadedTopology) ? $loadedTopology : null;
    }

    $routingMode = is_array($topologyManifest) ? (string) ($topologyManifest['routing'] ?? 'paths') : 'paths';
    $configuredDomains = is_array($topologyManifest['domains'] ?? null) ? $topologyManifest['domains'] : [];

    $registryTiers = TierRegistry::all($rootDir);
    if ($registryTiers === []) {
        $registryTiers = TierRegistry::all();
    }

    $allFolderTierMap = [];
    $guestPlaneFolders = [];
    $primaryFeedFolder = null;
    $fallbackFeedFolder = null;
    foreach ($registryTiers as $tierSlug => $tierDesc) {
        $exposesGuest = $tierDesc->exposesGuestPlane();
        $allFolderTierMap[$tierDesc->folderName] = [
            'profile'      => $tierSlug,
            'descriptor'   => $tierDesc,
            'exposesGuest' => $exposesGuest,
        ];
        if ($exposesGuest) {
            $guestPlaneFolders[] = $tierDesc->folderName;
            if ($primaryFeedFolder === null && $tierDesc->hasCapability('cms')) {
                $primaryFeedFolder = $tierDesc->folderName;
            }
            $fallbackFeedFolder ??= $tierDesc->folderName;
        }
    }
    $primaryFeedFolder ??= $fallbackFeedFolder;

    // 1. Canonical SEO & Root Artifacts Handling
    if (!isset($response)) {
        if ($uriPath === '/robots.txt' && file_exists($rootDir . '/public/robots.txt')) {
            $response = $psr17Factory->createResponse(200)
                ->withHeader('Content-Type', 'text/plain; charset=utf-8');
            $response->getBody()->write((string) file_get_contents($rootDir . '/public/robots.txt'));
        } elseif ($uriPath === '/sitemap.xml' && file_exists($rootDir . '/public/sitemap.xml')) {
            $response = $psr17Factory->createResponse(200)
                ->withHeader('Content-Type', 'application/xml; charset=utf-8');
            $response->getBody()->write((string) file_get_contents($rootDir . '/public/sitemap.xml'));
        } elseif (
            ($uriPath === '/feed.xml' || $uriPath === '/google-shopping.xml')
            && $routingMode !== 'subdomains'
            && $primaryFeedFolder !== null
        ) {
            $response = $psr17Factory->createResponse(301)
                ->withHeader('Location', '/' . $primaryFeedFolder . '/feed.xml' . $querySuffix);
        } else {
            foreach ($guestPlaneFolders as $guestFolder) {
                $slashPrefix = '/' . $guestFolder . '/';
                if ($safeRelPath === $slashPrefix || $uriPath === $slashPrefix) {
                    $response = $psr17Factory->createResponse(301)
                        ->withHeader('Location', '/' . $guestFolder . $querySuffix);
                    break;
                }
                if (
                    str_starts_with($safeRelPath, $slashPrefix)
                    && str_ends_with($uriPath, '/')
                    && strlen($safeRelPath) > strlen($slashPrefix)
                ) {
                    $response = $psr17Factory->createResponse(301)
                        ->withHeader('Location', rtrim($safeRelPath, '/') . $querySuffix);
                    break;
                }
            }
        }
    }

    $tierFolderAlternation = implode(
        '|',
        array_map(static fn(string $f): string => preg_quote($f, '#'), array_keys($allFolderTierMap))
    );
    $tierApiPrefixRegex = '#^/api/v1/(' . $tierFolderAlternation . ')(/|$)#';
    $folderTierMap = [];
    $inferredTier = null;

    // 4. Resolve active tier via subdomain manifest or folder prefix
    if (!isset($response)) {
        $enabledList = is_array($topologyManifest['enabled_tiers'] ?? null)
            ? array_map('strval', $topologyManifest['enabled_tiers'])
            : array_keys($allFolderTierMap);

        foreach ($allFolderTierMap as $k => $v) {
            if (in_array($k, $enabledList, true) || in_array($v['profile'], $enabledList, true)) {
                $folderTierMap[$k] = $v;
            }
        }

        foreach (array_keys($allFolderTierMap) as $candidateFolder) {
            $pfx = '/' . $candidateFolder;
            $targetsCandidate = $safeRelPath === $pfx
                || str_starts_with($safeRelPath, $pfx . '/')
                || preg_match('#^/api/v1/' . preg_quote($candidateFolder, '#') . '(/|$)#', $safeRelPath) === 1;
            if (!isset($folderTierMap[$candidateFolder]) && $targetsCandidate) {
                $response = $psr17Factory->createResponse(404)
                    ->withHeader('Content-Type', CONTENT_TYPE_TEXT_PLAIN);
                $response->getBody()->write('404 Not Found');
                break;
            }
        }
    }

    if (!isset($response)) {
        $matchedTier = false;

        // 4a. Dedicated subdomain routing when configured in storage/topology.php
        if ($routingMode === 'subdomains' && $reqHost !== '') {
            foreach ($configuredDomains as $tierKey => $domainHost) {
                $cleanHost = strtolower((string) preg_replace('/:\d+$/', '', (string) $domainHost));
                if ($cleanHost !== '' && $cleanHost === $reqHost && isset($folderTierMap[$tierKey])) {
                    $matchedTier = true;
                    $info = $folderTierMap[$tierKey];
                    $defaultSub = $info['exposesGuest'] ? '/' : ROUTE_DASHBOARD;
                    $subPath = $safeRelPath === '/' ? $defaultSub : $safeRelPath;
                    if (preg_match($tierApiPrefixRegex, $subPath, $apiMatch) && $apiMatch[1] !== $tierKey) {
                        $response = $psr17Factory->createResponse(403)->withHeader('Content-Type', CONTENT_TYPE_JSON);
                        $response->getBody()->write(BODY_CROSS_TIER_API_MISMATCH);
                        break;
                    }
                    if (!defined('AMMONLY_APP_PROFILE')) {
                        define('AMMONLY_APP_PROFILE', $info['profile']);
                    }
                    $request = $request->withUri($request->getUri()->withPath($subPath))
                        ->withAttribute('base_path', '')
                        ->withAttribute('tier', $info['profile']);
                    break;
                }
            }
        }

        // 4b. Single-domain folder prefix routing
        if (!$matchedTier && !isset($response)) {
            foreach ($folderTierMap as $folder => $info) {
                $prefix = '/' . $folder;
                if ($safeRelPath === $prefix || str_starts_with($safeRelPath, $prefix . '/')) {
                    $matchedTier = true;
                    $trimmed = substr($safeRelPath, strlen($prefix));
                    $defaultSubPath = $info['exposesGuest'] ? '/' : ROUTE_DASHBOARD;
                    $subPath = ($trimmed === '' || $trimmed === '/') ? $defaultSubPath : $trimmed;
                    if (preg_match($tierApiPrefixRegex, $subPath, $apiMatch) && $apiMatch[1] !== $folder) {
                        $response = $psr17Factory->createResponse(403)->withHeader('Content-Type', CONTENT_TYPE_JSON);
                        $response->getBody()->write(BODY_CROSS_TIER_API_MISMATCH);
                        break;
                    }
                    if (!defined('AMMONLY_APP_PROFILE')) {
                        define('AMMONLY_APP_PROFILE', $info['profile']);
                    }
                    $request = $request->withUri($request->getUri()->withPath($subPath))
                        ->withAttribute('base_path', $prefix)
                        ->withAttribute('tier', $info['profile']);
                    break;
                }
            }
        }

        if (!$matchedTier && !isset($response)) {
            $envProfile = strtolower(trim((string) (
                $_SERVER['AMMONLY_APP_PROFILE']
                ?? $_ENV['AMMONLY_APP_PROFILE']
                ?? (getenv('AMMONLY_APP_PROFILE') ?: '')
            )));
            $inferredTier = $folderTierMap[$envProfile] ?? null;
            if (
                $inferredTier === null
                && preg_match($tierApiPrefixRegex, $safeRelPath, $m)
                && isset($folderTierMap[$m[1]])
            ) {
                $inferredTier = $folderTierMap[$m[1]];
            }

            if (
                $inferredTier !== null
                && preg_match($tierApiPrefixRegex, $safeRelPath, $apiMatch)
                && $apiMatch[1] !== $inferredTier['profile']
            ) {
                $response = $psr17Factory->createResponse(403)->withHeader('Content-Type', CONTENT_TYPE_JSON);
                $response->getBody()->write(BODY_CROSS_TIER_API_MISMATCH);
            } elseif ($inferredTier !== null) {
                $request = $request->withAttribute('tier', $inferredTier['profile']);
            }

            $isAsyncOrModal = $safeRelPath === '/htmx'
                || str_starts_with($safeRelPath, '/htmx/')
                || $safeRelPath === '/api'
                || str_starts_with($safeRelPath, '/api/')
                || str_starts_with($safeRelPath, '/assets/theme-tokens/')
                || strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest'
                || isset($request->getQueryParams()['modal']);

            if (!isset($response) && $inferredTier !== null && $isAsyncOrModal) {
                $matchedTier = true;
                if (!defined('AMMONLY_APP_PROFILE')) {
                    define('AMMONLY_APP_PROFILE', $inferredTier['profile']);
                }
                $baseAttr = $routingMode === 'subdomains' ? '' : ('/' . $inferredTier['profile']);
                $request = $request->withAttribute('base_path', $baseAttr)
                    ->withAttribute('tier', $inferredTier['profile']);
            }
        }

        if (!$matchedTier && !isset($response)) {
            if ($safeRelPath === '/install' || str_starts_with($safeRelPath, '/install/')) {
                $response = $psr17Factory->createResponse(404)->withHeader('Content-Type', CONTENT_TYPE_TEXT_PLAIN);
                $response->getBody()->write('404 Not Found');
            } else {
                $firstEnabled = array_key_first($folderTierMap) ?? AppTier::controlPlane()->folderName();
                $targetPrefix = $inferredTier !== null ? ('/' . $inferredTier['profile']) : ('/' . $firstEnabled);
                $isApiPath = $safeRelPath === '/api' || str_starts_with($safeRelPath, '/api/');
                if ($safeRelPath === '/' || $safeRelPath === ROUTE_DASHBOARD) {
                    $location = $targetPrefix . ROUTE_DASHBOARD . $querySuffix;
                    $response = $psr17Factory->createResponse(302)->withHeader('Location', $location);
                } elseif (!$isAssetsPath && !$isApiPath) {
                    $redirStatus = $request->getMethod() === 'POST' ? 307 : 302;
                    $location = $targetPrefix . $safeRelPath . $querySuffix;
                    $response = $psr17Factory->createResponse($redirStatus)->withHeader('Location', $location);
                }
            }
        }
    }

    if (!isset($response)) {
        $fastTokens = \App\Core\Template\Presentation\Web\TierThemeTokensCssController::tryServeFastPath(
            $rootDir,
            $request,
            $psr17Factory
        );
        if ($fastTokens !== null) {
            $response = $fastTokens;
        } else {
            $app = new ApplicationBootstrap($rootDir);
            $response = $app->handle($request);
        }
    }
}

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    (new SapiEmitter())->emit($response);
} else {
    $statusCode = $response->getStatusCode();
    $reasonPhrase = $response->getReasonPhrase();
    http_response_code($statusCode);
    if (PHP_SAPI !== 'cli') {
        header(sprintf('Status: %d %s', $statusCode, $reasonPhrase), true, $statusCode);
    }
    foreach ($response->getHeaders() as $name => $values) {
        foreach ($values as $value) {
            header(sprintf('%s: %s', $name, $value), false, $statusCode);
        }
    }
    $body = $response->getBody();
    if ($body->isSeekable()) {
        $body->rewind();
    }
    echo $body->getContents();
}
