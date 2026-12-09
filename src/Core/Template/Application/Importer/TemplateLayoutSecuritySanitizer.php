<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Importer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use Twig\Node\CheckToStringNode;
use Twig\Node\Expression\Binary\RangeBinary;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\GetAttrExpression;
use Twig\Node\Expression\NameExpression;
use Twig\Node\IncludeNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Node\PrintNode;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityPolicy;
use Twig\Sandbox\SecurityPolicyInterface;
use Twig\Template;

/**
 * Security validator and sanitizer for imported shell template layouts, generated Twig ASTs,
 * and sandboxed filesystem writes before directory creation.
 */
final readonly class TemplateLayoutSecuritySanitizer
{
    public const array ALLOWED_IMPORT_INCLUDES = [
        'layouts/partials/_system_messages.twig',
    ];

    private const array TWIG_DELIMITERS = ['{{', '}}', '{%', '%}', '{#', '#}'];

    private const array IMPORT_ALLOWED_TAGS = ['if', 'set', 'block', 'include'];

    private const array IMPORT_ALLOWED_FILTERS = ['default', 'e', 'escape', 'trans'];

    private const array IMPORT_ALLOWED_FUNCTIONS = [
        'csrf_meta', 'csp_script_attr', 'asset',
        'render_position', 'has_position', 'count_position',
        'render_plugin', 'render_position_companions', 'has_configured_plugins',
    ];

    private const array IMPORT_SAFE_PRINT_FUNCTIONS = [
        'csrf_meta', 'csp_script_attr', 'asset',
        'render_position', 'render_plugin', 'render_position_companions',
    ];

    private const string FORBIDDEN_TAGS_RX = '/<\s*(?:iframe|object|embed|applet|base)\b/i';
    private const string SCRIPT_WITH_SRC_RX = '/<\s*script\b[^>]*\bsrc\s*=/i';
    private const string SLASH_EVENT_HANDLER_RX = '/<[a-z][a-z0-9:-]*\/[^>]*\bon[a-z]{2,24}\s*=/i';
    private const string DANGEROUS_URI_ATTR_RX = '/\b(?:href|src|action|formaction|srcdoc|xlink:href)\s*='
        . '\s*(?:["\']\s*)?(?:(?:javascript|vbscript)\s*:|data\s*:\s*text\/html\b)/i';

    public static function createImportSandboxPolicy(): SecurityPolicy
    {
        return new SecurityPolicy(
            self::IMPORT_ALLOWED_TAGS,
            self::IMPORT_ALLOWED_FILTERS,
            [],
            [],
            self::IMPORT_ALLOWED_FUNCTIONS
        );
    }

    public function assertNoTwigDelimiters(string $source): void
    {
        foreach (self::TWIG_DELIMITERS as $delimiter) {
            if (str_contains($source, $delimiter)) {
                throw new TemplatePackageImportException(
                    'Pre-existing or smuggled Twig template syntax is forbidden in imported template layouts.'
                );
            }
        }
    }

    public static function decodeCssEscapes(string $css): string
    {
        $cur = $css;
        for ($i = 0; $i < 4; $i++) {
            $next = (string) preg_replace('#/\*[\s\S]*?(?:\*/|\z)#', '', $cur);
            $next = (string) preg_replace('/\\\\(?:\r\n|[\r\n\f])/', '', $next);
            $next = (string) preg_replace_callback(
                '/\\\\([0-9a-fA-F]{1,6})(?:\r\n|[ \t\r\n\f])?/',
                static function (array $m): string {
                    $cp = (int) hexdec($m[1]);
                    if ($cp === 0 || ($cp >= 0xD800 && $cp <= 0xDFFF) || $cp > 0x10FFFF) {
                        return "\u{FFFD}";
                    }
                    $decodedChar = mb_chr($cp, 'UTF-8');

                    return $decodedChar !== false ? $decodedChar : "\u{FFFD}";
                },
                $next
            );
            $next = (string) preg_replace('/\\\\([^\r\n\f0-9a-fA-F])/', '$1', $next);
            $next = (string) preg_replace('/[\x00-\x08\x0B\x0E-\x1F\x7F]+/', '', $next);
            if ($next === $cur) {
                break;
            }
            $cur = $next;
        }

        return $cur;
    }

    public function assertSafeRawLayoutSource(string $phpSource): void
    {
        $this->assertNoTwigDelimiters($phpSource);

        if (preg_match(self::FORBIDDEN_TAGS_RX, $phpSource) === 1) {
            throw new TemplatePackageImportException(
                'Disallowed embedded HTML element (iframe/object/embed/applet/base) rejected in layout.'
            );
        }

        if (preg_match(self::SCRIPT_WITH_SRC_RX, $phpSource) === 1) {
            throw new TemplatePackageImportException(
                'External or src-bearing <script> tags are forbidden in imported template layouts.'
            );
        }

        $withoutPairedScripts = (string) preg_replace('#<script\b[^>]*>[\s\S]*?</script\s*>#i', '', $phpSource);
        if (preg_match('/<\s*script\b/i', $withoutPairedScripts) === 1) {
            throw new TemplatePackageImportException('Unclosed <script> tag rejected in imported template layout.');
        }

        if (preg_match(self::SLASH_EVENT_HANDLER_RX, $phpSource) === 1) {
            throw new TemplatePackageImportException(
                'Obfuscated inline event handler attribute rejected in imported template layout.'
            );
        }

        if (preg_match(self::DANGEROUS_URI_ATTR_RX, $phpSource) === 1) {
            throw new TemplatePackageImportException(
                'Dangerous URI scheme (javascript:/vbscript:/data:text/html) rejected in imported template layout.'
            );
        }
    }

    public function stripUntrustedInlineScriptsAndHandlers(string $source): string
    {
        $clean = (string) preg_replace('#<script\b[^>]*>[\s\S]*?</script\s*>#i', '', $source);
        $clean = (string) preg_replace('/([\s\/])on[a-z]{2,24}\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean);
        if (
            preg_match('/<\s*script\b/i', $clean) === 1
            || preg_match(self::FORBIDDEN_TAGS_RX, $clean) === 1
            || preg_match(self::DANGEROUS_URI_ATTR_RX, $clean) === 1
        ) {
            throw new TemplatePackageImportException('Residual unsafe HTML script/URI construct rejected in layout.');
        }

        return $clean;
    }

    /** @param list<string>|null $allowedIncludes */
    public static function validateParsedTwigAst(
        ModuleNode $module,
        SecurityPolicyInterface $policy,
        ?array $allowedIncludes = null,
    ): ?string {
        $tags = [];
        $filters = [];
        $functions = [];
        $stack = [$module];
        while ($stack !== []) {
            $node = array_pop($stack);
            if (!$node instanceof Node) {
                continue;
            }
            $nodeErr = self::inspectAstNode($node, $tags, $filters, $functions, $allowedIncludes);
            if ($nodeErr !== null) {
                return $nodeErr;
            }
            foreach ($node as $child) {
                $stack[] = $child;
            }
        }
        try {
            $policy->checkSecurity(array_keys($tags), array_keys($filters), array_keys($functions));
        } catch (SecurityError $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** Ensures parent directories exist strictly inside `$baseDir` and returns canonical writable file path. */
    public static function resolveAndPrepareWritablePath(
        string $baseDir, string $relativePath, int $dirMode = 0750,
    ): string {
        $segments = self::extractValidatedSegments($relativePath);
        $realBase = realpath($baseDir);
        if ($realBase === false || !is_dir($realBase) || is_link($baseDir)) {
            throw new TemplatePackageImportException('Invalid sandbox base directory for template import.');
        }
        $cursor = $realBase;
        foreach (array_slice($segments, 0, -1) as $segment) {
            $cursor = self::ensureSingleSafeChildDir($realBase, $cursor, $segment, $dirMode, $relativePath);
        }
        $target = SafeStoragePathResolver::resolveWritable($realBase, implode('/', $segments));
        if ($target === null) {
            throw new TemplatePackageImportException('Unsafe destination path blocked: ' . $relativePath);
        }

        return $target;
    }

    /** @return non-empty-list<string> */
    private static function extractValidatedSegments(string $relativePath): array
    {
        if (str_contains($relativePath, "\0") || trim($relativePath) === '') {
            throw new TemplatePackageImportException('Empty or null-byte destination path blocked.');
        }

        $normalized = str_replace('\\', '/', $relativePath);
        if (str_starts_with($normalized, '/') || str_ends_with($normalized, '/')) {
            throw new TemplatePackageImportException('Unsafe absolute or directory path blocked: ' . $relativePath);
        }

        $segments = explode('/', $normalized);
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || str_contains($seg, ':')) {
                throw new TemplatePackageImportException('Path traversal segment blocked: ' . $relativePath);
            }
        }

        return $segments;
    }

    private static function ensureSingleSafeChildDir(
        string $realBase,
        string $cursor,
        string $segment,
        int $dirMode,
        string $originalRel,
    ): string {
        $candidate = $cursor . DIRECTORY_SEPARATOR . $segment;
        if (is_link($candidate)) {
            throw new TemplatePackageImportException('Symlink directory segment blocked: ' . $originalRel);
        }

        if (is_dir($candidate)) {
            $realCand = realpath($candidate);
            if ($realCand === false || !SafeStoragePathResolver::isWithinBoundary($realBase, $realCand, false)) {
                throw new TemplatePackageImportException('Directory boundary escape blocked: ' . $originalRel);
            }

            return $realCand;
        }

        $validatedDir = SafeStoragePathResolver::resolveWritable($cursor, $segment);
        if ($validatedDir === null) {
            throw new TemplatePackageImportException('Unsafe directory path blocked: ' . $originalRel);
        }
        SafeDirectory::ensure($validatedDir, $dirMode);
        $realCreated = realpath($validatedDir);
        if ($realCreated === false || !SafeStoragePathResolver::isWithinBoundary($realBase, $realCreated, false)) {
            throw new TemplatePackageImportException('Created directory failed boundary verification: ' . $originalRel);
        }

        return $realCreated;
    }

    /**
     * @param array<string, bool> $tags
     * @param array<string, bool> $filters
     * @param array<string, bool> $functions
     * @param list<string>|null   $allowedIncludes
     */
    private static function inspectAstNode(
        Node $node,
        array &$tags,
        array &$filters,
        array &$functions,
        ?array $allowedIncludes,
    ): ?string {
        $tag = $node->getNodeTag();
        if ($tag !== null && $tag !== '') {
            $tags[$tag] = true;
        }
        if ($node instanceof PrintNode && !self::isEscapedOrApprovedPrintNode($node)) {
            return 'Unescaped or "raw" output expression is forbidden in sandboxed imported templates.';
        }
        if ($node->hasAttribute('sandboxed_function_name')) {
            $functions[(string) $node->getAttribute('sandboxed_function_name')] = true;
        }

        return self::recordAndValidateExpressionNode($node, $filters, $functions)
            ?? (($node instanceof IncludeNode && $allowedIncludes !== null)
                ? self::validateIncludeTarget($node, $allowedIncludes)
                : null);
    }

    /**
     * @param array<string, bool> $filters
     * @param array<string, bool> $functions
     */
    private static function recordAndValidateExpressionNode(Node $node, array &$filters, array &$functions): ?string
    {
        if ($node instanceof FilterExpression) {
            $filters[self::resolveCallableNodeName($node)] = true;
        } elseif ($node instanceof RangeBinary) {
            $functions['range'] = true;
        } elseif ($node instanceof FunctionExpression) {
            $fnName = self::resolveCallableNodeName($node);
            $functions[$fnName] = true;
            if (in_array($fnName, ['csrf_meta', 'csp_script_attr'], true) && count($node->getNode('arguments')) > 0) {
                return sprintf('Function "%s" does not accept arguments in imported templates.', $fnName);
            }
        }

        return $node instanceof GetAttrExpression ? self::validateGetAttrExpression($node) : null;
    }

    /** @param list<string> $allowedIncludes */
    private static function validateIncludeTarget(IncludeNode $node, array $allowedIncludes): ?string
    {
        $expr = $node->getNode('expr');
        if (!$expr instanceof ConstantExpression || !is_string($expr->getAttribute('value'))) {
            return 'Dynamic include targets are forbidden in imported templates.';
        }

        $target = $expr->getAttribute('value');
        if (!in_array($target, $allowedIncludes, true)) {
            return sprintf('Include target "%s" is not allowed in imported templates.', $target);
        }

        return null;
    }

    private static function isEscapedOrApprovedPrintNode(PrintNode $node): bool
    {
        $expr = $node->getNode('expr');
        while ($expr instanceof CheckToStringNode) {
            $expr = $expr->getNode('expr');
        }
        if ($expr instanceof FilterExpression) {
            return in_array(self::resolveCallableNodeName($expr), ['escape', 'e'], true);
        }
        if ($expr instanceof FunctionExpression) {
            return in_array(self::resolveCallableNodeName($expr), self::IMPORT_SAFE_PRINT_FUNCTIONS, true);
        }

        return $expr instanceof NameExpression && (string) $expr->getAttribute('name') === 'content';
    }

    private static function resolveCallableNodeName(Node $node): string
    {
        if ($node->hasAttribute('twig_callable')) {
            $callable = $node->getAttribute('twig_callable');
            if (is_object($callable) && method_exists($callable, 'getName')) {
                return (string) $callable->getName();
            }
        }

        return $node->hasAttribute('name') ? (string) $node->getAttribute('name') : '';
    }

    private static function validateGetAttrExpression(GetAttrExpression $node): ?string
    {
        if ($node->getAttribute('type') === Template::METHOD_CALL) {
            return 'Direct object method calls are forbidden in sandboxed imported templates.';
        }
        $target = $node->getNode('node');
        $attr = $node->getNode('attribute');
        $allowedRoots = ['style_config', 'active_shell_template'];
        if (
            !$target instanceof NameExpression
            || !in_array((string) $target->getAttribute('name'), $allowedRoots, true)
            || !$attr instanceof ConstantExpression
            || !is_string($attr->getAttribute('value'))
            || preg_match('/\A\w+\z/', $attr->getAttribute('value')) !== 1
        ) {
            return 'Unapproved object or dynamic attribute access is forbidden in sandboxed imported templates.';
        }

        return null;
    }
}
