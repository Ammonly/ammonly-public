<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Saml;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Domain\Model\FederatedIdentityClaims;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use DOMElement;
use DOMXPath;
use UnexpectedValueException;

/**
 * Extracts normalized `FederatedIdentityClaims` (`NameID`, `SessionIndex`, `AuthnContextClassRef`,
 * and mapped `AttributeStatement` attributes) from a cryptographically verified SAML 2.0 Assertion.
 */
final class SamlClaimsExtractor
{
    /**
     * Extracts federated identity claims from a verified `saml:Assertion` node.
     */
    public function extract(
        DOMXPath $xpath,
        DOMElement $assertion,
        SsoProviderConfig $provider,
        ?string $returnPath,
        ?int $stepUpUserId
    ): FederatedIdentityClaims {
        $nameIdNodes = $xpath->query('./saml:Subject/saml:NameID', $assertion);
        if ($nameIdNodes === false || $nameIdNodes->length !== 1 || $nameIdNodes->item(0) === null) {
            throw new UnexpectedValueException('SAML Assertion is missing saml:NameID.');
        }
        $nameIdNode = $nameIdNodes->item(0);
        $nameId = trim((string) $nameIdNode->textContent);

        $attributes = $this->extractAttributeMap($xpath, $assertion);
        $map = $provider->attributeMapping;

        $email = $this->firstAttr($attributes, [
            $map['email'] ?? '',
            'email',
            'mail',
            'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress',
        ]);
        if ($email === null && str_contains($nameId, '@')) {
            $email = $nameId;
        }
        $rawVerified = $this->firstAttr($attributes, [
            $map['email_verified'] ?? '',
            'email_verified',
            'verified_email',
            'urn:oasis:names:tc:SAML:attribute:email-verified',
        ]);
        $emailVerified = $email !== null
            && $email !== ''
            && $rawVerified !== null
            && in_array(strtolower(trim($rawVerified)), ['true', '1'], true);

        $firstName = $this->firstAttr($attributes, [
            $map['first_name'] ?? '',
            'first_name',
            'givenName',
            'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname',
        ]);
        $lastName = $this->firstAttr($attributes, [
            $map['last_name'] ?? '',
            'last_name',
            'sn',
            'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname',
        ]);
        $username = $this->firstAttr($attributes, [
            $map['preferred_username'] ?? '',
            'preferred_username',
            'uid',
            'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name',
        ]);
        $groups = $this->multiAttr($attributes, [
            $map['groups'] ?? '',
            'groups',
            'memberOf',
            'http://schemas.xmlsoap.org/claims/Group',
        ]);

        $authnNodes = $xpath->query('./saml:AuthnStatement', $assertion);
        $sessionIndex = null;
        if ($authnNodes !== false && $authnNodes->length > 0 && $authnNodes->item(0) instanceof DOMElement) {
            $rawIdx = trim($authnNodes->item(0)->getAttribute('SessionIndex'));
            $sessionIndex = $rawIdx !== '' ? $rawIdx : null;
        }

        $ctxNodes = $xpath->query(
            './saml:AuthnStatement/saml:AuthnContext/saml:AuthnContextClassRef',
            $assertion
        );
        $authnCtx = ($ctxNodes !== false && $ctxNodes->length > 0 && $ctxNodes->item(0) !== null)
            ? trim((string) $ctxNodes->item(0)->textContent)
            : null;

        return new FederatedIdentityClaims(
            subject: $nameId,
            email: $email,
            emailVerified: $emailVerified,
            firstName: $firstName,
            lastName: $lastName,
            preferredUsername: $username,
            groups: $groups,
            amr: [],
            authnContextClassRef: $authnCtx !== '' ? $authnCtx : null,
            sessionIndex: $sessionIndex,
            returnPath: $returnPath,
            stepUpUserId: $stepUpUserId
        );
    }

    /**
     * @return array<string, list<string>>
     */
    private function extractAttributeMap(DOMXPath $xpath, DOMElement $assertion): array
    {
        $attrs = [];
        $nodes = $xpath->query('./saml:AttributeStatement/saml:Attribute', $assertion);
        if ($nodes === false) {
            return [];
        }

        foreach ($nodes as $attrNode) {
            if (!$attrNode instanceof DOMElement) {
                continue;
            }
            $name = trim($attrNode->getAttribute('Name'));
            if ($name === '') {
                continue;
            }
            $values = [];
            $valNodes = $xpath->query('./saml:AttributeValue', $attrNode);
            if ($valNodes !== false) {
                foreach ($valNodes as $v) {
                    $txt = trim((string) $v->textContent);
                    if ($txt !== '') {
                        $values[] = $txt;
                    }
                }
            }
            $attrs[$name] = array_merge($attrs[$name] ?? [], $values);
        }

        return $attrs;
    }

    /**
     * @param array<string, list<string>> $attrs
     * @param list<string> $keys
     */
    private function firstAttr(array $attrs, array $keys): ?string
    {
        foreach ($keys as $key) {
            if ($key !== '' && isset($attrs[$key][0]) && $attrs[$key][0] !== '') {
                return $attrs[$key][0];
            }
        }

        return null;
    }

    /**
     * @param array<string, list<string>> $attrs
     * @param list<string> $keys
     * @return list<string>
     */
    private function multiAttr(array $attrs, array $keys): array
    {
        foreach ($keys as $key) {
            if ($key !== '' && isset($attrs[$key]) && $attrs[$key] !== []) {
                return $attrs[$key];
            }
        }

        return [];
    }
}
