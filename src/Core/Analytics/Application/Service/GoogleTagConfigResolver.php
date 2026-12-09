<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Analytics\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Analytics\Domain\Contract\GoogleTagSettingsProviderInterface;
use App\Core\Analytics\Domain\Model\GoogleTagConfig;
use App\Core\Cms\Domain\Contract\RichMediaIntegrationProviderInterface;
use App\Core\Cms\Infrastructure\Repository\SqlRichMediaIntegrationRepository;
use App\Core\Security\Http\IpAddressClassifier;
use App\Core\Security\Http\SsrfGuard;
use App\Shared\Http\SafeUriParser;

/**
 * Tier-agnostic resolver and validator for `GoogleTagConfig` across all tiers (`1..N`).
 *
 * Security Invariants:
 * - External `script_base_url` and `connect_origins` are resolved EXCLUSIVELY from administrator-governed
 *   sources (`#80 Integrations` `driver = 'google_tag'` or `#8 settings_parameters` via
 *   `GoogleTagSettingsProviderInterface`), NEVER from untrusted `#1081 layout_widgets` `params_json`.
 * - `consentMode` defaults fail-closed to `true` (Google Consent Mode v2 `denied` until user consent).
 */
final readonly class GoogleTagConfigResolver
{
    public function __construct(
        private ?GoogleTagSettingsProviderInterface $settingsProvider = null,
        private ?RichMediaIntegrationProviderInterface $integrationProvider = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function resolve(array $options): ?GoogleTagConfig
    {
        $trustedSource = $this->resolveTrustedIntegrationAndOptions($options);
        if ($trustedSource === null) {
            return null;
        }
        [$effective, $trustedBaseUrl, $trustedConnectRaw] = $trustedSource;

        $tagId = $this->extractEffectiveTagId($effective);
        $validatedBase = $tagId !== '' ? $this->validatePublicHttpsBaseUrl($trustedBaseUrl) : null;
        if ($tagId === '' || $validatedBase === null) {
            return null;
        }

        $connectOrigins = $this->resolveValidatedConnectOrigins($trustedConnectRaw, $validatedBase['origin']);
        $mode = GoogleTagConfig::resolveMode($tagId, (string) ($effective['loader_mode'] ?? 'auto'));
        $dataLayer = GoogleTagConfig::sanitizeDataLayerName((string) ($effective['data_layer_name'] ?? 'dataLayer'));
        $consentMode = !array_key_exists('consent_mode', $effective) || $this->toBool($effective['consent_mode']);
        $renderNoscript = !array_key_exists('render_noscript', $effective)
            || $this->toBool($effective['render_noscript']);

        return new GoogleTagConfig(
            tagId: $tagId,
            mode: $mode,
            scriptBaseUrl: $validatedBase['base'],
            scriptOrigin: $validatedBase['origin'],
            connectOrigins: $connectOrigins,
            dataLayerName: $dataLayer,
            consentMode: $consentMode,
            renderNoscript: $renderNoscript,
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return array{0: array<string, mixed>, 1: string, 2: mixed}|null
     */
    private function resolveTrustedIntegrationAndOptions(array $options): ?array
    {
        $sanitizedWidgetOpts = $options;
        unset($sanitizedWidgetOpts['script_base_url'], $sanitizedWidgetOpts['connect_origins']);

        $explicitKey = $this->extractExplicitIntegrationKey($sanitizedWidgetOpts);
        if ($explicitKey !== '') {
            $validExplicit = ctype_digit($explicitKey) || strtolower($explicitKey) === 'google_tag';
            $integration = $validExplicit ? $this->findVerifiedGoogleTagIntegration($explicitKey) : null;

            return $integration !== null ? $this->mergeTrustedIntegration($sanitizedWidgetOpts, $integration) : null;
        }

        $activeDefaultInt = $this->findVerifiedGoogleTagIntegration('google_tag');
        if ($activeDefaultInt !== null) {
            return $this->mergeTrustedIntegration($sanitizedWidgetOpts, $activeDefaultInt);
        }

        $baseUrl = $this->settingsProvider?->googleTagScriptBaseUrl() ?? '';
        $connectRaw = $this->settingsProvider?->googleTagConnectOrigins() ?? '';

        return [$sanitizedWidgetOpts, $baseUrl, $connectRaw];
    }

    /** @return array<string, mixed>|null */
    private function findVerifiedGoogleTagIntegration(string $lookupKey): ?array
    {
        if ($this->integrationProvider === null) {
            return null;
        }
        $integration = $this->integrationProvider instanceof SqlRichMediaIntegrationRepository
            ? $this->integrationProvider->findActiveIntegration($lookupKey, ['google_tag'])
            : $this->integrationProvider->findActiveIntegration($lookupKey);
        if ($integration === null) {
            return null;
        }
        $rowDriver = strtolower(trim((string) ($integration['driver'] ?? '')));

        return ($rowDriver === '' || $rowDriver === 'google_tag') ? $integration : null;
    }

    /**
     * @param array<string, mixed> $widgetOpts
     * @param array<string, mixed> $integration
     * @return array{0: array<string, mixed>, 1: string, 2: mixed}
     */
    private function mergeTrustedIntegration(array $widgetOpts, array $integration): array
    {
        $intCfg = is_array($integration['config'] ?? null) ? $integration['config'] : [];
        $nonEmptyWidget = array_filter($widgetOpts, static fn(mixed $v): bool => $v !== null && $v !== '');
        $effective = array_merge($intCfg, $nonEmptyWidget, [
            'tag_id' => trim((string) ($widgetOpts['tag_id'] ?? '')) ?: (string) ($integration['api_key'] ?? ''),
        ]);
        $trustedBase = trim((string) ($integration['api_url'] ?? ''));
        if ($trustedBase === '') {
            $trustedBase = $this->settingsProvider?->googleTagScriptBaseUrl() ?? '';
        }
        $trustedConnect = $intCfg['connect_origins'] ?? ($this->settingsProvider?->googleTagConnectOrigins() ?? '');

        return [$effective, $trustedBase, $trustedConnect];
    }

    /** @param array<string, mixed> $options */
    private function extractExplicitIntegrationKey(array $options): string
    {
        $rawIntId = $options['integration_id'] ?? null;
        if (is_numeric($rawIntId) && (int) $rawIntId > 0) {
            return (string) (int) $rawIntId;
        }
        if (!empty($options['integration_driver']) && is_string($options['integration_driver'])) {
            return trim($options['integration_driver']);
        }

        return '';
    }

    /** @param array<string, mixed> $effective */
    private function extractEffectiveTagId(array $effective): string
    {
        $rawTagInput = trim((string) ($effective['tag_id'] ?? $effective['container_id'] ?? ''));
        if ($rawTagInput === '') {
            $rawTagInput = trim((string) ($effective['content_html'] ?? $effective['html'] ?? ''));
        }

        return GoogleTagConfig::extractTagId($rawTagInput);
    }

    /**
     * @return list<string>
     */
    private function resolveValidatedConnectOrigins(mixed $rawConnect, string $scriptOrigin): array
    {
        $origins = [$scriptOrigin => $scriptOrigin];
        $candidates = [];
        if (is_array($rawConnect)) {
            $candidates = array_map('strval', $rawConnect);
        } elseif (is_string($rawConnect) && trim($rawConnect) !== '') {
            $candidates = preg_split('/[\s,]+/', trim($rawConnect)) ?: [];
        }

        foreach ($candidates as $candidate) {
            $validated = $this->validatePublicHttpsBaseUrl($candidate);
            if ($validated !== null) {
                $origins[$validated['origin']] = $validated['origin'];
            }
        }

        return array_values($origins);
    }

    /** @return array{base: string, origin: string}|null */
    public function validatePublicHttpsBaseUrl(string $rawUrl): ?array
    {
        $trimmed = rtrim(trim($rawUrl), '/');
        $parsed = $trimmed !== '' ? SafeUriParser::parse($trimmed) : null;
        $scheme = $parsed !== null ? strtolower((string) ($parsed->scheme ?? '')) : '';
        $host = $parsed !== null ? strtolower((string) ($parsed->host ?? '')) : '';
        if (
            $parsed === null
            || $scheme !== 'https'
            || $host === ''
            || $parsed->hasCredentials()
            || $parsed->query !== null
            || $parsed->fragment !== null
            || IpAddressClassifier::isLocalHostname($host)
            || IpAddressClassifier::isCloudMetadataTarget($host)
            || (filter_var($host, FILTER_VALIDATE_IP) !== false && !SsrfGuard::isPublicIp($host))
            || preg_match('/^[a-z0-9.-]+$/', $host) !== 1
        ) {
            return null;
        }
        $port = $parsed->port !== null ? ':' . $parsed->port : '';
        $path = rtrim((string) ($parsed->path ?? ''), '/');
        if ($path !== '' && preg_match('#^/[A-Za-z0-9/_-]+$#', $path) !== 1) {
            return null;
        }

        $origin = 'https://' . $host . $port;

        return ['base' => $origin . $path, 'origin' => $origin];
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }

        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}
