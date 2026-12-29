<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use DOMDocument;
use LibXMLError;

/**
 * Offline local XML Schema (XSD) validator for KSeF FA(3) v1-0E documents (LIBXML_NONET).
 */
final readonly class Fa3XsdValidatorService
{
    public function __construct(
        private Fa3SchemaRegistry $registry = new Fa3SchemaRegistry(),
    ) {
    }

    /**
     * Validates an XML payload against the local FA(3) XSD file without external network access.
     *
     * @return list<string> Empty list on valid XML, or list of XSD violation messages.
     */
    public function validateXml(string $xmlContent): array
    {
        $preCheckError = $this->checkPayloadAndSchemaFile($xmlContent);
        if ($preCheckError !== null) {
            return [$preCheckError];
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $dom = new DOMDocument();
        $loaded = $dom->loadXML(trim($xmlContent), LIBXML_NONET | LIBXML_NOBLANKS);
        if (!$loaded) {
            $errors = $this->collectLibXmlErrors(libxml_get_errors());
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            return $errors !== [] ? $errors : ['XSD-PARSE: Malformed XML document.'];
        }

        $isValid = $dom->schemaValidate($this->registry->xsdFilePath());
        $errors = $isValid ? [] : $this->collectLibXmlErrors(libxml_get_errors());

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $errors;
    }

    /**
     * Asserts that the given XML document conforms strictly to FA(3) XSD.
     */
    public function assertValidXml(string $xmlContent): void
    {
        $violations = $this->validateXml($xmlContent);
        if ($violations !== []) {
            throw InvoiceDomainException::validationFailed($violations);
        }
    }

    private function checkPayloadAndSchemaFile(string $xmlContent): ?string
    {
        $trimmed = trim($xmlContent);
        if ($trimmed === '' || stripos($trimmed, '<!DOCTYPE') !== false || stripos($trimmed, '<!ENTITY') !== false) {
            return 'XSD-XXE-GUARD: Empty or DTD/ENTITY-bearing XML payload rejected.';
        }

        $xsdPath = $this->registry->xsdFilePath();

        return !is_file($xsdPath)
            ? 'XSD-MISSING: Local FA(3) schema file not found at ' . $xsdPath
            : null;
    }

    /**
     * @param list<LibXMLError> $rawErrors
     * @return list<string>
     */
    private function collectLibXmlErrors(array $rawErrors): array
    {
        $formatted = [];
        foreach ($rawErrors as $err) {
            $formatted[] = sprintf('Line %d: %s', $err->line, trim($err->message));
        }

        return $formatted;
    }
}
