<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ServerRequestInterface;

/**
 * Lightweight, zero-regex-backtracking parser for User-Agent, Client Hints, and Accept-Language headers.
 *
 * Classifies traffic into canonical device types (`desktop`, `mobile`, `tablet`, `bot`, `cli_api`, `unknown`),
 * browser families, OS families, and normalized primary BCP-47 language tags.
 *
 * @package App\Core\Security\Http
 */
final readonly class UserAgentTelemetryParser
{
    /** @var list<string> Lowercase substrings identifying automated crawlers and scanners. */
    private const array BOT_SIGNATURES = [
        'bot/', 'bot;', 'googlebot', 'bingbot', 'duckduckbot', 'baiduspider', 'yandexbot',
        'slurp', 'crawler', 'spider', 'facebookexternalhit', 'linkedinbot', 'embedly',
        'headlesschrome', 'lighthouse', 'uptimerobot', 'pingdom', 'gptbot', 'claudebot',
        'bytespider', 'petalbot', 'semrushbot', 'ahrefsbot', 'mj12bot', 'dotbot', 'applebot',
    ];

    /** @var list<string> Lowercase substrings identifying programmatic CLI/SDK HTTP clients. */
    private const array CLI_API_SIGNATURES = [
        'curl/', 'wget/', 'postmanruntime', 'insomnia/', 'python-requests', 'python-urllib',
        'go-http-client', 'guzzlehttp', 'okhttp/', 'axios/', 'node-fetch', 'undici',
        'api-client', 'ammonly-', 'libwww-perl', 'java/',
    ];

    public function parseRequest(ServerRequestInterface $request): ClientTelemetrySnapshot
    {
        return $this->parseHeaders(
            $request->getHeaderLine('User-Agent'),
            $request->getHeaderLine('Accept-Language'),
            $request->getHeaderLine('Sec-CH-UA-Mobile'),
            $request->getHeaderLine('Sec-CH-UA-Platform')
        );
    }

    /** @param array<string, mixed> $serverParams */
    public function parseServerParams(array $serverParams): ClientTelemetrySnapshot
    {
        return $this->parseHeaders(
            isset($serverParams['HTTP_USER_AGENT']) ? (string) $serverParams['HTTP_USER_AGENT'] : null,
            isset($serverParams['HTTP_ACCEPT_LANGUAGE']) ? (string) $serverParams['HTTP_ACCEPT_LANGUAGE'] : null,
            isset($serverParams['HTTP_SEC_CH_UA_MOBILE']) ? (string) $serverParams['HTTP_SEC_CH_UA_MOBILE'] : null,
            isset($serverParams['HTTP_SEC_CH_UA_PLATFORM']) ? (string) $serverParams['HTTP_SEC_CH_UA_PLATFORM'] : null
        );
    }

    public function parseHeaders(
        ?string $userAgent,
        ?string $acceptLanguage = null,
        ?string $chMobile = null,
        ?string $chPlatform = null,
    ): ClientTelemetrySnapshot {
        $ua = strtolower(trim((string) $userAgent));
        $lang = $this->normalizeAcceptLanguage($acceptLanguage);
        if ($ua === '' && trim((string) $chPlatform) === '') {
            return new ClientTelemetrySnapshot('unknown', 'Other', 'Other', $lang, false);
        }

        $isBot = $this->containsAny($ua, self::BOT_SIGNATURES);
        $isCliApi = !$isBot && ($ua === 'api-client' || $this->containsAny($ua, self::CLI_API_SIGNATURES));
        $osFamily = $this->detectOsFamily($ua, $chPlatform);
        $browserFamily = $this->detectBrowserFamily($ua, $isBot, $isCliApi);
        $deviceType = $this->detectDeviceType($ua, $chMobile, $isBot, $isCliApi);

        return new ClientTelemetrySnapshot(
            deviceType:     $deviceType,
            browserFamily:  $browserFamily,
            osFamily:       $osFamily,
            acceptLanguage: $lang,
            isBot:          $isBot
        );
    }

    private function detectDeviceType(string $ua, ?string $chMobile, bool $isBot, bool $isCliApi): string
    {
        return match (true) {
            $isBot => 'bot',
            $isCliApi => 'cli_api',
            $this->isTabletUserAgent($ua) => 'tablet',
            trim((string) $chMobile) === '?1' || $this->isMobileUserAgent($ua) => 'mobile',
            $ua !== '' => 'desktop',
            default => 'unknown',
        };
    }

    private function isTabletUserAgent(string $ua): bool
    {
        if ($this->containsAny($ua, ['ipad', 'tablet', 'playbook', 'kindle', 'silk/'])) {
            return true;
        }

        return str_contains($ua, 'android') && !str_contains($ua, 'mobile');
    }

    private function isMobileUserAgent(string $ua): bool
    {
        return $this->containsAny($ua, [
            'iphone', 'ipod', 'mobile', 'windows phone', 'iemobile', 'opera mini', 'opera mobi', 'blackberry',
        ]);
    }

    private function detectBrowserFamily(string $ua, bool $isBot, bool $isCliApi): string
    {
        if ($isBot) {
            return 'Bot';
        }
        if ($isCliApi) {
            return 'API';
        }

        return match (true) {
            $this->containsAny($ua, ['edg/', 'edgios/', 'edga/'])        => 'Edge',
            $this->containsAny($ua, ['opr/', 'opera/', 'opt/'])          => 'Opera',
            $this->containsAny($ua, ['firefox/', 'fxios/'])              => 'Firefox',
            $this->containsAny($ua, ['chrome/', 'crios/', 'chromium/'])  => 'Chrome',
            str_contains($ua, 'safari/') && !str_contains($ua, 'chrome') => 'Safari',
            $this->containsAny($ua, ['msie ', 'trident/'])               => 'IE',
            default                                                      => 'Other',
        };
    }

    private function detectOsFamily(string $ua, ?string $chPlatform): string
    {
        $hint = strtolower(trim((string) $chPlatform, " \t\n\r\0\x0B\"'"));
        if ($hint !== '') {
            $fromHint = $this->mapPlatformHint($hint);
            if ($fromHint !== null) {
                return $fromHint;
            }
        }

        return match (true) {
            str_contains($ua, 'android')                                           => 'Android',
            $this->containsAny($ua, ['iphone', 'ipad', 'ipod', 'cpu os '])         => 'iOS',
            str_contains($ua, 'windows')                                           => 'Windows',
            str_contains($ua, 'cros ')                                             => 'ChromeOS',
            $this->containsAny($ua, ['mac os x', 'macintosh'])                     => 'macOS',
            $this->containsAny($ua, ['linux', 'ubuntu', 'debian', 'x11', 'fedora']) => 'Linux',
            default                                                                => 'Other',
        };
    }

    private function mapPlatformHint(string $hint): ?string
    {
        return match ($hint) {
            'windows'                   => 'Windows',
            'macos', 'mac os x'         => 'macOS',
            'android'                   => 'Android',
            'ios'                       => 'iOS',
            'chrome os', 'chromeos'     => 'ChromeOS',
            'linux'                     => 'Linux',
            default                     => null,
        };
    }

    public function normalizeAcceptLanguage(?string $header): ?string
    {
        $raw = trim((string) $header);
        if ($raw === '') {
            return null;
        }

        $primarySegment = trim(explode(',', $raw, 2)[0]);
        $tag = trim(explode(';', $primarySegment, 2)[0]);
        if (preg_match('/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})?$/', $tag) !== 1) {
            return null;
        }

        $parts = explode('-', $tag, 2);
        $normalized = strtolower($parts[0]) . (isset($parts[1]) ? '-' . strtoupper($parts[1]) : '');

        return substr($normalized, 0, 16);
    }

    /** @param list<string> $needles */
    private function containsAny(string $haystack, array $needles): bool
    {
        return array_any($needles, static fn(string $needle): bool => str_contains($haystack, $needle));
    }
}
