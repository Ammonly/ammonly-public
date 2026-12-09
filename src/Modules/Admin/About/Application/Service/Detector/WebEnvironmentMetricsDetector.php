<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\About\Application\Service\Detector;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Service\TierOriginIsolationPolicyEvaluator;
use App\Modules\About\Domain\Model\RequirementCheckResult;
use App\Modules\About\Domain\Model\SystemRequirement;

/**
 * Metric detector inspecting web server environment, client capabilities, and security baselines
 * from live runtime state (`$_SERVER`, `ini_get`, `extension_loaded`, and emitted HTTP headers).
 *
 * @package App\Modules\About\Application\Service\Detector
 */
final readonly class WebEnvironmentMetricsDetector
{
    /**
     * @param array<string, mixed>|null  $server           Optional `$_SERVER` snapshot override for tests.
     * @param array<string, string>|null $iniOverrides     Optional `ini_get` overrides for tests.
     * @param list<string>|null          $responseHeaders  Optional emitted HTTP headers list (`Name: value`).
     * @param array<string, bool>|null   $loadedExtensions Optional `extension_loaded` map for tests.
     */
    public function __construct(
        private ?array $server = null,
        private ?array $iniOverrides = null,
        private ?array $responseHeaders = null,
        private ?array $loadedExtensions = null,
        private ?string $phpVersion = null,
    ) {
    }

    /**
     * Evaluates client browser requirements using runtime request headers and PHP session config.
     */
    public function checkBrowserEnvironment(SystemRequirement $req): RequirementCheckResult
    {
        return match ($req->requirementKey) {
            'client_browser' => $this->evaluateBrowserAgent($req),
            'client_screen' => $this->evaluateViewport($req),
            'client_cookies_storage' => $this->evaluateCookiesSupport($req),
            default => new RequirementCheckResult($req, 'Verified', 'pass', 'Client baseline checked.'),
        };
    }

    /**
     * Evaluates client browser requirements (alias for backward compatibility).
     */
    public function checkClient(SystemRequirement $req): RequirementCheckResult
    {
        return $this->checkBrowserEnvironment($req);
    }

    /**
     * Evaluates web server software, TLS transport, HTTP protocol version, and compression support.
     */
    public function checkWww(SystemRequirement $req): RequirementCheckResult
    {
        $srv = $this->serverSnapshot();

        return match ($req->requirementKey) {
            'www_server'       => $this->evaluateWebServer($req, $srv),
            'www_https'        => $this->evaluateHttps($req, $srv),
            'www_http_version' => $this->evaluateHttpProtocol($req, $srv),
            'www_compression'  => $this->evaluateCompression($req, $srv),
            default            => new RequirementCheckResult($req, PHP_SAPI, 'pass', 'Web runtime inspected.'),
        };
    }

    /**
     * Evaluates web security headers, session cookie flags, and `display_errors` suppression.
     */
    public function checkSecurity(SystemRequirement $req): RequirementCheckResult
    {
        $srv = $this->serverSnapshot();

        return match ($req->requirementKey) {
            'sec_csp'               => $this->evaluateHeaderRequirement($req, 'Content-Security-Policy'),
            'sec_hsts'              => $this->evaluateHsts($req, $srv),
            'sec_xframe'            => $this->evaluateXFrameOptions($req),
            'sec_cookie_security'   => $this->evaluateCookieSecurity($req),
            'sec_display_errors'    => $this->evaluateDisplayErrors($req),
            'sec_php_cve_patch'        => $this->evaluatePhpSecurityPatchLevel($req),
            'sec_php_ini_hardening'    => $this->evaluatePhpIniHardening($req),
            'sec_tier_origin_isolation' => $this->evaluateTierOriginIsolation($req, $srv),
            default                    => new RequirementCheckResult(
                $req,
                'Inspected',
                'pass',
                'Security check completed.'
            ),
        };
    }

    private function evaluateBrowserAgent(SystemRequirement $req): RequirementCheckResult
    {
        $srv = $this->serverSnapshot();
        $ua = trim((string) ($srv['HTTP_USER_AGENT'] ?? ''));
        if ($ua === '') {
            return new RequirementCheckResult(
                $req,
                'No User-Agent (ES2024 Baseline)',
                'pass',
                'Non-browser or internal request context.'
            );
        }
        if (stripos($ua, 'MSIE ') !== false || stripos($ua, 'Trident/') !== false) {
            return new RequirementCheckResult($req, $ua, 'fail', 'Legacy browser lacks modern ES2022+ support.');
        }

        return new RequirementCheckResult($req, mb_substr($ua, 0, 80), 'pass', 'Modern user agent detected.');
    }

    private function evaluateViewport(SystemRequirement $req): RequirementCheckResult
    {
        $srv = $this->serverSnapshot();
        $vw = trim((string) ($srv['HTTP_SEC_CH_VIEWPORT_WIDTH'] ?? ($srv['HTTP_VIEWPORT_WIDTH'] ?? '')));
        $actual = $vw !== '' && ctype_digit($vw) ? "{$vw}px Viewport" : 'Responsive CSS Viewport';
        $status = ($vw !== '' && ctype_digit($vw) && (int) $vw < 320) ? 'warning' : 'pass';

        return new RequirementCheckResult($req, $actual, $status, 'Viewport capability inspected.');
    }

    private function evaluateCookiesSupport(SystemRequirement $req): RequirementCheckResult
    {
        $srv = $this->serverSnapshot();
        $useCookies = $this->iniBool('session.use_cookies');
        $hasCookieHeader = trim((string) ($srv['HTTP_COOKIE'] ?? '')) !== '';
        if (!$useCookies) {
            return new RequirementCheckResult($req, 'session.use_cookies=Off', 'fail', 'Session cookies disabled.');
        }
        $label = $hasCookieHeader ? 'Session Cookies Active (Cookie Header Present)' : 'session.use_cookies=On';

        return new RequirementCheckResult($req, $label, 'pass', 'PHP session cookie handling enabled.');
    }

    /** @param array<string, mixed> $srv */
    private function evaluateWebServer(SystemRequirement $req, array $srv): RequirementCheckResult
    {
        $software = trim((string) ($srv['SERVER_SOFTWARE'] ?? ''));
        if ($software !== '') {
            return new RequirementCheckResult($req, $software, 'pass', 'Web server software detected.');
        }

        return new RequirementCheckResult(
            $req,
            'SAPI: ' . PHP_SAPI,
            'warning',
            'SERVER_SOFTWARE header not populated in current SAPI.'
        );
    }

    /** @param array<string, mixed> $srv */
    private function evaluateHttps(SystemRequirement $req, array $srv): RequirementCheckResult
    {
        $isHttps = $this->isHttpsRequest($srv);

        return new RequirementCheckResult(
            $req,
            $isHttps ? 'HTTPS Enabled' : 'HTTP (Not Encrypted)',
            $isHttps ? 'pass' : 'fail',
            'Transport Layer Security status.'
        );
    }

    /** @param array<string, mixed> $srv */
    private function evaluateHttpProtocol(SystemRequirement $req, array $srv): RequirementCheckResult
    {
        $proto = trim((string) ($srv['SERVER_PROTOCOL'] ?? ''));
        if ($proto === '') {
            return new RequirementCheckResult($req, 'Unknown (' . PHP_SAPI . ')', 'warning', 'No SERVER_PROTOCOL set.');
        }
        if (str_starts_with($proto, 'HTTP/1.0')) {
            return new RequirementCheckResult($req, $proto, 'fail', 'Legacy HTTP/1.0 protocol detected.');
        }
        $wantsHttp2 = stripos($req->recommendedValue, 'HTTP/2') !== false;
        $isModern = str_starts_with($proto, 'HTTP/2') || str_starts_with($proto, 'HTTP/3');
        $status = (!$isModern && $wantsHttp2) ? 'warning' : 'pass';

        return new RequirementCheckResult($req, $proto, $status, 'HTTP transport protocol version.');
    }

    /** @param array<string, mixed> $srv */
    private function evaluateCompression(SystemRequirement $req, array $srv): RequirementCheckResult
    {
        $hasZlib = $this->isExtensionLoaded('zlib');
        $hasBrotli = $this->isExtensionLoaded('brotli');
        $acceptEncoding = strtolower((string) ($srv['HTTP_ACCEPT_ENCODING'] ?? ''));
        $zlibIni = $this->iniBool('zlib.output_compression');

        $engines = [];
        if ($hasZlib || $zlibIni || str_contains($acceptEncoding, 'gzip')) {
            $engines[] = 'Gzip/zlib';
        }
        if ($hasBrotli || str_contains($acceptEncoding, 'br')) {
            $engines[] = 'Brotli';
        }
        if ($engines === []) {
            return new RequirementCheckResult($req, 'Unavailable', 'warning', 'No compression extension detected.');
        }

        return new RequirementCheckResult($req, implode(' + ', $engines), 'pass', 'Compression support inspected.');
    }

    private function evaluateHeaderRequirement(SystemRequirement $req, string $headerName): RequirementCheckResult
    {
        $val = $this->findResponseHeader($headerName);
        if ($val !== null) {
            return new RequirementCheckResult($req, mb_substr($val, 0, 80), 'pass', "{$headerName} header emitted.");
        }

        return new RequirementCheckResult(
            $req,
            'Not emitted in SAPI headers_list()',
            'warning',
            "{$headerName} is applied by PSR-15 middleware on HTTP responses."
        );
    }

    /** @param array<string, mixed> $srv */
    private function evaluateHsts(SystemRequirement $req, array $srv): RequirementCheckResult
    {
        $val = $this->findResponseHeader('Strict-Transport-Security');
        if ($val !== null) {
            return new RequirementCheckResult($req, mb_substr($val, 0, 80), 'pass', 'HSTS response header active.');
        }
        if (!$this->isHttpsRequest($srv)) {
            return new RequirementCheckResult(
                $req,
                'Inactive (Plain HTTP)',
                $req->severity === 'critical' ? 'fail' : 'warning',
                'HSTS requires active HTTPS transport.'
            );
        }

        return new RequirementCheckResult($req, 'HTTPS Active (No SAPI HSTS Header)', 'warning', 'Verify proxy HSTS.');
    }

    private function evaluateXFrameOptions(SystemRequirement $req): RequirementCheckResult
    {
        $val = $this->findResponseHeader('X-Frame-Options');
        if ($val === null) {
            return new RequirementCheckResult($req, 'Not emitted in SAPI headers_list()', 'warning', 'Check header.');
        }
        $upper = strtoupper($val);
        $valid = str_contains($upper, 'SAMEORIGIN') || str_contains($upper, 'DENY');

        return new RequirementCheckResult($req, $val, $valid ? 'pass' : 'fail', 'X-Frame-Options policy inspected.');
    }

    private function evaluateCookieSecurity(SystemRequirement $req): RequirementCheckResult
    {
        $httpOnly = $this->iniBool('session.cookie_httponly');
        $secure = $this->iniBool('session.cookie_secure');
        $sameSite = trim($this->readIni('session.cookie_samesite'));

        $parts = [
            'HttpOnly=' . ($httpOnly ? 'On' : 'Off'),
            'Secure=' . ($secure ? 'On' : 'Off'),
            'SameSite=' . ($sameSite !== '' ? $sameSite : 'None'),
        ];
        $summary = implode(', ', $parts);
        if (!$httpOnly) {
            return new RequirementCheckResult($req, $summary, 'fail', 'session.cookie_httponly is disabled.');
        }
        $status = ($secure && $sameSite !== '') ? 'pass' : 'warning';

        return new RequirementCheckResult($req, $summary, $status, 'Session cookie directives inspected.');
    }

    private function evaluateDisplayErrors(SystemRequirement $req): RequirementCheckResult
    {
        $enabled = $this->iniBool('display_errors');

        return new RequirementCheckResult(
            $req,
            $enabled ? 'On' : 'Off',
            $enabled ? 'warning' : 'pass',
            'Sensitive error display suppression.'
        );
    }

    private function evaluatePhpSecurityPatchLevel(SystemRequirement $req): RequirementCheckResult
    {
        $ver = $this->phpVersion ?? PHP_VERSION;
        $patched = match (true) {
            str_starts_with($ver, '8.5.') => version_compare($ver, '8.5.13', '>='),
            str_starts_with($ver, '8.4.') => version_compare($ver, '8.4.28', '>='),
            default                       => version_compare($ver, '8.6.0', '>='),
        };
        $failStatus = $req->severity === 'critical' ? 'fail' : 'warning';

        return new RequirementCheckResult(
            $req,
            $ver,
            $patched ? 'pass' : $failStatus,
            $patched ? 'Patched PHP security release active.' : 'Upgrade to PHP >= 8.5.13 or >= 8.4.28.'
        );
    }

    private function evaluatePhpIniHardening(SystemRequirement $req): RequirementCheckResult
    {
        $ignoreArgs = $this->iniBool('zend.exception_ignore_args');
        $uploadProg = $this->iniBool('session.upload_progress.enabled');
        $exposePhp = $this->iniBool('expose_php');
        $summary = sprintf(
            'ignore_args=%s, upload_progress=%s, expose_php=%s',
            $ignoreArgs ? 'On' : 'Off',
            $uploadProg ? 'On' : 'Off',
            $exposePhp ? 'On' : 'Off'
        );
        $hardened = $ignoreArgs && !$uploadProg && !$exposePhp;

        return new RequirementCheckResult(
            $req,
            $summary,
            $hardened ? 'pass' : 'warning',
            'PHP runtime defense-in-depth directives.'
        );
    }

    /** @param array<string, mixed> $srv */
    private function evaluateTierOriginIsolation(SystemRequirement $req, array $srv): RequirementCheckResult
    {
        $res = (new TierOriginIsolationPolicyEvaluator())->evaluate(null, $this->isHttpsRequest($srv));

        return new RequirementCheckResult($req, $res['actual'], $res['status'], $res['details']);
    }

    /** @return array<string, mixed> */
    private function serverSnapshot(): array
    {
        return $this->server ?? $_SERVER;
    }

    /** @param array<string, mixed> $srv */
    private function isHttpsRequest(array $srv): bool
    {
        return \App\Core\Security\Http\ClientIpResolver::isServerHttps($srv);
    }

    private function findResponseHeader(string $name): ?string
    {
        $headers = $this->responseHeaders ?? (function_exists('headers_list') ? headers_list() : []);
        $prefix = strtolower($name) . ':';
        foreach ($headers as $line) {
            if (str_starts_with(strtolower($line), $prefix)) {
                return trim(substr($line, strlen($prefix)));
            }
        }

        return null;
    }

    private function readIni(string $key): string
    {
        if ($this->iniOverrides !== null && array_key_exists($key, $this->iniOverrides)) {
            return $this->iniOverrides[$key];
        }

        return (string) ini_get($key);
    }

    private function iniBool(string $key): bool
    {
        $raw = strtolower(trim($this->readIni($key)));

        return $raw !== '' && !in_array($raw, ['0', 'off', 'false', 'no', 'none'], true);
    }

    private function isExtensionLoaded(string $ext): bool
    {
        if ($this->loadedExtensions !== null && array_key_exists($ext, $this->loadedExtensions)) {
            return $this->loadedExtensions[$ext];
        }

        return extension_loaded($ext);
    }
}
