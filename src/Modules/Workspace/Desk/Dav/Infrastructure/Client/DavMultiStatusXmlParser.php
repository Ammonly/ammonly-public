<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Dav\Domain\Model\DavResource;
use Sabre\Uri\InvalidUriException;
use Sabre\Xml\ParseException;
use Sabre\Xml\Reader as SabreXmlReader;
use Sabre\Xml\Service as SabreXmlService;

use function Sabre\Uri\normalize as normalizeUri;
use function Sabre\Uri\parse as parseUri;
use function Sabre\Uri\resolve as resolveUri;
use function Sabre\Uri\split as splitUri;
use function Sabre\Xml\Deserializer\keyValue as xmlKeyValue;

/**
 * Streaming WebDAV Multi-Status XML Deserializer & RFC 3986 URI Resolver.
 *
 * Deserializes CalDAV (RFC 4791) and CardDAV (RFC 6352) `207 Multi-Status` payloads via
 * `Sabre\Xml` (`XMLReader` Clark notation) and resolves relative / percent-encoded `<d:href>`
 * paths via `Sabre\Uri`.
 *
 * @package App\Modules\Workspace\Desk\Dav\Infrastructure\Client
 */
final readonly class DavMultiStatusXmlParser
{
    /**
     * Parses RFC 4918 / RFC 4791 Multi-Status XML payload into a UID-indexed `DavResource` map.
     *
     * @return array<string, DavResource>
     */
    public function parseMultiStatus(string $xmlContent, string $collectionUrl, bool $isCalendar): array
    {
        $nodes = $this->parseMultiStatusNodes($xmlContent, $collectionUrl);
        if ($nodes === []) {
            return [];
        }

        $collectionPath = $this->canonicalizeDavPath($collectionUrl);
        $resources = [];

        foreach ($nodes as $node) {
            if (($node['name'] ?? '') !== '{DAV:}response' || !is_array($node['value'] ?? null)) {
                continue;
            }
            $item = $this->parseResponseItem($node['value'], $collectionUrl, $collectionPath, $isCalendar);
            if ($item !== null) {
                $resources[$item->uid] = $item;
            }
        }

        return $resources;
    }

    /**
     * Extracts and percent-decodes the resource UID from a DAV URI or path, stripping `.ics` / `.vcf`.
     */
    public function extractUidFromUri(string $uriOrPath, bool $isCalendar): string
    {
        try {
            $path = (string) (parseUri($uriOrPath)['path'] ?? $uriOrPath);
        } catch (InvalidUriException) {
            $path = $uriOrPath;
        }
        [, $leaf] = splitUri(rtrim($path, '/'));
        $decoded = rawurldecode((string) $leaf);
        $ext = $isCalendar ? '.ics' : '.vcf';

        return str_ends_with(strtolower($decoded), $ext)
            ? substr($decoded, 0, -strlen($ext))
            : $decoded;
    }

    /**
     * @return list<array{name?: string, value?: mixed}>
     */
    private function parseMultiStatusNodes(string $xmlContent, string $collectionUrl): array
    {
        if (trim($xmlContent) === '') {
            return [];
        }

        $xmlService = new SabreXmlService();
        $xmlService->options = LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING;
        $xmlService->elementMap = [
            '{DAV:}propstat' => static fn(SabreXmlReader $reader): array => xmlKeyValue($reader, 'DAV:'),
            '{DAV:}prop'     => static fn(SabreXmlReader $reader): array => xmlKeyValue($reader),
        ];

        try {
            $parsed = $xmlService->expect('{DAV:}multistatus', $xmlContent, $collectionUrl);
        } catch (ParseException) {
            return [];
        }

        /** @var list<array{name?: string, value?: mixed}> */
        return is_array($parsed) && array_is_list($parsed) ? $parsed : [];
    }

    /**
     * @param array<int|string, mixed> $responseChildren
     */
    private function parseResponseItem(
        array $responseChildren,
        string $collectionUrl,
        string $collectionPath,
        bool $isCalendar
    ): ?DavResource {
        $rawHref = '';
        $propstats = [];
        foreach ($responseChildren as $child) {
            if (!is_array($child)) {
                continue;
            }
            $name = (string) ($child['name'] ?? '');
            if ($name === '{DAV:}href' && is_string($child['value'] ?? null)) {
                $rawHref = trim($child['value']);
            } elseif ($name === '{DAV:}propstat' && is_array($child['value'] ?? null)) {
                $propstats[] = $child['value'];
            }
        }

        $resolvedHref = $this->resolveNormalizedHrefPath($collectionUrl, $rawHref);
        if ($resolvedHref === '' || $this->canonicalizeDavPath($resolvedHref) === $collectionPath) {
            return null;
        }

        $props = $this->extractOkProps($propstats, $isCalendar);
        $uid = $this->extractUidFromUri($resolvedHref, $isCalendar);
        if ($uid === '') {
            return null;
        }
        $mime = $isCalendar ? 'text/calendar; charset=utf-8' : 'text/vcard; charset=utf-8';

        return new DavResource($uid, trim($props['etag'], '"'), $props['data'], $mime, $resolvedHref);
    }

    /**
     * @param list<array<string, mixed>> $propstats
     * @return array{etag: string, data: string}
     */
    private function extractOkProps(array $propstats, bool $isCalendar): array
    {
        $etag = '';
        $data = '';
        $dataClark = $isCalendar
            ? '{urn:ietf:params:xml:ns:caldav}calendar-data'
            : '{urn:ietf:params:xml:ns:carddav}address-data';

        foreach ($propstats as $propstat) {
            $statusLine = trim((string) ($propstat['status'] ?? ''));
            if ($statusLine !== '' && !str_contains($statusLine, ' 200 ')) {
                continue;
            }
            $prop = $propstat['prop'] ?? null;
            if (!is_array($prop)) {
                continue;
            }

            $parsedEtag = trim((string) ($prop['{DAV:}getetag'] ?? ''));
            if ($parsedEtag !== '') {
                $etag = $parsedEtag;
            }
            $parsedData = (string) ($prop[$dataClark] ?? '');
            if ($parsedData !== '') {
                $data = $parsedData;
            }
        }

        return ['etag' => $etag, 'data' => $data];
    }

    private function resolveNormalizedHrefPath(string $collectionUrl, string $rawHref): string
    {
        if ($rawHref === '') {
            return '';
        }
        try {
            $resolved = normalizeUri(resolveUri($collectionUrl, $rawHref));
            $parts = parseUri($resolved);

            return (string) ($parts['path'] ?? '');
        } catch (InvalidUriException) {
            return '';
        }
    }

    private function canonicalizeDavPath(string $uriOrPath): string
    {
        if ($uriOrPath === '') {
            return '';
        }
        try {
            $parts = parseUri(normalizeUri($uriOrPath));
            $path = (string) ($parts['path'] ?? '');
        } catch (InvalidUriException) {
            $path = $uriOrPath;
        }

        return rtrim(rawurldecode($path), '/');
    }
}
