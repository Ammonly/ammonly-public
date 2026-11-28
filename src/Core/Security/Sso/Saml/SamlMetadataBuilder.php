<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Saml;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use DOMDocument;

/**
 * Generates SAML 2.0 Service Provider (`EntityDescriptor`) XML metadata documents.
 */
final class SamlMetadataBuilder
{
    private const string NS_MD = 'urn:oasis:names:tc:SAML:2.0:metadata';
    private const string NS_DS = 'http://www.w3.org/2000/09/xmldsig#';
    private const string SAML2_PROTOCOL = 'urn:oasis:names:tc:SAML:2.0:protocol';
    private const string BINDING_HTTP_POST = 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST';
    private const string BINDING_HTTP_REDIRECT = 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect';

    /**
     * Builds the SAML 2.0 SP metadata XML document for a specific tier and provider.
     */
    public function buildSpMetadataXml(
        SsoProviderConfig $provider,
        string $spEntityId,
        string $acsUrl,
        string $sloUrl
    ): string {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $entity = $dom->createElementNS(self::NS_MD, 'md:EntityDescriptor');
        $entity->setAttribute('entityID', $spEntityId);
        $dom->appendChild($entity);

        $spDescriptor = $dom->createElementNS(self::NS_MD, 'md:SPSSODescriptor');
        $hasSigningKey = $provider->spSigningKey !== null && trim($provider->spSigningKey) !== '';
        $spDescriptor->setAttribute('AuthnRequestsSigned', $hasSigningKey ? 'true' : 'false');
        $spDescriptor->setAttribute('WantAssertionsSigned', 'true');
        $spDescriptor->setAttribute('protocolSupportEnumeration', self::SAML2_PROTOCOL);
        $entity->appendChild($spDescriptor);

        if ($provider->spX509Cert !== null && trim($provider->spX509Cert) !== '') {
            $cleanCert = $this->stripPemHeaders($provider->spX509Cert);
            if ($cleanCert !== '') {
                $keyDesc = $dom->createElementNS(self::NS_MD, 'md:KeyDescriptor');
                $keyDesc->setAttribute('use', 'signing');
                $keyInfo = $dom->createElementNS(self::NS_DS, 'ds:KeyInfo');
                $x509Data = $dom->createElementNS(self::NS_DS, 'ds:X509Data');
                $x509Cert = $dom->createElementNS(self::NS_DS, 'ds:X509Certificate', $cleanCert);
                $x509Data->appendChild($x509Cert);
                $keyInfo->appendChild($x509Data);
                $keyDesc->appendChild($keyInfo);
                $spDescriptor->appendChild($keyDesc);
            }
        }

        foreach ([self::BINDING_HTTP_POST, self::BINDING_HTTP_REDIRECT] as $binding) {
            $slo = $dom->createElementNS(self::NS_MD, 'md:SingleLogoutService');
            $slo->setAttribute('Binding', $binding);
            $slo->setAttribute('Location', $sloUrl);
            $spDescriptor->appendChild($slo);
        }

        $formats = [
            'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress',
            'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent',
        ];
        foreach ($formats as $format) {
            $spDescriptor->appendChild($dom->createElementNS(self::NS_MD, 'md:NameIDFormat', $format));
        }

        $acs = $dom->createElementNS(self::NS_MD, 'md:AssertionConsumerService');
        $acs->setAttribute('Binding', self::BINDING_HTTP_POST);
        $acs->setAttribute('Location', $acsUrl);
        $acs->setAttribute('index', '0');
        $acs->setAttribute('isDefault', 'true');
        $spDescriptor->appendChild($acs);

        return (string) $dom->saveXML();
    }

    private function stripPemHeaders(string $pem): string
    {
        $stripped = preg_replace('/-----BEGIN[^-]+-----|-----END[^-]+-----|\s+/', '', $pem);

        return is_string($stripped) ? $stripped : '';
    }
}
