<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;

/**
 * Loads canonical FA(3) XML node mappings, schema attributes, and XSD location from configuration.
 *
 * Note: The bundled `resources/schemas/ksef/FA_3_v1-0E.xsd` is an intentionally self-contained offline
 * validation subset (`LIBXML_NONET`, zero external `xs:import` network fetches) matching Ammonly's draft
 * FA(3) skeleton while outbound production KSeF communication remains hard-blocked.
 */
final class Fa3SchemaRegistry
{
    /** @var array<string, mixed>|null */
    private ?array $loadedMap = null;

    public function __construct(
        private readonly ?string $projectRoot = null,
    ) {
    }

    public function namespaceUri(): string
    {
        $schema = $this->map()['schema'] ?? [];

        return is_array($schema) ? (string) ($schema['namespace'] ?? '') : '';
    }

    /**
     * @return array<string, string>
     */
    public function schemaMeta(): array
    {
        $raw = $this->map()['schema'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $meta = [];
        foreach ($raw as $key => $value) {
            $meta[(string) $key] = (string) $value;
        }

        return $meta;
    }

    /**
     * @return array<string, mixed>
     */
    public function securityRules(): array
    {
        $raw = $this->map()['security'] ?? [];

        return is_array($raw) ? $raw : [];
    }

    public function node(string $logicalKey): string
    {
        $nodes = $this->map()['nodes'] ?? [];
        if (!is_array($nodes) || !isset($nodes[$logicalKey])) {
            throw new InvoiceDomainException(sprintf('Unknown FA(3) logical node key "%s".', $logicalKey));
        }

        return (string) $nodes[$logicalKey];
    }

    public function xsdFilePath(): string
    {
        $meta = $this->schemaMeta();
        $relative = $meta['xsd_relative_path'] ?? 'resources/schemas/ksef/FA_3_v1-0E.xsd';

        return $this->resolveRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    /**
     * @return array<string, mixed>
     */
    private function map(): array
    {
        if ($this->loadedMap !== null) {
            return $this->loadedMap;
        }

        $path = $this->resolveRoot() . DIRECTORY_SEPARATOR
            . 'resources' . DIRECTORY_SEPARATOR . 'schemas' . DIRECTORY_SEPARATOR
            . 'ksef' . DIRECTORY_SEPARATOR . 'fa3_schema_map.json';
        if (!is_file($path)) {
            throw new InvoiceDomainException('FA(3) schema mapping file is missing: ' . $path);
        }

        $raw = (string) file_get_contents($path);
        $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        $this->loadedMap = is_array($decoded) ? $decoded : [];

        return $this->loadedMap;
    }

    private function resolveRoot(): string
    {
        return $this->projectRoot !== null && $this->projectRoot !== ''
            ? rtrim($this->projectRoot, '/\\')
            : dirname(__DIR__, 7);
    }
}
