<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Importer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Service\StorefrontColorTokenResolver;
use SimpleXMLElement;

/**
 * Parses and validates shell template package manifests (`templateDetails.xml` via `LIBXML_NONET`, zero XXE)
 * and asset definitions (`template.asset.json` / `assets.json`), rejecting external frameworks and CDNs.
 */
final readonly class TemplateManifestAndAssetParser
{
    private const array BLOCKED_FRAMEWORKS = ['helix', 't4framework', 'system_t4', 'gantry', 'astroid', 'warp'];
    private const string EXTERNAL_URI_RX = '#^(?:https?:|//|javascript:|vbscript:|data:text/html)#i';
    private const string MEDIA_DEST_RX = '/^[a-zA-Z0-9_-]+(?:\/[a-zA-Z0-9_-]+)*$/';
    public const array RESERVED_THEME_SLUGS = [
        'tabler', 'wcag', 'themes', 'default', 'shop', 'authenticated',
        'guest', 'login', 'storefront', 'panel', 'helpdesk', 'crm',
    ];

    /**
     * @return array{
     *     slug: string,
     *     name: string,
     *     version: string,
     *     description: string,
     *     media_destination: string,
     *     positions: list<string>,
     *     params_schema: list<array<string, mixed>>,
     *     default_params: array<string, mixed>
     * }
     */
    public function parseManifestXml(string $xmlContent, ?string $slugOverride = null): array
    {
        if (trim($xmlContent) === '') {
            throw new TemplatePackageImportException('Empty templateDetails.xml manifest.');
        }
        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xmlContent) === 1) {
            throw new TemplatePackageImportException('Disallowed XML DOCTYPE/ENTITY declaration in manifest.');
        }

        $prevInternal = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string(
                $xmlContent,
                SimpleXMLElement::class,
                LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOBLANKS
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevInternal);
        }

        if (!$xml instanceof SimpleXMLElement) {
            throw new TemplatePackageImportException('Malformed XML in templateDetails.xml.');
        }
        $extType = strtolower(trim((string) ($xml['type'] ?? 'template')));
        if ($extType !== 'template') {
            throw new TemplatePackageImportException('Unsupported template package extension type: ' . $extType);
        }

        $this->assertNoProprietaryFramework($xmlContent);

        $rawName = trim((string) ($xml->name ?? ''));
        if ($rawName === '') {
            throw new TemplatePackageImportException('Missing <name> in templateDetails.xml.');
        }
        $slug = $this->sanitizeSlug($slugOverride !== null && trim($slugOverride) !== '' ? $slugOverride : $rawName);
        $version = $this->sanitizeVersion((string) ($xml->version ?? '1.0.0'));
        $description = mb_substr(trim(strip_tags((string) ($xml->description ?? ''))), 0, 500);
        $mediaDest = isset($xml->media['destination']) ? trim((string) $xml->media['destination']) : '';
        if ($mediaDest !== '' && preg_match(self::MEDIA_DEST_RX, trim($mediaDest, '/')) !== 1) {
            throw new TemplatePackageImportException('Unsafe <media destination="..."> path in templateDetails.xml.');
        }
        $positions = $this->extractPositions($xml);
        [$schema, $defaults] = $this->extractConfigFields($xml);

        return [
            'slug'              => $slug,
            'name'              => $this->humanizeTemplateName($rawName),
            'version'           => $version,
            'description'       => $description,
            'media_destination' => $mediaDest,
            'positions'         => $positions,
            'params_schema'     => $schema,
            'default_params'    => $defaults,
        ];
    }

    /**
     * @return array{css_files: list<string>, js_files: list<string>, uses_fontawesome: bool}
     */
    public function parseAssetJson(string $jsonContent): array
    {
        if (trim($jsonContent) === '') {
            return ['css_files' => [], 'js_files' => [], 'uses_fontawesome' => false];
        }
        $decoded = json_decode($jsonContent, true);
        if (!is_array($decoded)) {
            throw new TemplatePackageImportException('Invalid JSON in template asset manifest.');
        }

        $assets = is_array($decoded['assets'] ?? null) ? $decoded['assets'] : [];
        $css = [];
        $js = [];
        $usesFa = false;
        foreach ($assets as $asset) {
            if (is_array($asset)) {
                $this->collectSingleAsset($asset, $css, $js, $usesFa);
            }
        }

        return [
            'css_files'        => array_values(array_unique($css)),
            'js_files'         => array_values(array_unique($js)),
            'uses_fontawesome' => $usesFa,
        ];
    }

    /**
     * @param array<string, mixed> $asset
     * @param list<string> $css
     * @param list<string> $js
     */
    private function collectSingleAsset(array $asset, array &$css, array &$js, bool &$usesFa): void
    {
        $deps = is_array($asset['dependencies'] ?? null) ? $asset['dependencies'] : [];
        $hasFaDep = array_any(
            $deps,
            static fn(mixed $d): bool => is_string($d) && str_contains(strtolower($d), 'fontawesome')
        );
        if ($hasFaDep) {
            $usesFa = true;
        }
        $uri = is_string($asset['uri'] ?? null) ? trim($asset['uri']) : '';
        if ($uri === '') {
            return;
        }
        if (preg_match(self::EXTERNAL_URI_RX, $uri) === 1) {
            throw new TemplatePackageImportException('External CDN/URL rejected in template asset manifest: ' . $uri);
        }
        $type = strtolower(trim((string) ($asset['type'] ?? '')));
        $cleanUri = ltrim($uri, '/');
        if ($type === 'style' && str_ends_with(strtolower($cleanUri), '.css')) {
            $css[] = $cleanUri;
        } elseif ($type === 'script' && str_ends_with(strtolower($cleanUri), '.js')) {
            $js[] = $cleanUri;
        }
    }

    private function assertNoProprietaryFramework(string $xmlContent): void
    {
        $lower = strtolower($xmlContent);
        foreach (self::BLOCKED_FRAMEWORKS as $fw) {
            if (str_contains($lower, $fw)) {
                throw new TemplatePackageImportException(
                    'External theme framework dependencies are not supported; use standalone HTML/Twig layouts.'
                );
            }
        }
    }

    /** @return list<string> */
    private function extractPositions(SimpleXMLElement $xml): array
    {
        $positions = [];
        if (isset($xml->positions->position)) {
            foreach ($xml->positions->position as $posNode) {
                $code = strtolower(trim((string) $posNode));
                if ($code !== '' && preg_match('/^[a-z0-9_-]{1,64}$/', $code) === 1) {
                    $positions[] = $code;
                }
            }
        }
        return $positions !== []
            ? array_values(array_unique($positions))
            : ['topbar', 'menu', 'sidebar-left', 'footer'];
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    private function extractConfigFields(SimpleXMLElement $xml): array
    {
        $schema = [];
        $defaults = [];
        $fieldNodes = $xml->xpath('//config/fields[@name="params"]//field') ?: [];

        foreach ($fieldNodes as $field) {
            $name = trim((string) ($field['name'] ?? ''));
            $fieldType = strtolower(trim((string) ($field['type'] ?? 'text')));
            if ($name === '' || in_array($fieldType, ['spacer', 'note', 'hidden', 'subform'], true)
                || preg_match('/^\w{1,64}$/', $name) !== 1
            ) {
                continue;
            }
            $label = $this->humanizeFieldLabel((string) ($field['label'] ?? $name), $name);
            $rawDefault = trim((string) ($field['default'] ?? ''));
            $mapped = $this->mapFieldDefinition($field, $name, $fieldType, $label, $rawDefault);
            $schema[] = $mapped['schema'];
            $defaults[$name] = $mapped['default'];
            $this->mapCanonicalStyleKeys($name, $mapped['default'], $defaults);
        }

        return [$schema, $defaults];
    }

    /**
     * @return array{schema: array<string, mixed>, default: mixed}
     */
    private function mapFieldDefinition(
        SimpleXMLElement $field,
        string $name,
        string $fieldType,
        string $label,
        string $rawDefault,
    ): array {
        if ($fieldType === 'color') {
            $hex = StorefrontColorTokenResolver::normalizeHexColor($rawDefault) ?? '';
            return [
                'schema'  => ['name' => $name, 'type' => 'color', 'label' => $label, 'default' => $hex],
                'default' => $hex,
            ];
        }
        $options = $this->extractFieldOptions($field);
        $isBoolRadio = $fieldType === 'radio'
            && count($options) === 2
            && in_array($options[0][0], ['0', '1'], true)
            && in_array($options[1][0], ['0', '1'], true);
        if ($isBoolRadio || $fieldType === 'checkbox') {
            $boolVal = $rawDefault === '1' || strtolower($rawDefault) === 'true';
            return [
                'schema'  => ['name' => $name, 'type' => 'boolean', 'label' => $label, 'default' => $boolVal],
                'default' => $boolVal,
            ];
        }

        $schemaEntry = ($options !== [] || $fieldType === 'list')
            ? ['name' => $name, 'type' => 'select', 'label' => $label, 'options' => $options, 'default' => $rawDefault]
            : ['name' => $name, 'type' => 'text', 'label' => $label, 'default' => $rawDefault];

        return ['schema' => $schemaEntry, 'default' => $rawDefault];
    }

    /** @return list<array{0: string, 1: string}> */
    private function extractFieldOptions(SimpleXMLElement $field): array
    {
        $options = [];
        if (isset($field->option)) {
            foreach ($field->option as $opt) {
                $val = trim((string) ($opt['value'] ?? ''));
                $options[] = [$val, $this->humanizeFieldLabel(trim((string) $opt), $val)];
            }
        }

        return $options;
    }

    /** @param array<string, mixed> $defaults */
    private function mapCanonicalStyleKeys(string $name, mixed $val, array &$defaults): void
    {
        $lower = strtolower($name);
        if ($lower === 'stickyheader') {
            $defaults['sticky_header'] = (bool) $val;
        } elseif ($lower === 'fluidcontainer') {
            $defaults['fluid_container'] = (bool) $val;
        } elseif (in_array($lower, ['brandcolor', 'primarycolor'], true) && is_string($val) && $val !== '') {
            $defaults['color_primary'] = $val;
        }
    }

    public function sanitizeSlug(string $raw): string
    {
        $clean = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '_', trim($raw)));
        $clean = (string) preg_replace('/^(?:tpl_|imported_|theme_)+/', '', trim($clean, '_-'));
        if ($clean === '' || self::isReservedThemeSlug($clean)) {
            $clean = 'custom_' . ($clean !== '' ? $clean : 'tpl');
        }

        return substr($clean, 0, 48);
    }

    public static function isReservedThemeSlug(string $slug): bool
    {
        $normalized = strtolower(trim($slug));

        return in_array($normalized, self::RESERVED_THEME_SLUGS, true)
            || str_starts_with($normalized, 'storefront_');
    }

    private function sanitizeVersion(string $raw): string
    {
        $clean = trim($raw);
        return preg_match('/^\d+(?:\.[\w-]+){0,3}$/', $clean) === 1 ? $clean : '1.0.0';
    }

    private function humanizeTemplateName(string $raw): string
    {
        $clean = (string) preg_replace('/^tpl_/i', '', trim($raw));
        return ucwords(str_replace(['_', '-'], ' ', $clean));
    }

    private function humanizeFieldLabel(string $raw, string $fallback): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || preg_match('/^[A-Z]{2,24}(?:_[A-Z0-9]+)*$/', $trimmed) === 1) {
            $rx = '/^(?:TPL_[A-Z0-9_]+_|THEME_[A-Z0-9_]+_|GLOBAL_)/';
            $base = (string) preg_replace($rx, '', $trimmed ?: $fallback);
            return ucwords(strtolower(str_replace('_', ' ', $base !== '' ? $base : $fallback)));
        }

        return $trimmed;
    }
}
