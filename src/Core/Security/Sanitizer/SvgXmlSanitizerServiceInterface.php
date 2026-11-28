<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sanitizer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * SVG & XML Document Sanitizer Contract.
 *
 * Enforces OWASP ASVS v5 V12.3.1, V5.3.3 and NIST SP 800-53 SI-4 controls by neutralizing
 * embedded JavaScript, external entities (XXE), and dangerous event handlers in vector files.
 *
 * @package App\Core\Security\Sanitizer
 */
interface SvgXmlSanitizerServiceInterface
{
    /**
     * Sanitizes SVG/XML content string, removing executable scripts and active content.
     *
     * @param string $content Raw SVG or XML string.
     * @return string Neutralized, safe XML markup.
     * @throws \InvalidArgumentException If payload contains malicious non-parseable structures.
     */
    public function sanitize(string $content): string;

    /**
     * Sanitizes an SVG/XML file directly on disk.
     *
     * @param string $filePath Absolute path to the file.
     * @return void
     */
    public function sanitizeFile(string $filePath): void;
}
