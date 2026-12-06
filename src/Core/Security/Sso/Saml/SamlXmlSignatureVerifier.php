<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Saml;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DOMDocument;
use DOMElement;
use DOMXPath;
use UnexpectedValueException;

/**
 * Hardened XML Digital Signature (`XMLDSig`) verifier for SAML 2.0 messages, enforcing strict
 * XXE prevention (`LIBXML_NONET`, DTD/ENTITY rejection) and XML Signature Wrapping (XSW) defenses.
 */
final class SamlXmlSignatureVerifier
{
    public const string NS_DS = 'http://www.w3.org/2000/09/xmldsig#';
    public const string NS_EC = 'http://www.w3.org/2001/10/xml-exc-c14n#';
    private const string WHITESPACE_REGEX = '/\s+/';

    private const array SIGNATURE_ALGORITHMS = [
        'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256' => OPENSSL_ALGO_SHA256,
        'http://www.w3.org/2001/04/xmldsig-more#rsa-sha384' => OPENSSL_ALGO_SHA384,
        'http://www.w3.org/2001/04/xmldsig-more#rsa-sha512' => OPENSSL_ALGO_SHA512,
    ];

    private const array DIGEST_ALGORITHMS = [
        'http://www.w3.org/2001/04/xmlenc#sha256'        => 'sha256',
        'http://www.w3.org/2001/04/xmldsig-more#sha384'  => 'sha384',
        'http://www.w3.org/2001/04/xmlenc#sha512'        => 'sha512',
    ];

    /**
     * Parses raw XML safely with network/DTD entities forbidden and global `@ID` uniqueness verified.
     *
     * The document is loaded byte-faithfully (no `LIBXML_NOBLANKS` / `LIBXML_NSCLEAN`): XML-DSig digests cover the
     * IdP's original whitespace, so dropping blank text nodes rejects valid pretty-printed assertions.
     */
    public function loadSafeXmlDocument(string $rawXml): DOMDocument
    {
        $trimmed = trim($rawXml);
        if ($trimmed === '' || strlen($trimmed) > 524288) {
            throw new UnexpectedValueException('SAML XML payload is empty or exceeds maximum safe size.');
        }

        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $trimmed) === 1) {
            throw new UnexpectedValueException('Forbidden XML DOCTYPE or ENTITY declaration detected (XXE defense).');
        }

        $prevInternal = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new DOMDocument();
        $loaded = $dom->loadXML($trimmed, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prevInternal);

        if (!$loaded || !$dom->documentElement instanceof DOMElement) {
            throw new UnexpectedValueException('Malformed SAML XML document.');
        }
        if ($dom->doctype !== null) {
            throw new UnexpectedValueException('XML DTD nodes are strictly forbidden.');
        }

        $this->assertGlobalIdUniqueness($dom);

        return $dom;
    }

    /**
     * Returns true if `$element` has a direct `./ds:Signature` child element.
     */
    public function hasDirectSignature(DOMElement $element): bool
    {
        return $this->findDirectSignatureNode($element) !== null;
    }

    /**
     * Verifies the enveloped `ds:Signature` directly attached to `$targetElement` against `$idpX509Cert`.
     */
    public function verifyElementSignature(DOMElement $targetElement, string $idpX509Cert): void
    {
        $signatureNode = $this->findDirectSignatureNode($targetElement);
        if ($signatureNode === null) {
            throw new UnexpectedValueException('Target SAML element does not contain a direct ds:Signature child.');
        }

        $doc = $targetElement->ownerDocument;
        if (!$doc instanceof DOMDocument) {
            throw new UnexpectedValueException('Target SAML element is detached from owner DOMDocument.');
        }

        $xpath = $this->createDsXPath($doc);
        $signedInfoList = $xpath->query('./ds:SignedInfo', $signatureNode);
        if ($signedInfoList === false || $signedInfoList->length !== 1
            || !$signedInfoList->item(0) instanceof DOMElement) {
            throw new UnexpectedValueException('XML Signature must contain exactly one ds:SignedInfo element.');
        }
        $signedInfo = $signedInfoList->item(0);

        $reference = $this->extractSingleValidatedReference($xpath, $signedInfo, $targetElement);
        [$c14nExclusive, $c14nComments, $inclusivePrefixes] = $this->resolveC14nMode($xpath, $signedInfo);
        $opensslAlg = $this->resolveSignatureAlgorithm($xpath, $signedInfo);

        $canonicalSignedInfo = $signedInfo->C14N(
            $c14nExclusive,
            $c14nComments,
            null,
            $inclusivePrefixes !== [] ? $inclusivePrefixes : null
        );
        if (!is_string($canonicalSignedInfo) || $canonicalSignedInfo === '') {
            throw new UnexpectedValueException('Failed to canonicalize ds:SignedInfo.');
        }

        $sigValRaw = $this->readSingleNodeText($xpath, './ds:SignatureValue', $signatureNode);
        $sigBytes = base64_decode(preg_replace(self::WHITESPACE_REGEX, '', $sigValRaw) ?? '', true);
        if ($sigBytes === false || $sigBytes === '') {
            throw new UnexpectedValueException('Malformed base64 ds:SignatureValue.');
        }

        $certPem = self::normalizeX509Certificate($idpX509Cert);
        $verifyStatus = openssl_verify($canonicalSignedInfo, $sigBytes, $certPem, $opensslAlg);
        if ($verifyStatus !== 1) {
            throw new UnexpectedValueException('SAML XML cryptographic signature verification failed.');
        }

        $this->verifyReferenceDigest($xpath, $reference, $targetElement, $signatureNode);
    }

    public static function normalizeX509Certificate(string $rawCert): string
    {
        $clean = preg_replace('/-----BEGIN[^-]+-----|-----END[^-]+-----|\s+/', '', $rawCert);
        if (!is_string($clean) || $clean === '') {
            throw new UnexpectedValueException('Configured IdP X.509 certificate is empty.');
        }

        return "-----BEGIN CERTIFICATE-----\n"
            . chunk_split($clean, 64, "\n")
            . "-----END CERTIFICATE-----\n";
    }

    private function assertGlobalIdUniqueness(DOMDocument $dom): void
    {
        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//*[@ID]');
        if ($nodes === false) {
            return;
        }

        $seen = [];
        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $id = $node->getAttribute('ID');
            if ($id === '' || preg_match('/^[A-Za-z_][\w.\-]*$/', $id) !== 1) {
                throw new UnexpectedValueException('Invalid XML ID attribute format in SAML document.');
            }
            if (isset($seen[$id])) {
                throw new UnexpectedValueException('Duplicate XML ID attribute detected (XSW attack defense).');
            }
            $seen[$id] = true;
        }
    }

    private function findDirectSignatureNode(DOMElement $element): ?DOMElement
    {
        $found = null;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === self::NS_DS
                && $child->localName === 'Signature') {
                if ($found !== null) {
                    throw new UnexpectedValueException(
                        'Multiple ds:Signature elements found on a single SAML element.'
                    );
                }
                $found = $child;
            }
        }

        return $found;
    }

    private function extractSingleValidatedReference(
        DOMXPath $xpath,
        DOMElement $signedInfo,
        DOMElement $targetElement
    ): DOMElement {
        $refs = $xpath->query('./ds:Reference', $signedInfo);
        if ($refs === false || $refs->length !== 1 || !$refs->item(0) instanceof DOMElement) {
            throw new UnexpectedValueException('ds:SignedInfo must contain exactly one ds:Reference.');
        }

        $ref = $refs->item(0);
        $targetId = $targetElement->getAttribute('ID');
        $uri = $ref->getAttribute('URI');
        if ($targetId === '' || $uri !== '#' . $targetId) {
            throw new UnexpectedValueException('ds:Reference URI does not match signed target ID (XSW defense).');
        }

        return $ref;
    }

    /**
     * @return array{0: bool, 1: bool, 2: list<string>}
     */
    private function resolveC14nMode(DOMXPath $xpath, DOMElement $signedInfo): array
    {
        $c14nNodes = $xpath->query('./ds:CanonicalizationMethod', $signedInfo);
        if ($c14nNodes === false || $c14nNodes->length !== 1 || !$c14nNodes->item(0) instanceof DOMElement) {
            throw new UnexpectedValueException('Missing ds:CanonicalizationMethod.');
        }

        $c14nEl = $c14nNodes->item(0);
        $alg = $c14nEl->getAttribute('Algorithm');
        [$exclusive, $comments] = $this->parseC14nAlgorithm($alg);
        $prefixes = $exclusive ? $this->readInclusivePrefixes($xpath, $c14nEl) : [];

        return [$exclusive, $comments, $prefixes];
    }

    private function resolveSignatureAlgorithm(DOMXPath $xpath, DOMElement $signedInfo): int
    {
        $sigMethodNodes = $xpath->query('./ds:SignatureMethod', $signedInfo);
        if ($sigMethodNodes === false || $sigMethodNodes->length !== 1
            || !$sigMethodNodes->item(0) instanceof DOMElement) {
            throw new UnexpectedValueException('Missing ds:SignatureMethod.');
        }

        $alg = $sigMethodNodes->item(0)->getAttribute('Algorithm');
        if (!isset(self::SIGNATURE_ALGORITHMS[$alg])) {
            throw new UnexpectedValueException('Unsupported or weak XML SignatureMethod: ' . $alg);
        }

        return self::SIGNATURE_ALGORITHMS[$alg];
    }

    private function verifyReferenceDigest(
        DOMXPath $xpath,
        DOMElement $reference,
        DOMElement $targetElement,
        DOMElement $signatureNode
    ): void {
        $digestMethodNodes = $xpath->query('./ds:DigestMethod', $reference);
        if ($digestMethodNodes === false || $digestMethodNodes->length !== 1
            || !$digestMethodNodes->item(0) instanceof DOMElement) {
            throw new UnexpectedValueException('Missing ds:DigestMethod.');
        }
        $digestAlgUri = $digestMethodNodes->item(0)->getAttribute('Algorithm');
        if (!isset(self::DIGEST_ALGORITHMS[$digestAlgUri])) {
            throw new UnexpectedValueException('Unsupported or weak XML DigestMethod: ' . $digestAlgUri);
        }

        [$exclusive, $comments, $prefixes] = $this->validateReferenceTransforms($xpath, $reference);
        $expectedDigestB64 = $this->readSingleNodeText($xpath, './ds:DigestValue', $reference);
        $expectedDigest = base64_decode(preg_replace(self::WHITESPACE_REGEX, '', $expectedDigestB64) ?? '', true);
        if ($expectedDigest === false || $expectedDigest === '') {
            throw new UnexpectedValueException('Malformed base64 ds:DigestValue.');
        }

        $nextSibling = $signatureNode->nextSibling;
        $targetElement->removeChild($signatureNode);
        try {
            $canonicalTarget = $targetElement->C14N(
                $exclusive,
                $comments,
                null,
                $prefixes !== [] ? $prefixes : null
            );
        } finally {
            if ($nextSibling !== null) {
                $targetElement->insertBefore($signatureNode, $nextSibling);
            } else {
                $targetElement->appendChild($signatureNode);
            }
        }

        if (!is_string($canonicalTarget) || $canonicalTarget === '') {
            throw new UnexpectedValueException('Failed to canonicalize signed SAML element.');
        }

        $actualDigest = hash(self::DIGEST_ALGORITHMS[$digestAlgUri], $canonicalTarget, true);
        if (!hash_equals($expectedDigest, $actualDigest)) {
            throw new UnexpectedValueException('SAML XML reference digest mismatch.');
        }
    }

    /**
     * @return array{0: bool, 1: bool, 2: list<string>}
     */
    private function validateReferenceTransforms(DOMXPath $xpath, DOMElement $reference): array
    {
        $transforms = $xpath->query('./ds:Transforms/ds:Transform', $reference);
        if ($transforms === false || $transforms->length < 1 || $transforms->length > 2) {
            throw new UnexpectedValueException('Invalid XML ds:Transforms chain.');
        }

        $sawEnveloped = false;
        $exclusive = true;
        $comments = false;
        $prefixes = [];

        foreach ($transforms as $t) {
            if (!$t instanceof DOMElement) {
                continue;
            }
            $alg = $t->getAttribute('Algorithm');
            if ($alg === 'http://www.w3.org/2000/09/xmldsig#enveloped-signature') {
                $sawEnveloped = true;
                continue;
            }
            [$exclusive, $comments] = $this->parseC14nAlgorithm($alg);
            if ($exclusive) {
                $prefixes = $this->readInclusivePrefixes($xpath, $t);
            }
        }

        if (!$sawEnveloped) {
            throw new UnexpectedValueException('SAML ds:Reference must include enveloped-signature transform.');
        }

        return [$exclusive, $comments, $prefixes];
    }

    /**
     * @return array{0: bool, 1: bool}
     */
    private function parseC14nAlgorithm(string $alg): array
    {
        return match ($alg) {
            'http://www.w3.org/2001/10/xml-exc-c14n#'              => [true, false],
            'http://www.w3.org/2001/10/xml-exc-c14n#WithComments'  => [true, true],
            'http://www.w3.org/TR/2001/REC-xml-c14n-20010315'      => [false, false],
            'http://www.w3.org/TR/2001/REC-xml-c14n-20010315#WithComments' => [false, true],
            default => throw new UnexpectedValueException('Unsupported XML canonicalization algorithm: ' . $alg),
        };
    }

    /**
     * @return list<string>
     */
    private function readInclusivePrefixes(DOMXPath $xpath, DOMElement $parent): array
    {
        $incNodes = $xpath->query('./ec:InclusiveNamespaces', $parent);
        if ($incNodes === false || $incNodes->length === 0 || !$incNodes->item(0) instanceof DOMElement) {
            return [];
        }

        $raw = trim($incNodes->item(0)->getAttribute('PrefixList'));
        if ($raw === '') {
            return [];
        }

        $parts = preg_split(self::WHITESPACE_REGEX, $raw) ?: [];

        return array_values(array_filter($parts, static fn(string $p): bool => $p !== ''));
    }

    private function readSingleNodeText(DOMXPath $xpath, string $expr, DOMElement $ctx): string
    {
        $nodes = $xpath->query($expr, $ctx);
        if ($nodes === false || $nodes->length !== 1 || $nodes->item(0) === null) {
            throw new UnexpectedValueException('Missing mandatory XMLDSig element: ' . $expr);
        }

        return trim((string) $nodes->item(0)->textContent);
    }

    private function createDsXPath(DOMDocument $doc): DOMXPath
    {
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('ds', self::NS_DS);
        $xpath->registerNamespace('ec', self::NS_EC);

        return $xpath;
    }
}
