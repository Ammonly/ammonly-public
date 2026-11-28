<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Saml;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\NonceCacheInterface;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Core\Time\Domain\Contract\NtpTimeSyncServiceInterface;
use DOMDocument;
use DOMElement;
use DOMXPath;
use UnexpectedValueException;

/**
 * Handles SAML 2.0 Single Logout (`samlp:LogoutRequest` and `samlp:LogoutResponse`) ceremonies.
 */
final readonly class SamlSingleLogoutService
{
    private const string NS_SAMLP = 'urn:oasis:names:tc:SAML:2.0:protocol';
    private const string NS_SAML = 'urn:oasis:names:tc:SAML:2.0:assertion';
    private const string STATUS_SUCCESS = 'urn:oasis:names:tc:SAML:2.0:status:Success';
    private const int CLOCK_SKEW_SECONDS = 60;
    private const int MAX_REQUEST_AGE_SECONDS = 300;

    private SamlRedirectBindingHelper $redirectHelper;

    public function __construct(
        private SamlXmlSignatureVerifier $signatureVerifier,
        private SamlAuthnRequestBuilder $redirectBuilder,
        private NtpTimeSyncServiceInterface $ntpClock,
        private ?NonceCacheInterface $nonceCache = null,
        ?SamlRedirectBindingHelper $redirectHelper = null
    ) {
        $this->redirectHelper = $redirectHelper ?? new SamlRedirectBindingHelper();
    }

    /**
     * Builds an SP-initiated SAML 2.0 `LogoutRequest` HTTP-Redirect URL when `saml_slo_url` is configured.
     */
    public function buildLogoutRequestRedirectUrl(
        SsoProviderConfig $provider,
        string $spEntityId,
        string $nameId,
        ?string $sessionIndex = null
    ): ?string {
        $sloUrl = $provider->samlSloUrl !== null ? trim($provider->samlSloUrl) : '';
        if ($sloUrl === '' || trim($nameId) === '') {
            return null;
        }
        $sloUrl = SamlRedirectBindingHelper::assertHttpsRedirectUrl($sloUrl, 'saml_slo_url');

        $dom = new DOMDocument('1.0', 'UTF-8');
        $req = $dom->createElementNS(self::NS_SAMLP, 'samlp:LogoutRequest');
        $req->setAttribute('ID', '_' . bin2hex(random_bytes(20)));
        $req->setAttribute('Version', '2.0');
        $req->setAttribute('IssueInstant', gmdate('Y-m-d\TH:i:s\Z', $this->ntpClock->getAdjustedTimestamp()));
        $req->setAttribute('Destination', $sloUrl);
        $dom->appendChild($req);

        $req->appendChild($dom->createElementNS(self::NS_SAML, 'saml:Issuer', $spEntityId));
        $req->appendChild($dom->createElementNS(self::NS_SAML, 'saml:NameID', trim($nameId)));

        if ($sessionIndex !== null && trim($sessionIndex) !== '') {
            $req->appendChild($dom->createElementNS(self::NS_SAMLP, 'samlp:SessionIndex', trim($sessionIndex)));
        }

        $xml = (string) $dom->saveXML($req);

        return $this->redirectBuilder->buildHttpRedirectUrl(
            $sloUrl,
            'SAMLRequest',
            $xml,
            null,
            $provider->spSigningKey
        );
    }

    /**
     * Validates an incoming IdP `samlp:LogoutRequest` (HTTP-POST XML-DSig or HTTP-Redirect query signature).
     *
     * @return array{request_id: string, name_id: string, session_index: string|null}
     */
    public function validateLogoutRequest(
        SsoProviderConfig $provider,
        string $encodedSamlRequest,
        bool $isRedirectDeflated = false,
        ?string $relayState = null,
        ?string $sigAlg = null,
        ?string ...$redirectOptions
    ): array {
        $signatureB64 = $redirectOptions['signatureB64'] ?? ($redirectOptions[0] ?? null);
        $rawQueryString = $redirectOptions['rawQueryString'] ?? ($redirectOptions[1] ?? null);
        $expectedDestination = $redirectOptions['expectedDestination'] ?? ($redirectOptions[2] ?? null);

        $decoded = base64_decode(trim($encodedSamlRequest), true);
        if ($decoded === false || $decoded === '') {
            throw new UnexpectedValueException('Malformed base64 SAML LogoutRequest.');
        }

        $rawXml = $isRedirectDeflated ? $this->redirectHelper->inflateBoundedRawDeflate($decoded) : $decoded;
        $dom = $this->signatureVerifier->loadSafeXmlDocument($rawXml);
        $root = $dom->documentElement;
        if (
            !$root instanceof DOMElement
            || $root->namespaceURI !== self::NS_SAMLP || $root->localName !== 'LogoutRequest'
        ) {
            throw new UnexpectedValueException('Root XML element must be samlp:LogoutRequest.');
        }

        $this->assertLogoutRequestSignature($provider, $root, [
            'encoded' => $encodedSamlRequest, 'is_redirect' => $isRedirectDeflated, 'relay_state' => $relayState,
            'sig_alg' => $sigAlg, 'signature_b64' => $signatureB64, 'raw_query' => $rawQueryString,
        ]);
        $this->assertLogoutRequestFreshnessAndReplay($provider, $root, $expectedDestination);

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('samlp', self::NS_SAMLP);
        $xpath->registerNamespace('saml', self::NS_SAML);

        $issuerNodes = $xpath->query('./saml:Issuer', $root);
        if ($issuerNodes === false || $issuerNodes->length !== 1 || $issuerNodes->item(0) === null) {
            throw new UnexpectedValueException('SAML LogoutRequest is missing saml:Issuer.');
        }
        $issuer = trim((string) $issuerNodes->item(0)->textContent);
        if ($provider->samlEntityId !== null && $provider->samlEntityId !== ''
            && !hash_equals(trim($provider->samlEntityId), $issuer)) {
            throw new UnexpectedValueException('SAML LogoutRequest Issuer mismatch.');
        }

        $nameIdNodes = $xpath->query('./saml:NameID', $root);
        if ($nameIdNodes === false || $nameIdNodes->length !== 1 || $nameIdNodes->item(0) === null) {
            throw new UnexpectedValueException('SAML LogoutRequest is missing saml:NameID.');
        }
        $nameId = trim((string) $nameIdNodes->item(0)->textContent);
        if ($nameId === '') {
            throw new UnexpectedValueException('SAML LogoutRequest NameID is empty.');
        }

        $sessionNodes = $xpath->query('./samlp:SessionIndex', $root);
        $sessionIndex = ($sessionNodes !== false && $sessionNodes->length > 0 && $sessionNodes->item(0) !== null)
            ? trim((string) $sessionNodes->item(0)->textContent)
            : null;

        return [
            'request_id' => trim($root->getAttribute('ID')), 'name_id' => $nameId,
            'session_index' => $sessionIndex !== '' ? $sessionIndex : null,
        ];
    }

    private function assertLogoutRequestFreshnessAndReplay(
        SsoProviderConfig $provider,
        DOMElement $root,
        ?string $expectedDestination
    ): void {
        if ($expectedDestination !== null && trim($expectedDestination) !== '' && $root->hasAttribute('Destination')) {
            $dest = trim($root->getAttribute('Destination'));
            if ($dest === '' || !hash_equals(trim($expectedDestination), $dest)) {
                throw new UnexpectedValueException('SAML LogoutRequest Destination mismatch.');
            }
        }

        $this->assertLogoutTimestamps($root, $this->ntpClock->getAdjustedTimestamp());

        if ($this->nonceCache !== null) {
            $requestId = trim($root->getAttribute('ID'));
            if ($requestId === '') {
                throw new UnexpectedValueException('SAML LogoutRequest is missing mandatory ID attribute.');
            }
            $replayKey = 'saml_slo_' . $provider->id . '_' . $requestId;
            if (!$this->nonceCache->recordNonce($replayKey, self::MAX_REQUEST_AGE_SECONDS + self::CLOCK_SKEW_SECONDS)) {
                throw new UnexpectedValueException('Replayed SAML LogoutRequest ID detected.');
            }
        }
    }

    private function assertLogoutTimestamps(DOMElement $root, int $now): void
    {
        if (!$root->hasAttribute('IssueInstant') || trim($root->getAttribute('IssueInstant')) === '') {
            throw new UnexpectedValueException('SAML LogoutRequest is missing mandatory IssueInstant attribute.');
        }

        $issuedAt = strtotime(trim($root->getAttribute('IssueInstant')));
        if (
            $issuedAt === false
            || $issuedAt > ($now + self::CLOCK_SKEW_SECONDS)
            || $issuedAt < ($now - self::MAX_REQUEST_AGE_SECONDS - self::CLOCK_SKEW_SECONDS)
        ) {
            throw new UnexpectedValueException('SAML LogoutRequest IssueInstant is invalid or expired.');
        }

        if ($root->hasAttribute('NotOnOrAfter')) {
            $notOnOrAfter = strtotime(trim($root->getAttribute('NotOnOrAfter')));
            if ($notOnOrAfter === false || $notOnOrAfter <= ($now - self::CLOCK_SKEW_SECONDS)) {
                throw new UnexpectedValueException('SAML LogoutRequest has expired (NotOnOrAfter).');
            }
        }
    }

    /**
     * Builds an SP `samlp:LogoutResponse` HTTP-Redirect URL back to the IdP `saml_slo_url`.
     */
    public function buildLogoutResponseRedirectUrl(
        SsoProviderConfig $provider,
        string $spEntityId,
        string $inResponseTo,
        ?string $relayState = null
    ): ?string {
        $sloUrl = $provider->samlSloUrl !== null ? trim($provider->samlSloUrl) : '';
        if ($sloUrl === '') {
            return null;
        }
        $sloUrl = SamlRedirectBindingHelper::assertHttpsRedirectUrl($sloUrl, 'saml_slo_url');

        $dom = new DOMDocument('1.0', 'UTF-8');
        $resp = $dom->createElementNS(self::NS_SAMLP, 'samlp:LogoutResponse');
        $resp->setAttribute('ID', '_' . bin2hex(random_bytes(20)));
        $resp->setAttribute('Version', '2.0');
        $resp->setAttribute('IssueInstant', gmdate('Y-m-d\TH:i:s\Z', $this->ntpClock->getAdjustedTimestamp()));
        $resp->setAttribute('Destination', $sloUrl);
        if (trim($inResponseTo) !== '') {
            $resp->setAttribute('InResponseTo', trim($inResponseTo));
        }
        $dom->appendChild($resp);

        $resp->appendChild($dom->createElementNS(self::NS_SAML, 'saml:Issuer', $spEntityId));
        $status = $dom->createElementNS(self::NS_SAMLP, 'samlp:Status');
        $code = $dom->createElementNS(self::NS_SAMLP, 'samlp:StatusCode');
        $code->setAttribute('Value', self::STATUS_SUCCESS);
        $status->appendChild($code);
        $resp->appendChild($status);

        $xml = (string) $dom->saveXML($resp);

        return $this->redirectBuilder->buildHttpRedirectUrl(
            $sloUrl,
            'SAMLResponse',
            $xml,
            $relayState,
            $provider->spSigningKey
        );
    }

    /**
     * @param array{
     *     encoded: string, is_redirect: bool, relay_state: string|null,
     *     sig_alg: string|null, signature_b64: string|null, raw_query: string|null
     * } $ctx
     */
    private function assertLogoutRequestSignature(SsoProviderConfig $provider, DOMElement $root, array $ctx): void
    {
        $idpCert = $provider->samlX509Cert !== null ? trim($provider->samlX509Cert) : '';
        if ($idpCert === '') {
            throw new UnexpectedValueException('Cannot verify SAML LogoutRequest without configured saml_x509_cert.');
        }

        if ($this->signatureVerifier->hasDirectSignature($root)) {
            $this->signatureVerifier->verifyElementSignature($root, $idpCert);
            return;
        }

        if (
            $ctx['is_redirect']
            && $ctx['sig_alg'] !== null && trim($ctx['sig_alg']) !== ''
            && $ctx['signature_b64'] !== null && trim($ctx['signature_b64']) !== ''
        ) {
            $this->redirectHelper->verifyHttpRedirectSignature(
                $ctx['encoded'],
                $ctx['relay_state'],
                $ctx['sig_alg'],
                $ctx['signature_b64'],
                $idpCert,
                $ctx['raw_query']
            );
            return;
        }

        throw new UnexpectedValueException('Unsigned SAML LogoutRequest rejected.');
    }
}
