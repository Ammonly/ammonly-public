<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Importer\TemplateLayoutSecuritySanitizer;
use Exception;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Twig\Environment as TwigEnvironment;
use Twig\Error\Error as TwigError;
use Twig\Extension\SandboxExtension;
use Twig\Sandbox\SecurityPolicyInterface;
use Twig\Source;

/**
 * Static template linter and precompiler verifying 100% of Twig templates in project.
 *
 * Scans template directories, validates AST tokenization, node parsing, function references,
 * optional sandbox security policy checks, and static FQCN enum() calls.
 *
 * @package App\Core\Template\Application\Service
 */
final readonly class TwigTemplateLinterService
{
    /**
     * @param list<string>|null $allowedIncludes Optional allowlist of static include targets when sandboxed.
     */
    public function __construct(
        private TwigEnvironment $twig,
        private ?SecurityPolicyInterface $sandboxPolicy = null,
        private ?array $allowedIncludes = null,
    ) {
    }

    /**
     * Lints an individual template source code or file.
     *
     * @param string $sourceCode   Raw Twig template content.
     * @param string $templateName Template relative identifier or filename.
     * @return string|null Error message with line number or null if valid.
     */
    public function lintSource(string $sourceCode, string $templateName = 'virtual_source'): ?string
    {
        try {
            $source = new Source($sourceCode, $templateName);
            $tokens = $this->twig->tokenize($source);
            $module = $this->twig->parse($tokens);

            $policy = $this->resolveSandboxPolicy();
            $sandboxErr = $policy !== null
                ? TemplateLayoutSecuritySanitizer::validateParsedTwigAst($module, $policy, $this->allowedIncludes)
                : null;

            return $sandboxErr
                ?? $this->validateStaticEnumReferences($sourceCode)
                ?? $this->validateCbacHelperCalls($sourceCode)
                ?? $this->validateHtml5SecurityContracts($sourceCode);
        } catch (TwigError $e) {
            return sprintf('%s (line %d)', $e->getRawMessage(), $e->getTemplateLine());
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }

    private function resolveSandboxPolicy(): ?SecurityPolicyInterface
    {
        if ($this->sandboxPolicy !== null) {
            return $this->sandboxPolicy;
        }
        if ($this->twig->hasExtension(SandboxExtension::class)) {
            $ext = $this->twig->getExtension(SandboxExtension::class);
            if ($ext instanceof SandboxExtension) {
                return $ext->getSecurityPolicy();
            }
        }

        return null;
    }

    /**
     * Verifies Twig 3.30 `enum('App\\...')` literal FQCN references resolve to loaded PHP enums.
     */
    private function validateStaticEnumReferences(string $sourceCode): ?string
    {
        if (!preg_match_all('/\benum\(\s*([\'"])([^\'"]+)\1\s*\)/', $sourceCode, $matches)) {
            return null;
        }

        foreach ($matches[2] as $rawClass) {
            $enumClass = ltrim(stripslashes($rawClass), '\\');
            if ($enumClass === '' || !enum_exists($enumClass)) {
                return sprintf('Invalid or non-existent enum "%s" referenced in enum().', $enumClass);
            }
        }

        return null;
    }

    /**
     * Rejects `current_user.` variable property reads and reversed `can_action(module, verb)` calls.
     */
    private function validateCbacHelperCalls(string $sourceCode): ?string
    {
        $clean = (string) preg_replace('/\{#[\s\S]*?#\}/', '', $sourceCode);
        if (preg_match('/\bcurrent_user\s*\.[a-zA-Z_]/', $clean) === 1) {
            return 'Template uses `current_user.` variable instead of `current_user().` function.';
        }
        $crudVerbs = ['create', 'edit', 'delete', 'view', 'read'];
        if (preg_match_all(
            '/can_action\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*[\'"](create|edit|delete|view|read)[\'"]\s*\)/',
            $clean,
            $matches,
            PREG_SET_ORDER
        ) > 0) {
            foreach ($matches as $m) {
                if (!in_array(strtolower($m[1]), $crudVerbs, true)) {
                    return sprintf('Reversed `%s` (expected `can_action(action, module)`).', $m[0]);
                }
            }
        }

        return null;
    }

    /**
     * Enforces OWASP HTML5 Cheat Sheet invariants:
     * - `target="_blank"` anchors MUST carry `rel="...noopener...noreferrer..."`,
     * - `<iframe>` tags MUST declare `referrerpolicy="no-referrer"`,
     * - `<script>` tags MUST NOT contain inline executable JavaScript (`src=` or `application/*json` only).
     */
    private function validateHtml5SecurityContracts(string $sourceCode): ?string
    {
        $clean = (string) preg_replace('/\{#[\s\S]*?#\}/', '', $sourceCode);

        return $this->checkTargetBlankAnchors($clean)
            ?? $this->checkIframeReferrerPolicies($clean)
            ?? $this->checkScriptTags($clean);
    }

    private function checkTargetBlankAnchors(string $clean): ?string
    {
        if (preg_match_all('/<a\b[\s\S]*?>/i', $clean, $anchors) <= 0) {
            return null;
        }
        foreach ($anchors[0] as $tag) {
            $isBlank = preg_match('/\btarget\s*=\s*["\']_blank["\']/i', $tag) === 1;
            $hasSafeRel = preg_match('/\brel\s*=\s*["\'][^"\']*noopener/i', $tag) === 1
                && preg_match('/\brel\s*=\s*["\'][^"\']*noreferrer/i', $tag) === 1;
            if ($isBlank && !$hasSafeRel) {
                return '[TWIG-TARGET-BLANK-NOOPENER] Anchor with target="_blank" must set rel="noopener noreferrer".';
            }
        }

        return null;
    }

    private function checkIframeReferrerPolicies(string $clean): ?string
    {
        if (preg_match_all('/<iframe\b[\s\S]*?>/i', $clean, $iframes) <= 0) {
            return null;
        }
        foreach ($iframes[0] as $frame) {
            if (preg_match('/\breferrerpolicy\s*=\s*["\']no-referrer["\']/i', $frame) !== 1) {
                return '[TWIG-IFRAME-REFERRER-POLICY] <iframe> must declare referrerpolicy="no-referrer".';
            }
        }

        return null;
    }

    private function checkScriptTags(string $clean): ?string
    {
        if (preg_match_all('/<script\b([^>]*)>/i', $clean, $scripts) <= 0) {
            return null;
        }
        foreach ($scripts[1] as $attrs) {
            $hasSrc = preg_match('/\bsrc\s*=/i', $attrs) === 1;
            $isJson = preg_match('/\btype\s*=\s*["\']application\/(?:ld\+)?json["\']/i', $attrs) === 1;
            if (!$hasSrc && !$isJson) {
                return '[TWIG-INLINE-PARTIAL-SCRIPT] Executable inline <script> is forbidden; '
                    . 'use external src or use_plugin_script().';
            }
        }

        return null;
    }

    /**
     * Lints a single template file by absolute path.
     *
     * @param string $filePath Absolute filesystem path to .twig file.
     * @return string|null Error message or null if valid.
     */
    public function lintFile(string $filePath): ?string
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            return "File '{$filePath}' does not exist or is not readable.";
        }

        $content = (string) file_get_contents($filePath);

        return $this->lintSource($content, basename($filePath));
    }

    /**
     * Scans and lints all .twig templates inside specified directory recursively.
     *
     * @param string $directory Absolute directory path.
     * @return array{total: int, passed: int, failed: int, errors: array<string, string>}
     */
    public function lintDirectory(string $directory): array
    {
        if (!is_dir($directory)) {
            return ['total' => 0, 'passed' => 0, 'failed' => 0, 'errors' => []];
        }

        $files = $this->collectTwigFiles($directory);
        $errors = [];
        $passed = 0;

        foreach ($files as $file) {
            $err = $this->lintFile($file);
            if ($err !== null) {
                $errors[$file] = $err;
            } else {
                $passed++;
            }
        }

        return [
            'total'  => count($files),
            'passed' => $passed,
            'failed' => count($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Collects all .twig files within target folder.
     *
     * @param string $directory Target root folder.
     * @return list<string> Absolute file paths.
     */
    private function collectTwigFiles(string $directory): array
    {
        $dirIterator = new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS);
        $iterator = new RecursiveIteratorIterator($dirIterator);
        $files = [];

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.twig')) {
                $files[] = str_replace('\\', '/', $file->getPathname());
            }
        }

        sort($files);

        return $files;
    }
}
