<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Saml;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Domain\Model\FederatedIdentityClaims;
use App\Core\Security\Sso\Domain\Model\SsoProtocol;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Core\Security\Sso\Domain\Repository\SsoAuthStateRepositoryInterface;
use App\Core\Time\Domain\Contract\NtpTimeSyncServiceInterface;
use DOMDocument;
use DOMElement;
use DOMXPath;
use UnexpectedValueException;

/**
 * Validates SAML 2.0 `samlp:Response` HTTP-POST payloads: XML signatures (anti-XSW), `StatusCode`,
 * `Destination`, `InResponseTo` state binding, `AudienceRestriction`, temporal conditions, and
 * atomic `AssertionID` anti-replay protection.
 */
final readonly class SamlAssertionValidator
{
    private const string NS_SAMLP = 'urn:oasis:names:tc:SAML:2.0:protocol';
    private const string NS_SAML = 'urn:oasis:names:tc:SAML:2.0:assertion';
    private const string STATUS_SUCCESS = 'urn:oasis:names:tc:SAML:2.0:status:Success';
    private const int CLOCK_SKEW_SECONDS = 60;

    public function __construct(
        private SamlXmlSignatureVerifier $signatureVerifier,
        private SamlClaimsExtractor $claimsExtractor,
        private SsoAuthStateRepositoryInterface $stateRepository,
        private NtpTimeSyncServiceInterface $ntpClock
    ) {
    }

    /**
     * Validates a base64-encoded SAML 2.0 `SAMLResponse` and returns normalized federated claims.
     */
    public function validatePostResponse(
        SsoProviderConfig $provider,
        string $base64SamlResponse,
        string $expectedSpEntityId,
        string $expectedAcsUrl,
        int $tierId,
        ?string $sessionBindingToken = null
    ): FederatedIdentityClaims {
        $this->assertSamlProvider($provider);
        $rawXml = base64_decode(trim($base64SamlResponse), true);
        if ($rawXml === false || $rawXml === '') {
            throw new UnexpectedValueException('Malformed base64 SAMLResponse payload.');
        }

        $dom = $this->signatureVerifier->loadSafeXmlDocument($rawXml);
        $root = $dom->documentElement;
        if (!$root instanceof DOMElement || $root->namespaceURI !== self::NS_SAMLP || $root->localName !== 'Response') {
            throw new UnexpectedValueException('SAML document root must be samlp:Response.');
        }

        $xpath = $this->createSamlXPath($dom);
        $this->assertResponseStatusAndHeaders($xpath, $root, (string) $provider->samlEntityId, $expectedAcsUrl);

        $assertion = $this->extractSingleUnwrappedAssertion($xpath, $root);
        $responseSigned = $this->verifyCryptographicCoverage($root, $assertion, (string) $provider->samlX509Cert);

        $requestId = $this->extractVerifiedRequestId($xpath, $root, $assertion, $responseSigned);
        $storedState = $this->consumeAndVerifyInResponseTo(
            $requestId,
            $provider,
            $expectedAcsUrl,
            $tierId,
            $sessionBindingToken
        );

        $now = $this->ntpClock->getAdjustedTimestamp();
        $ttlSeconds = $this->validateAssertionConditions(
            $xpath,
            $assertion,
            (string) $provider->samlEntityId,
            $expectedSpEntityId,
            $expectedAcsUrl,
            $now
        );

        $assertionId = trim($assertion->getAttribute('ID'));
        if ($assertionId === '') {
            throw new UnexpectedValueException('SAML Assertion is missing mandatory ID attribute.');
        }
        $firstUse = $this->stateRepository->recordConsumedToken(
            $assertionId,
            SsoAuthStateRepositoryInterface::TYPE_SAML_ASSERTION,
            $tierId,
            $ttlSeconds,
            $provider->id
        );
        if (!$firstUse) {
            throw new UnexpectedValueException('Replayed SAML AssertionID detected and blocked.');
        }

        return $this->claimsExtractor->extract(
            $xpath,
            $assertion,
            $provider,
            $storedState['return_path'],
            $storedState['step_up_user_id']
        );
    }

    private function assertResponseStatusAndHeaders(
        DOMXPath $xpath,
        DOMElement $response,
        string $expectedIdpEntityId,
        string $expectedAcsUrl
    ): void {
        $statusNodes = $xpath->query('./samlp:Status/samlp:StatusCode', $response);
        if ($statusNodes === false || $statusNodes->length === 0 || !$statusNodes->item(0) instanceof DOMElement) {
            throw new UnexpectedValueException('SAML Response is missing samlp:StatusCode.');
        }
        if ($statusNodes->item(0)->getAttribute('Value') !== self::STATUS_SUCCESS) {
            throw new UnexpectedValueException('SAML Response status is not Success.');
        }

        $destination = trim($response->getAttribute('Destination'));
        if ($destination !== '' && !hash_equals($expectedAcsUrl, $destination)) {
            throw new UnexpectedValueException('SAML Response Destination mismatch against expected ACS URL.');
        }

        $issuerNodes = $xpath->query('./saml:Issuer', $response);
        if ($issuerNodes !== false && $issuerNodes->length > 0 && $issuerNodes->item(0) !== null) {
            $respIssuer = trim((string) $issuerNodes->item(0)->textContent);
            if ($respIssuer !== '' && !hash_equals($expectedIdpEntityId, $respIssuer)) {
                throw new UnexpectedValueException('SAML Response Issuer mismatch against configured IdP EntityID.');
            }
        }
    }

    private function extractSingleUnwrappedAssertion(DOMXPath $xpath, DOMElement $response): DOMElement
    {
        $allAssertions = $xpath->query('//saml:Assertion');
        $directAssertions = $xpath->query('./saml:Assertion', $response);
        if ($allAssertions === false || $directAssertions === false
            || $allAssertions->length !== 1 || $directAssertions->length !== 1
            || !$directAssertions->item(0) instanceof DOMElement) {
            throw new UnexpectedValueException(
                'SAML Response must contain exactly one direct saml:Assertion (XSW defense).'
            );
        }

        return $directAssertions->item(0);
    }

    private function verifyCryptographicCoverage(
        DOMElement $response,
        DOMElement $assertion,
        string $idpX509Cert
    ): bool {
        $responseSigned = $this->signatureVerifier->hasDirectSignature($response);
        $assertionSigned = $this->signatureVerifier->hasDirectSignature($assertion);

        if (!$responseSigned && !$assertionSigned) {
            throw new UnexpectedValueException('Neither SAML Response nor SAML Assertion contains an XML signature.');
        }
        if ($responseSigned) {
            $this->signatureVerifier->verifyElementSignature($response, $idpX509Cert);
        }
        if ($assertionSigned) {
            $this->signatureVerifier->verifyElementSignature($assertion, $idpX509Cert);
        }

        return $responseSigned;
    }

    /**
     * @return array{
     *     provider_id: int|null,
     *     tier_id: int,
     *     saml_request_id: string|null,
     *     return_path: string|null,
     *     step_up_user_id: int|null,
     *     metadata: array<string, mixed>
     * }
     */
    private function consumeAndVerifyInResponseTo(
        string $requestId,
        SsoProviderConfig $provider,
        string $expectedAcsUrl,
        int $tierId,
        ?string $sessionBindingToken = null
    ): array {
        $stored = $this->stateRepository->consumeSamlRequestState($requestId, $tierId);
        if ($stored === null || $stored['provider_id'] !== $provider->id) {
            throw new UnexpectedValueException('Invalid, expired, or replayed SAML AuthnRequest InResponseTo state.');
        }

        $storedAcs = is_string($stored['metadata']['acs_url'] ?? null) ? $stored['metadata']['acs_url'] : '';
        if ($storedAcs !== '' && !hash_equals($storedAcs, $expectedAcsUrl)) {
            throw new UnexpectedValueException('SAML ACS URL mismatch against stored AuthnRequest state.');
        }

        $this->assertStoredSamlSessionBinding($stored['metadata'], $sessionBindingToken);

        return $stored;
    }

    private function extractVerifiedRequestId(
        DOMXPath $xpath,
        DOMElement $response,
        DOMElement $assertion,
        bool $responseSigned
    ): string {
        $respInResponseTo = trim($response->getAttribute('InResponseTo'));
        $subjDataNodes = $xpath->query(
            './saml:Subject/saml:SubjectConfirmation/saml:SubjectConfirmationData',
            $assertion
        );
        $subjInResponseTo = ($subjDataNodes !== false && $subjDataNodes->item(0) instanceof DOMElement)
            ? trim($subjDataNodes->item(0)->getAttribute('InResponseTo'))
            : '';

        if ($respInResponseTo === '' && $subjInResponseTo === '') {
            throw new UnexpectedValueException(
                'Unsolicited IdP-initiated SAML assertions without InResponseTo are forbidden.'
            );
        }
        if (!$responseSigned && $subjInResponseTo === '') {
            throw new UnexpectedValueException(
                'Unsigned SAML Response requires InResponseTo inside signed SubjectConfirmationData.'
            );
        }

        $requestId = ($responseSigned && $respInResponseTo !== '') ? $respInResponseTo : $subjInResponseTo;
        if ($respInResponseTo !== '' && $subjInResponseTo !== ''
            && !hash_equals($respInResponseTo, $subjInResponseTo)) {
            throw new UnexpectedValueException(
                'Mismatched InResponseTo between SAML Response and SubjectConfirmationData.'
            );
        }

        return $requestId;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function assertStoredSamlSessionBinding(array $metadata, ?string $sessionBindingToken): void
    {
        $storedBinding = is_string($metadata['session_binding_hash'] ?? null) ? $metadata['session_binding_hash'] : '';
        if ($storedBinding === '' && $sessionBindingToken === null) {
            return;
        }
        if (
            $storedBinding === ''
            || $sessionBindingToken === null
            || $sessionBindingToken === ''
            || !hash_equals($storedBinding, hash('sha256', $sessionBindingToken))
        ) {
            throw new UnexpectedValueException('SAML InResponseTo session binding mismatch (Login CSRF blocked).');
        }
    }

    private function validateAssertionConditions(
        DOMXPath $xpath,
        DOMElement $assertion,
        string $expectedIdpEntityId,
        string $expectedSpEntityId,
        string $expectedAcsUrl,
        int $now
    ): int {
        $this->assertIssuerAndSubjectConfirmation($xpath, $assertion, $expectedIdpEntityId, $expectedAcsUrl, $now);

        $condNodes = $xpath->query('./saml:Conditions', $assertion);
        if ($condNodes === false || $condNodes->length !== 1 || !$condNodes->item(0) instanceof DOMElement) {
            throw new UnexpectedValueException('SAML Assertion is missing mandatory saml:Conditions.');
        }
        $cond = $condNodes->item(0);
        $notBefore = $this->parseSamlTimestamp($cond->getAttribute('NotBefore'));
        if ($notBefore !== null && $notBefore > ($now + self::CLOCK_SKEW_SECONDS)) {
            throw new UnexpectedValueException('SAML Assertion is not yet valid (NotBefore).');
        }
        $notOnOrAfter = $this->parseSamlTimestamp($cond->getAttribute('NotOnOrAfter'));
        if ($notOnOrAfter === null || $notOnOrAfter <= ($now - self::CLOCK_SKEW_SECONDS)) {
            throw new UnexpectedValueException('SAML Assertion Conditions NotOnOrAfter is missing or expired.');
        }

        $this->assertAudienceMatchesSp($xpath, $cond, $expectedSpEntityId);

        return max(300, ($notOnOrAfter - $now) + self::CLOCK_SKEW_SECONDS);
    }

    private function assertIssuerAndSubjectConfirmation(
        DOMXPath $xpath,
        DOMElement $assertion,
        string $expectedIdpEntityId,
        string $expectedAcsUrl,
        int $now
    ): void {
        $issuerNodes = $xpath->query('./saml:Issuer', $assertion);
        if ($issuerNodes === false || $issuerNodes->length !== 1 || $issuerNodes->item(0) === null) {
            throw new UnexpectedValueException('SAML Assertion is missing mandatory saml:Issuer.');
        }
        $issuer = trim((string) $issuerNodes->item(0)->textContent);
        if (!hash_equals($expectedIdpEntityId, $issuer)) {
            throw new UnexpectedValueException('SAML Assertion Issuer does not match configured IdP EntityID.');
        }

        $subjNodes = $xpath->query('./saml:Subject/saml:SubjectConfirmation/saml:SubjectConfirmationData', $assertion);
        if ($subjNodes === false || $subjNodes->length === 0 || !$subjNodes->item(0) instanceof DOMElement) {
            throw new UnexpectedValueException('SAML Assertion is missing SubjectConfirmationData.');
        }
        $subjData = $subjNodes->item(0);
        $recipient = trim($subjData->getAttribute('Recipient'));
        if ($recipient === '' || !hash_equals($expectedAcsUrl, $recipient)) {
            throw new UnexpectedValueException('SAML SubjectConfirmationData Recipient mismatch.');
        }
        $subjNotOnOrAfter = $this->parseSamlTimestamp($subjData->getAttribute('NotOnOrAfter'));
        if ($subjNotOnOrAfter !== null && $subjNotOnOrAfter <= ($now - self::CLOCK_SKEW_SECONDS)) {
            throw new UnexpectedValueException('SAML SubjectConfirmationData has expired.');
        }
    }

    private function assertAudienceMatchesSp(DOMXPath $xpath, DOMElement $cond, string $expectedSpEntityId): void
    {
        $audiences = $xpath->query('./saml:AudienceRestriction/saml:Audience', $cond);
        if ($audiences !== false) {
            foreach ($audiences as $audNode) {
                if (hash_equals($expectedSpEntityId, trim((string) $audNode->textContent))) {
                    return;
                }
            }
        }

        throw new UnexpectedValueException('SAML Assertion AudienceRestriction does not include SP EntityID.');
    }

    private function parseSamlTimestamp(string $raw): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        $ts = strtotime($trimmed);
        if ($ts === false) {
            throw new UnexpectedValueException('Malformed SAML ISO-8601 timestamp: ' . $trimmed);
        }

        return $ts;
    }

    private function createSamlXPath(DOMDocument $dom): DOMXPath
    {
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('samlp', self::NS_SAMLP);
        $xpath->registerNamespace('saml', self::NS_SAML);

        return $xpath;
    }

    private function assertSamlProvider(SsoProviderConfig $provider): void
    {
        if ($provider->protocol !== SsoProtocol::Saml2) {
            throw new UnexpectedValueException('Provider "' . $provider->slug . '" is not configured for SAML 2.0.');
        }
        if ($provider->samlEntityId === null || trim($provider->samlEntityId) === ''
            || $provider->samlX509Cert === null || trim($provider->samlX509Cert) === '') {
            throw new UnexpectedValueException('SAML 2.0 provider requires saml_entity_id and saml_x509_cert.');
        }
    }
}
