<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Modules\Workspace\Desk\Dav\Domain\Exception\DavClientException;
use App\Modules\Workspace\Desk\Dav\Domain\Model\DavAccount;
use App\Modules\Workspace\Desk\Dav\Domain\Model\DavResource;
use App\Modules\Workspace\Desk\Dav\Domain\Repository\DavClientInterface;
use Closure;
use InvalidArgumentException;
use SimpleXMLElement;

/**
 * High-performance HTTP cURL DAV Client.
 *
 * Implements CalDAV (RFC 4791) and CardDAV (RFC 6352) protocol operations with SOGo server.
 *
 * @package App\Modules\Workspace\Desk\Dav\Infrastructure\Client
 */
final class CurlDavClient implements DavClientInterface
{
    private const int TIMEOUT_SECONDS = 30;
    private const int CONNECT_TIMEOUT_SECONDS = 1;

    /**
     * CurlDavClient constructor.
     *
     * @param bool                               $allowPrivateIps Whether to permit RFC 1918 or loopback endpoints.
     * @param Closure(string): list<string>|null $dnsResolver     Optional deterministic DNS resolver.
     */
    public function __construct(
        private bool $allowPrivateIps = false,
        private ?Closure $dnsResolver = null
    ) {
    }
    private const string XML_CALENDAR_QUERY = <<<XML
<?xml version="1.0" encoding="utf-8" ?>
<C:calendar-query xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">
    <D:prop>
        <D:getetag/>
        <C:calendar-data/>
    </D:prop>
    <C:filter>
        <C:comp-filter name="VCALENDAR">
            <C:comp-filter name="VEVENT" />
        </C:comp-filter>
    </C:filter>
</C:calendar-query>
XML;

    private const string XML_ADDRESSBOOK_QUERY = <<<XML
<?xml version="1.0" encoding="utf-8" ?>
<CARD:addressbook-query xmlns:D="DAV:" xmlns:CARD="urn:ietf:params:xml:ns:carddav">
    <D:prop>
        <D:getetag/>
        <CARD:address-data/>
    </D:prop>
</CARD:addressbook-query>
XML;

    /**
     * {@inheritdoc}
     */
    public function listResources(DavAccount $account, string $collectionUrl, string $resourceType): array
    {
        $isCalendar = ($resourceType === 'calendar');
        $xmlBody = $isCalendar ? self::XML_CALENDAR_QUERY : self::XML_ADDRESSBOOK_QUERY;
        $headers = [
            'Depth: 1',
            'Content-Type: application/xml; charset=utf-8',
            'Prefer: return-minimal',
        ];

        $response = $this->executeRequest($account, 'REPORT', $collectionUrl, $headers, $xmlBody);
        if ($response['code'] !== 207 && $response['code'] !== 200) {
            unset($response);
            return [];
        }

        $body = $response['body'];
        unset($response);

        return $this->parseMultiStatusResponse($body, $collectionUrl, $isCalendar);
    }

    /**
     * {@inheritdoc}
     */
    public function getResource(DavAccount $account, string $resourceUrl): DavResource
    {
        $headers = ['Accept: text/calendar, text/vcard, */*'];
        $response = $this->executeRequest($account, 'GET', $resourceUrl, $headers);

        if ($response['code'] !== 200) {
            throw new DavClientException(sprintf('DAV resource fetch failed with status %d', $response['code']));
        }

        $etag = $this->extractHeaderValue($response['headers'], 'etag');
        $contentType = $this->extractHeaderValue($response['headers'], 'content-type');
        $uid = basename($resourceUrl, (str_contains($contentType, 'vcard') ? '.vcf' : '.ics'));

        return new DavResource($uid, trim($etag, '"'), $response['body'], $contentType, $resourceUrl);
    }

    /**
     * {@inheritdoc}
     */
    public function putResource(DavAccount $account, string $resourceUrl, DavResource $resource): string
    {
        $safeContentType = (string) preg_replace('/[\r\n]+/', '', $resource->contentType);
        $headers = [
            'Content-Type: ' . $safeContentType,
        ];
        if ($resource->etag !== '') {
            $safeEtag = trim((string) preg_replace('/[\r\n"]+/', '', $resource->etag));
            if ($safeEtag !== '') {
                $headers[] = 'If-Match: "' . $safeEtag . '"';
            }
        }

        $response = $this->executeRequest($account, 'PUT', $resourceUrl, $headers, $resource->content);
        if ($response['code'] !== 200 && $response['code'] !== 201 && $response['code'] !== 204) {
            throw new DavClientException(
                sprintf('DAV PUT failed with HTTP %d: %s', $response['code'], substr($response['body'], 0, 200))
            );
        }

        $etag = $this->extractHeaderValue($response['headers'], 'etag');
        return trim($etag, '"');
    }

    /**
     * {@inheritdoc}
     */
    public function deleteResource(DavAccount $account, string $resourceUrl, string $etag = ''): bool
    {
        $headers = [];
        if ($etag !== '') {
            $safeEtag = trim((string) preg_replace('/[\r\n"]+/', '', $etag));
            if ($safeEtag !== '') {
                $headers[] = 'If-Match: "' . $safeEtag . '"';
            }
        }

        $response = $this->executeRequest($account, 'DELETE', $resourceUrl, $headers);
        return in_array($response['code'], [200, 204, 404], true);
    }

    /**
     * Executes an authenticated HTTP request using cURL.
     *
     * @param DavAccount $account User connection credentials.
     * @param string $method HTTP method verb.
     * @param string $url Target endpoint URL.
     * @param array<int, string> $headers Custom HTTP request headers.
     * @param string $body Optional request body payload.
     * @return array{code: int, headers: string, body: string} Response structure.
     */
    private function executeRequest(
        DavAccount $account,
        string $method,
        string $url,
        array $headers = [],
        string $body = ''
    ): array {
        try {
            $pinnedOptions = SsrfGuard::buildPinnedCurlOptions($url, $this->allowPrivateIps, $this->dnsResolver);
        } catch (InvalidArgumentException $e) {
            throw new DavClientException(
                sprintf('SSRF Protection blocked destination URL "%s". Destination is restricted.', $url),
                0,
                $e
            );
        }

        $ch = curl_init();
        curl_setopt_array($ch, $pinnedOptions + [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
            CURLOPT_USERPWD        => sprintf('%s:%s', $account->email, $account->password),
        ]);

        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $rawResponse = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        if ($rawResponse === false || !is_string($rawResponse)) {
            return ['code' => 0, 'headers' => '', 'body' => ''];
        }

        $resHeaders = substr($rawResponse, 0, $headerSize);
        $resBody = substr($rawResponse, $headerSize);
        unset($rawResponse);

        return ['code' => $httpCode, 'headers' => $resHeaders, 'body' => $resBody];
    }

    /**
     * Parses RFC 2518 / RFC 4791 Multi-Status XML response into DavResource collection.
     *
     * @param string $xmlContent Raw Multi-Status XML payload.
     * @param string $collectionUrl Base collection URL.
     * @param bool $isCalendar True if calendar payload, false if address book.
     * @return array<string, DavResource> Map of UID => DavResource.
     */
    private function parseMultiStatusResponse(string $xmlContent, string $collectionUrl, bool $isCalendar): array
    {
        $xml = $this->loadMultiStatusXml($xmlContent);
        unset($xmlContent);
        if ($xml === null) {
            return [];
        }

        $xml->registerXPathNamespace('d', 'DAV:');
        $responses = $xml->xpath('//d:response');
        if (!is_array($responses)) {
            unset($xml);
            return [];
        }

        $collectionPath = rtrim(\App\Shared\Http\SafeUriParser::extractPath($collectionUrl, ''), '/');
        $resources = [];

        foreach ($responses as $resp) {
            $item = $this->parseDavResponseItem($resp, $collectionPath, $isCalendar);
            if ($item !== null) {
                $resources[$item->uid] = $item;
            }
        }
        unset($responses, $xml);

        return $resources;
    }

    /**
     * Parses XML string into SimpleXMLElement or returns null on failure.
     */
    private function loadMultiStatusXml(string $xmlContent): ?SimpleXMLElement
    {
        if (trim($xmlContent) === '') {
            return null;
        }

        $xml = simplexml_load_string(
            $xmlContent,
            SimpleXMLElement::class,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        return $xml !== false ? $xml : null;
    }

    /**
     * Parses a single DAV response XML element into a DavResource object.
     */
    private function parseDavResponseItem(
        SimpleXMLElement $resp,
        string $collectionPath,
        bool $isCalendar
    ): ?DavResource {
        $dav = $resp->children('DAV:');
        $href = (string) ($dav->href ?? '');
        if ($href === '' || rtrim($href, '/') === $collectionPath) {
            return null;
        }

        $props = $this->extractDavProps($dav, $isCalendar);
        $cleanEtag = trim($props['etag'], '"');
        $uid = basename($href, $isCalendar ? '.ics' : '.vcf');
        $mime = $isCalendar ? 'text/calendar; charset=utf-8' : 'text/vcard; charset=utf-8';

        return new DavResource($uid, $cleanEtag, $props['data'], $mime, $href);
    }

    /**
     * Extracts etag and payload data from DAV propstat elements.
     *
     * @return array{etag: string, data: string}
     */
    private function extractDavProps(SimpleXMLElement $dav, bool $isCalendar): array
    {
        $etag = '';
        $data = '';

        foreach ($dav->propstat as $propstat) {
            $davChildren = $propstat->children('DAV:');
            $statusLine = trim((string) ($davChildren->status ?? ''));
            if ($statusLine !== '' && !str_contains($statusLine, ' 200 ')) {
                continue;
            }
            $prop = $davChildren->prop;
            if ($prop === null) {
                continue;
            }

            $parsedEtag = (string) ($prop->children('DAV:')->getetag ?? '');
            if ($parsedEtag !== '') {
                $etag = $parsedEtag;
            }
            $ns = $isCalendar ? 'urn:ietf:params:xml:ns:caldav' : 'urn:ietf:params:xml:ns:carddav';
            $field = $isCalendar ? 'calendar-data' : 'address-data';
            $child = $prop->children($ns);
            $parsedData = (string) ($child->{$field} ?? '');
            if ($parsedData !== '') {
                $data = $parsedData;
            }
        }

        return ['etag' => $etag, 'data' => $data];
    }

    /**
     * Extracts header value case-insensitively from raw HTTP headers string.
     *
     * @param string $rawHeaders Raw headers block.
     * @param string $headerName Header name to locate.
     * @return string Found header value or empty string.
     */
    private function extractHeaderValue(string $rawHeaders, string $headerName): string
    {
        $pattern = '/^' . preg_quote($headerName, '/') . ':\s*(.+)$/im';
        if (preg_match($pattern, $rawHeaders, $matches)) {
            return trim($matches[1]);
        }
        return '';
    }
}
