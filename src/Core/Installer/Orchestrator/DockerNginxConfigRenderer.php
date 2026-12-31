<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Orchestrator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\InstallBlueprintDto;
use App\Core\Installer\Service\DockerTierManifestResolver;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use ReflectionProperty;

/**
 * Renders Nginx TLS ingress configuration (`nginx-gateway.generated.conf`) scoped to enabled tiers
 * and configured routing mode (`paths` or `subdomains`), ensuring every configured tier host
 * redirects cleanly from HTTP port 80 to HTTPS without trusting raw `$host`.
 */
final readonly class DockerNginxConfigRenderer
{
    private DockerTierManifestResolver $tierResolver;
    private NginxRateLimitPolicy $rateLimits;

    public function __construct(?DockerTierManifestResolver $tierResolver = null)
    {
        $this->tierResolver = $tierResolver ?? new DockerTierManifestResolver();
        $this->rateLimits = new NginxRateLimitPolicy();
    }

    /** @param array<string, mixed> $tlsMeta @param array<string, string> $envVars */
    public function render(InstallBlueprintDto $blueprint, array $tlsMeta, array $envVars = []): string
    {
        $tiers = $blueprint->enabledTiers;
        $certPath = (string) ($tlsMeta['container_cert_path'] ?? '/etc/ammonly/tls/fullchain.pem');
        $keyPath = (string) ($tlsMeta['container_key_path'] ?? '/etc/ammonly/tls/privkey.pem');
        $firstTier = isset($tiers[0]) ? DockerTierManifestResolver::assertSafeTierIdentifier($tiers[0]) : 'panel';
        $defaultPool = 'php_' . $firstTier;
        $acme = "        location /.well-known/acme-challenge/ { root /var/www/certbot; allow all; }\n";

        $upstreams = [];
        $uriMaps = [];
        foreach ($tiers as $rawTier) {
            $desc = $this->tierResolver->resolveOrFallback($rawTier);
            $tier = $desc->name;
            $upstreams[] = "    upstream php_{$tier} {\n        server app_{$tier}:9000;\n        keepalive 16;\n    }";
            $uriMaps[] = $this->renderTierUriMapLine($tier, $desc->routeSegment);
            $prefixToken = rtrim($desc->prefix, '_') ?: ('t' . $desc->id);
            $uriMaps[] = "        ~^/assets/theme-tokens/{$prefixToken}-\\d+- php_{$tier};";
        }

        $httpRedirects = $this->renderPort80RedirectBlocks($blueprint, $acme);
        $rawFwd = strtolower(trim(
            $envVars['TRUST_FORWARDED_HEADER'] ?? $envVars['AMMONLY_TRUST_FORWARDED_HEADER'] ?? ''
        ));
        $trustFwd = in_array($rawFwd, ['1', 'true', 'yes', 'on'], true);
        $serverBlocks = $blueprint->routingMode === InstallBlueprintDto::ROUTING_SUBDOMAINS
            ? $this->renderSubdomainServers($blueprint, $trustFwd)
            : $this->renderSingleDomainServer($blueprint, null, $trustFwd);
        $defaultBodyMb = $this->rateLimits->defaultMaxBodySizeMb();

        return "user nginx;\nworker_processes auto;\npid /var/run/nginx.pid;\n"
            . "error_log /var/log/nginx/error.log warn;\nevents { worker_connections 2048; }\nhttp {\n"
            . "    include /etc/nginx/mime.types;\n    default_type application/octet-stream;\n"
            . "    server_tokens off;\n    ignore_invalid_headers on;\n"
            . "    fastcgi_hide_header Strict-Transport-Security;\n"
            . "    fastcgi_hide_header X-Content-Type-Options;\n"
            . "    fastcgi_hide_header X-Permitted-Cross-Domain-Policies;\n"
            . "    client_max_body_size {$defaultBodyMb}M;\n"
            . $this->renderRealIpDirectives($envVars)
            . $this->rateLimits->renderZones()
            . $this->renderCompressionDirectives()
            . $this->renderTierCookieSanitizerMaps($tiers)
            . implode("\n", $upstreams) . "\n"
            . "    map \$request_uri \$effective_backend {\n" . implode("\n", $uriMaps) . "\n"
            . "        default {$defaultPool};\n    }\n"
            . $httpRedirects
            . "    server {\n        listen 80 default_server;\n        server_name _;\n{$acme}"
            . "        location / { return 444; }\n    }\n"
            . "    ssl_protocols TLSv1.2 TLSv1.3;\n"
            . "    ssl_ecdh_curve X25519MLKEM768:X25519:secp384r1:secp256r1;\n"
            . "    ssl_certificate {$certPath};\n"
            . "    ssl_certificate_key {$keyPath};\n"
            . "    server {\n        listen 443 ssl default_server;\n        http2 on;\n        server_name _;\n"
            . "        location / { return 444; }\n    }\n"
            . $serverBlocks . "}\n";
    }

    /** @param array<string, string> $envVars */
    private function renderRealIpDirectives(array $envVars): string
    {
        $trustedProxies = ClientIpResolver::parseTrustedProxiesList($envVars['AMMONLY_TRUSTED_PROXIES'] ?? '');
        if ($trustedProxies === []) {
            return '';
        }

        $lines = array_map(
            static fn(string $entry): string => "    set_real_ip_from {$entry};\n",
            $trustedProxies
        );

        return implode('', $lines)
            . '    real_ip_header ' . ClientIpResolver::HEADER_FORWARDED_FOR . ";\n"
            . "    real_ip_recursive on;\n";
    }

    private function renderCompressionDirectives(): string
    {
        return "    gzip on;\n    gzip_vary on;\n    gzip_proxied any;\n    gzip_comp_level 6;\n"
            . "    gzip_min_length 256;\n"
            . "    gzip_types text/plain text/css text/xml application/json application/javascript\n"
            . "               application/xml application/xml+rss application/atom+xml image/svg+xml font/woff2;\n";
    }

    private function renderTierUriMapLine(string $tier, string $routeSegment): string
    {
        $patterns = array_values(array_unique([$routeSegment, $tier, 'api/v1/' . $routeSegment, 'api/v1/' . $tier]));

        return '        ~^/(' . implode('|', $patterns) . ")(/|\\?|$) php_{$tier};";
    }

    /** @param list<string> $tiers */
    private function renderTierCookieSanitizerMaps(array $tiers): string
    {
        $enabled = array_values(array_unique(array_map(
            static fn(string $raw): string => DockerTierManifestResolver::assertSafeTierIdentifier($raw),
            $tiers
        )));
        $allKnown = array_values(array_unique([
            ...$enabled,
            ...array_keys($this->tierResolver->discoverAll()),
            ...TierRegistry::names(),
        ]));
        $maps = '';
        $forwardEntries = '';

        foreach ($enabled as $target) {
            $safeTarget = str_replace('-', '_', $target);
            $foreign = array_values(array_filter($allKnown, static fn(string $t): bool => $t !== $target));
            $foreignCookies = $this->collectForeignSessionCookieNames($foreign, $target);
            $maps .= $this->renderSingleTierCookieMapChain($safeTarget, $foreignCookies);
            $forwardEntries .= "        php_{$target} \${$safeTarget}_sanitized_cookie;\n";
        }

        return $maps
            . "    map \$effective_backend \$forwarded_http_cookie {\n"
            . $forwardEntries
            . "        default  \$http_cookie;\n    }\n";
    }

    /** @param list<string> $foreignTiers @return list<string> */
    private function collectForeignSessionCookieNames(array $foreignTiers, string $targetTier): array
    {
        $prop = new ReflectionProperty($this->tierResolver, 'rootDir');
        $rawRoot = $prop->getValue($this->tierResolver);
        $rootDir = is_string($rawRoot) && trim($rawRoot) !== '' ? $rawRoot : null;
        $physical = $rootDir !== null ? TierRegistry::discoverPhysical($rootDir) : [];
        $targetCookies = $this->resolveTierSessionCookieBases($targetTier, $physical, $rootDir);
        $cookies = [];
        foreach ($foreignTiers as $foreign) {
            foreach ($this->resolveTierSessionCookieBases($foreign, $physical, $rootDir) as $cookieBase) {
                if (!in_array($cookieBase, $targetCookies, true)) {
                    $cookies[] = $cookieBase;
                }
            }
        }
        return array_values(array_unique($cookies));
    }

    /** @param array<string, \App\Core\Tier\Domain\Model\TierDescriptor> $physical @return list<string> */
    private function resolveTierSessionCookieBases(string $tier, array $physical, ?string $rootDir): array
    {
        $desc = $physical[$tier] ?? TierRegistry::descriptor($tier, $rootDir);
        $raw = $desc !== null ? trim($desc->sessionCookie) : '';
        $base = str_starts_with($raw, '__Host-') ? substr($raw, 7) : $raw;
        $names = ($base !== '' && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $base) === 1) ? [$base] : [];
        $names[] = "ammonly_{$tier}_sess";
        return array_values(array_unique($names));
    }

    /** @param list<string> $foreignCookies */
    private function renderSingleTierCookieMapChain(string $safeTarget, array $foreignCookies): string
    {
        $out = '';
        $prevVar = '$http_cookie';
        $lastIdx = count($foreignCookies) - 1;
        foreach ($foreignCookies as $idx => $cookie) {
            $midVar = "\$ck_{$safeTarget}_{$idx}a";
            $nextVar = $idx === $lastIdx ? "\${$safeTarget}_sanitized_cookie" : "\$ck_{$safeTarget}_{$idx}";
            $lead = "        '~^\\s*(?:__Host-)?{$cookie}=[^;]*(?:;\\s*(.*))?\$' \"\$1\";\n";
            $tail = "        '~^(.*?)(?:;\\s*(?:__Host-)?{$cookie}=[^;]*)+(.*)\$' \"\$1\$2\";\n";
            $out .= "    map {$prevVar} {$midVar} {\n{$lead}{$tail}        default {$prevVar};\n    }\n"
                . "    map {$midVar} {$nextVar} {\n{$lead}{$tail}        default {$midVar};\n    }\n";
            $prevVar = $nextVar;
        }
        return $out;
    }

    private function renderPort80RedirectBlocks(InstallBlueprintDto $blueprint, string $acme): string
    {
        $blocks = [];
        foreach ($this->collectCanonicalHttpHosts($blueprint) as $host) {
            $blocks[] = "    server {\n        listen 80;\n        server_name {$host};\n{$acme}"
                . "        location / { return 301 https://\$server_name\$request_uri; }\n    }\n";
        }
        return implode('', $blocks);
    }

    /** @return list<string> */
    private function collectCanonicalHttpHosts(InstallBlueprintDto $blueprint): array
    {
        $hosts = [];
        $baseHost = $blueprint->baseDomain ?: 'localhost';
        if ($blueprint->routingMode === InstallBlueprintDto::ROUTING_SUBDOMAINS) {
            foreach ($blueprint->enabledTiers as $rawTier) {
                $tier = DockerTierManifestResolver::assertSafeTierIdentifier($rawTier);
                $tierHost = $blueprint->tierDomains[$tier] ?? ($tier . '.' . $baseHost);
                $clean = (string) preg_replace('/:\d+$/', '', trim($tierHost));
                if ($clean !== '') {
                    $hosts[] = $clean;
                }
            }
        }
        $cleanBase = (string) preg_replace('/:\d+$/', '', trim($baseHost));
        if ($cleanBase !== '') {
            $hosts[] = $cleanBase;
        }

        return array_values(array_unique($hosts));
    }

    private function renderSingleDomainServer(
        InstallBlueprintDto $blueprint,
        ?string $explicitServerNames = null,
        bool $trustForwarded = false,
    ): string {
        $baseName = $blueprint->baseDomain ?: 'localhost';
        $serverNames = $explicitServerNames ?? ($baseName === 'ingress' ? 'ingress' : "{$baseName} ingress");

        return "    server {\n"
            . "        listen 443 ssl;\n        http2 on;\n"
            . "        server_name {$serverNames};\n"
            . "        root /var/www/html/public;\n        index index.php;\n        autoindex off;\n"
            . $this->renderSecurityHeaders()
            . $this->renderThemeTokensLocation()
            . $this->renderStaticAssetsLocation()
            . $this->renderMaintenanceShieldLocation()
            . $this->renderUploadsLocation()
            . $this->renderRateLimitedLocations($blueprint)
            . "        location = / { try_files /portal.html /index.php?\$query_string; }\n"
            . "        location / { try_files \$uri /index.php?\$query_string; }\n"
            . $this->renderFastCgiLocations('$effective_backend', '', $trustForwarded)
            . "    }\n";
    }

    private function renderSubdomainServers(InstallBlueprintDto $blueprint, bool $trustForwarded = false): string
    {
        $blocks = [];
        foreach ($blueprint->enabledTiers as $rawTier) {
            $tier = DockerTierManifestResolver::assertSafeTierIdentifier($rawTier);
            $domain = $blueprint->tierDomains[$tier] ?? ($tier . '.' . $blueprint->baseDomain);
            $profileParam = "            fastcgi_param AMMONLY_APP_PROFILE {$tier};\n";
            $blocks[] = "    server {\n"
                . "        listen 443 ssl;\n        http2 on;\n"
                . "        server_name {$domain};\n"
                . "        root /var/www/html/public;\n        index index.php;\n        autoindex off;\n"
                . $this->renderSecurityHeaders()
                . $this->renderThemeTokensLocation()
                . $this->renderStaticAssetsLocation()
                . $this->renderMaintenanceShieldLocation()
                . $this->renderUploadsLocation()
                . $this->renderRateLimitedLocations($blueprint)
                . "        location / { try_files \$uri /index.php?\$query_string; }\n"
                . $this->renderFastCgiLocations("php_{$tier}", $profileParam, $trustForwarded)
                . "    }\n";
        }
        $blocks[] = $this->renderSingleDomainServer($blueprint, 'ingress', $trustForwarded);

        return implode('', $blocks);
    }

    private function renderRateLimitedLocations(InstallBlueprintDto $blueprint): string
    {
        $segments = [];
        foreach ($blueprint->enabledTiers as $rawTier) {
            $desc = $this->tierResolver->resolveOrFallback($rawTier);
            array_push($segments, $desc->routeSegment, $desc->name);
        }

        return $this->rateLimits->renderFrontControllerLocations($segments, '/index.php?$query_string');
    }

    /** User uploads are served as inert files: sandboxed, never framed, never sniffed. */
    private function renderUploadsLocation(): string
    {
        $csp = "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:;";

        return "        location ^~ /uploads/ {\n            location ~ /\\. { deny all; return 404; }\n"
            . "            add_header Content-Security-Policy \"{$csp}\" always;\n"
            . "            add_header Strict-Transport-Security \"max-age=31536000; includeSubDomains\" always;\n"
            . "            add_header X-Content-Type-Options \"nosniff\" always;\n"
            . "            add_header X-Permitted-Cross-Domain-Policies \"none\" always;\n"
            . "            add_header X-Frame-Options \"DENY\" always;\n"
            . "            add_header Referrer-Policy \"no-referrer\" always;\n"
            . "            try_files \$uri /index.php?\$query_string;\n        }\n";
    }

    private function renderThemeTokensLocation(): string
    {
        return "        location ^~ /assets/theme-tokens/ {\n            location ~ /\\. { deny all; return 404; }\n"
            . "            expires 365d;\n"
            . "            add_header Cache-Control \"public, max-age=31536000, no-transform, immutable\" always;\n"
            . $this->renderSecurityHeaderDirectives('            ')
            . "            access_log off;\n            try_files \$uri /index.php?\$query_string;\n        }\n";
    }

    private function renderStaticAssetsLocation(): string
    {
        return "        location /assets/ {\n            expires 365d;\n"
            . "            add_header Cache-Control \"public, max-age=31536000, no-transform, immutable\" always;\n"
            . $this->renderSecurityHeaderDirectives('            ')
            . "            access_log off;\n            try_files \$uri =404;\n        }\n";
    }

    private function renderFastCgiLocations(string $upstream, string $extraParam, bool $trustForwarded = false): string
    {
        $cookieVar = match (true) {
            $upstream === '$effective_backend' => '$forwarded_http_cookie',
            str_starts_with($upstream, 'php_') => '$' . str_replace('-', '_', substr($upstream, 4))
                . '_sanitized_cookie',
            default                            => '',
        };
        $cookieFilter = $cookieVar !== '' ? "            fastcgi_param HTTP_COOKIE {$cookieVar};\n" : '';
        $fwdParam = $trustForwarded
            ? "            fastcgi_param HTTP_FORWARDED \$http_forwarded;\n"
            : "            fastcgi_param HTTP_FORWARDED \"\";\n";
        $base = "            include fastcgi_params;\n{$cookieFilter}"
            . "            fastcgi_intercept_errors off;\n"
            . "            error_page 502 504 =503 /__ammonly_503.html;\n"
            . "            fastcgi_pass {$upstream};\n{$extraParam}"
            . "            fastcgi_param DOCUMENT_ROOT /var/www/html/public;\n"
            . "            fastcgi_param HTTP_PROXY \"\";\n"
            . "            fastcgi_param HTTP_TRANSFER_ENCODING \"\";\n{$fwdParam}"
            . "            fastcgi_param HTTP_X_CLIENT_CERT_FINGERPRINT \"\";\n";

        return "        location = /index.php {\n{$base}"
            . "            fastcgi_param SCRIPT_FILENAME /var/www/html/public/index.php;\n        }\n"
            . "        location = /w/gate.php {\n            "
            . $this->rateLimits->directive(NginxRateLimitPolicy::ZONE_GATE) . "\n{$base}"
            . "            fastcgi_param SCRIPT_FILENAME /var/www/html/public/w/gate.php;\n        }\n"
            . "        location ~ \\.php\$ { return 404; }\n";
    }

    private function renderMaintenanceShieldLocation(): string
    {
        return "        location = /__ammonly_503.html {\n"
            . "            internal;\n"
            . "            add_header Retry-After \"15\" always;\n"
            . "            add_header Cache-Control \"no-store, no-cache, must-revalidate\" always;\n"
            . "            try_files /assets/shared/maintenance-503.html =503;\n"
            . "        }\n";
    }

    private function renderSecurityHeaders(): string
    {
        $blocked = 'config|storage|src|vendor|profiles|database|bin|tests|\\.git|\\.agents';

        return $this->renderSecurityHeaderDirectives('        ')
            . "        location ~ /\\.(?!well-known) { deny all; access_log off; log_not_found off; }\n"
            . "        location ~ ^/({$blocked})/ { deny all; return 404; }\n";
    }

    private function renderSecurityHeaderDirectives(string $indent): string
    {
        return $indent . "add_header Strict-Transport-Security \"max-age=31536000; includeSubDomains\" always;\n"
            . $indent . "add_header X-Content-Type-Options \"nosniff\" always;\n"
            . $indent . "add_header X-Permitted-Cross-Domain-Policies \"none\" always;\n"
            . $indent . "add_header X-Frame-Options \"SAMEORIGIN\" always;\n"
            . $indent . "add_header Referrer-Policy \"strict-origin-when-cross-origin\" always;\n"
            . $indent . 'add_header Permissions-Policy'
            . ' "camera=(), microphone=(self), geolocation=(), payment=()" always;'
            . "\n";
    }
}
