<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Saml;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Domain\Model\SsoProtocol;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Core\Security\Sso\Domain\Repository\SsoAuthStateRepositoryInterface;
use App\Core\Time\Domain\Contract\NtpTimeSyncServiceInterface;
use DOMDocument;
use UnexpectedValueException;

/**
 * Builds SAML 2.0 `AuthnRequest` HTTP-Redirect URLs with atomic `InResponseTo` state persistence
 * and optional RSA-SHA256 query-string signing.
 */
final readonly class SamlAuthnRequestBuilder
{
    private const string NS_SAMLP = 'urn:oasis:names:tc:SAML:2.0:protocol';
    private const string NS_SAML = 'urn:oasis:names:tc:SAML:2.0:assertion';
    private const string BINDING_HTTP_POST = 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST';
    private const string SIG_ALG_RSA_SHA256 = 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256';
    private const int STATE_TTL_SECONDS = 300;

    public function __construct(
        private SsoAuthStateRepositoryInterface $stateRepository,
        private NtpTimeSyncServiceInterface $ntpClock
    ) {
    }

    /**
     * Builds an HTTP-Redirect `AuthnRequest` URL and persists the request state for `InResponseTo` verification.
     *
     * @return array{redirect_url: string, request_id: string, relay_state: string}
     */
    public function initiateAuthnRequest(
        SsoProviderConfig $provider,
        string $spEntityId,
        string $acsUrl,
        int $tierId,
        ?string $returnPath = null,
        ?int $stepUpUserId = null,
        ?string $sessionBindingToken = null
    ): array {
        if ($provider->protocol !== SsoProtocol::Saml2) {
            throw new UnexpectedValueException('Provider "' . $provider->slug . '" is not configured for SAML 2.0.');
        }
        $ssoUrl = $provider->samlSsoUrl !== null ? trim($provider->samlSsoUrl) : '';
        if ($ssoUrl === '') {
            throw new UnexpectedValueException('SAML 2.0 provider "' . $provider->slug . '" is missing saml_sso_url.');
        }
        $ssoUrl = SamlRedirectBindingHelper::assertHttpsRedirectUrl($ssoUrl, 'saml_sso_url');

        $requestId = '_' . bin2hex(random_bytes(20));
        $relayState = bin2hex(random_bytes(24));
        $issueInstant = gmdate('Y-m-d\TH:i:s\Z', $this->ntpClock->getAdjustedTimestamp());

        $metadata = ['acs_url' => $acsUrl, 'sp_entity_id' => $spEntityId];
        if ($sessionBindingToken !== null && $sessionBindingToken !== '') {
            $metadata['session_binding_hash'] = hash('sha256', $sessionBindingToken);
        }

        $this->stateRepository->storeState(
            $relayState,
            SsoAuthStateRepositoryInterface::TYPE_SAML_AUTHN,
            $tierId,
            self::STATE_TTL_SECONDS,
            $provider->id,
            [
                'saml_request_id' => $requestId,
                'return_path'     => $returnPath,
                'step_up_user_id' => $stepUpUserId,
                'metadata'        => $metadata,
            ]
        );

        $xml = $this->buildAuthnRequestXml(
            $requestId,
            $issueInstant,
            $ssoUrl,
            $acsUrl,
            $spEntityId,
            $stepUpUserId !== null
        );

        $redirectUrl = $this->buildHttpRedirectUrl($ssoUrl, 'SAMLRequest', $xml, $relayState, $provider->spSigningKey);

        return [
            'redirect_url' => $redirectUrl,
            'request_id'   => $requestId,
            'relay_state'  => $relayState,
        ];
    }

    /**
     * Encodes a SAML XML message using the SAML 2.0 HTTP-Redirect DEFLATE binding and optional RSA-SHA256 signature.
     */
    public function buildHttpRedirectUrl(
        string $endpointUrl,
        string $paramName,
        string $xmlPayload,
        ?string $relayState = null,
        ?string $spSigningKeyPem = null
    ): string {
        $safeEndpointUrl = SamlRedirectBindingHelper::assertHttpsRedirectUrl($endpointUrl, 'redirect endpoint');
        $deflated = gzdeflate($xmlPayload, 9);
        if ($deflated === false) {
            throw new UnexpectedValueException('Failed to DEFLATE SAML XML payload.');
        }

        $queryParts = [$paramName . '=' . rawurlencode(base64_encode($deflated))];
        if ($relayState !== null && $relayState !== '') {
            $queryParts[] = 'RelayState=' . rawurlencode($relayState);
        }

        if ($spSigningKeyPem !== null && trim($spSigningKeyPem) !== '') {
            $queryParts[] = 'SigAlg=' . rawurlencode(self::SIG_ALG_RSA_SHA256);
            $signingPayload = implode('&', $queryParts);
            $signature = '';
            $ok = openssl_sign($signingPayload, $signature, $spSigningKeyPem, OPENSSL_ALGO_SHA256);
            if (!$ok) {
                throw new UnexpectedValueException(
                    'Failed to sign SAML HTTP-Redirect query string with sp_signing_key.'
                );
            }
            $queryParts[] = 'Signature=' . rawurlencode(base64_encode($signature));
        }

        $sep = str_contains($safeEndpointUrl, '?') ? '&' : '?';

        return $safeEndpointUrl . $sep . implode('&', $queryParts);
    }

    private function buildAuthnRequestXml(
        string $requestId,
        string $issueInstant,
        string $destination,
        string $acsUrl,
        string $spEntityId,
        bool $forceAuthn
    ): string {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $req = $dom->createElementNS(self::NS_SAMLP, 'samlp:AuthnRequest');
        $req->setAttribute('ID', $requestId);
        $req->setAttribute('Version', '2.0');
        $req->setAttribute('IssueInstant', $issueInstant);
        $req->setAttribute('Destination', $destination);
        $req->setAttribute('ProtocolBinding', self::BINDING_HTTP_POST);
        $req->setAttribute('AssertionConsumerServiceURL', $acsUrl);
        if ($forceAuthn) {
            $req->setAttribute('ForceAuthn', 'true');
        }
        $dom->appendChild($req);

        $issuer = $dom->createElementNS(self::NS_SAML, 'saml:Issuer', $spEntityId);
        $req->appendChild($issuer);

        $nameIdPolicy = $dom->createElementNS(self::NS_SAMLP, 'samlp:NameIDPolicy');
        $nameIdPolicy->setAttribute('AllowCreate', 'true');
        $req->appendChild($nameIdPolicy);

        return (string) $dom->saveXML($req);
    }
}
