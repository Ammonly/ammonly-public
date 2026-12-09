<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Importer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Application\Service\PositionFallbackResolver;

/**
 * Transpiles shell template layouts (`index.php`, `login.php`, `component.php`,
 * `error.php`, and `chromes/*.php`) into pure, PHP-free, XSS-safe Ammonly Twig templates.
 */
final readonly class TemplateLayoutToTwigTranspiler
{
    private const string NON_SLUG_CHARS_RX = '/[^\w-]/';
    private const string SAFE_COUNT_EXPR_RX = '/^[a-zA-Z0-9_\-\s()]+$/';

    private TemplateLayoutSecuritySanitizer $securitySanitizer;

    public function __construct(?TemplateLayoutSecuritySanitizer $securitySanitizer = null)
    {
        $this->securitySanitizer = $securitySanitizer ?? new TemplateLayoutSecuritySanitizer();
    }

    /**
     * @param list<string> $cssAssetUris Public `/assets/tiers/{tier}/templates/{slug}/...` CSS URLs
     * @param list<string> $jsAssetUris  Deprecated/ignored: untrusted JS never receives CSP nonces
     * @return array{twig: string, uses_fontawesome: bool}
     */
    public function transpileLayout(
        string $phpSource,
        string $slug,
        array $cssAssetUris = [],
        array $jsAssetUris = [],
        bool $manifestUsesFa = false,
    ): array {
        $this->securitySanitizer->assertSafeRawLayoutSource($phpSource);
        $cleanSlug = (string) preg_replace(self::NON_SLUG_CHARS_RX, '', $slug);
        $usesFa = $manifestUsesFa
            || $this->detectsFontAwesome($phpSource)
            || in_array('fontawesome', $jsAssetUris, true);
        $tokenPrefix = '__AMMONLY_TPL_' . bin2hex(random_bytes(12)) . '_';
        $tokens = [];
        $registerToken = static function (string $twigExpr) use ($tokenPrefix, &$tokens): string {
            $key = $tokenPrefix . count($tokens) . '__';
            $tokens[$key] = $twigExpr;

            return $key;
        };

        $source = $this->convertPhpControlBlocks($phpSource, $cleanSlug, $registerToken);
        $source = $this->convertPhpEchoExpressions($source, $registerToken);
        $source = $this->stripRemainingPhpTags($source);
        $source = $this->securitySanitizer->stripUntrustedInlineScriptsAndHandlers($source);
        $this->securitySanitizer->assertNoTwigDelimiters($source);
        $source = $this->balanceTwigIfBlocks(strtr($source, $tokens));
        $source = $this->convertSlotIncludes($source, $cleanSlug, $cssAssetUris, $usesFa);
        $source = $this->augmentHtmlRootAttributes($source);
        $source = $this->ensureCompanionCollectorAndHead($source, $cssAssetUris, $usesFa);

        return ['twig' => trim($source) . "\n", 'uses_fontawesome' => $usesFa];
    }

    /** Transpiles a package `layouts/chromes/<name>.php` file into a safe Twig chrome wrapper. */
    public function transpileChrome(string $phpSource, string $chromeName): string
    {
        $hasCard = str_contains($phpSource, 'card-body') || str_contains($chromeName, 'card');
        $cleanName = htmlspecialchars((string) preg_replace(self::NON_SLUG_CHARS_RX, '', $chromeName), ENT_QUOTES);

        if ($hasCard) {
            return <<<TWIG
<{{ module_tag|default('div') }} class="card mb-3 chrome-{$cleanName} {{ css_classes|default('')|e('html_attr') }}">
    {% if show_title|default(false) and title|default('') != '' %}
        <div class="card-header">
            <{{ heading_tag|default('h3') }} class="card-title mb-0 {{ header_class|default('')|e('html_attr') }}">
                {{ title|e('html') }}
            </{{ heading_tag|default('h3') }}>
        </div>
    {% endif %}
    <div class="card-body">{{ content }}</div>
</{{ module_tag|default('div') }}>
TWIG . "\n";
        }

        return <<<TWIG
<{{ module_tag|default('div') }} class="mod-chrome-{$cleanName} {{ css_classes|default('')|e('html_attr') }}">
    {% if show_title|default(false) and title|default('') != '' %}
        <{{ heading_tag|default('h3') }} class="{{ header_class|default('')|e('html_attr') }}">
            {{ title|e('html') }}
        </{{ heading_tag|default('h3') }}>
    {% endif %}
    {{ content }}
</{{ module_tag|default('div') }}>
TWIG . "\n";
    }

    private function detectsFontAwesome(string $phpSource): bool
    {
        $rx = '/fontawesome|\bfa[srbl]?\s+fa-[\w-]+|\bfa-(?:solid|regular|brands)\b|\bicon-(?:search|menu|arrow)/i';
        return preg_match($rx, $phpSource) === 1;
    }

    /** @param callable(string): string $registerToken */
    private function convertPhpControlBlocks(string $source, string $slug, callable $registerToken): string
    {
        $countArgRx = '/<\?php\s+if\s*\(\s*\$this->countModules\(\s*([\'"])([^\'"]+)\1'
            . '(?:\s*,\s*(?:true|false))?\s*\)\s*\)\s*:\s*\?>/i';
        $out = (string) preg_replace_callback($countArgRx, fn(array $m): string => $registerToken(
            '{% if ' . $this->buildCountPositionExpr(trim($m[2]), $slug) . ' > 0 %}'
        ), $source);
        $elseIfRx = '/<\?php\s+elseif\s*\(\s*\$this->countModules\(\s*([\'"])([^\'"]+)\1'
            . '(?:\s*,\s*(?:true|false))?\s*\)\s*\)\s*:\s*\?>/i';
        $out = (string) preg_replace_callback($elseIfRx, fn(array $m): string => $registerToken(
            '{% elseif ' . $this->buildCountPositionExpr(trim($m[2]), $slug) . ' > 0 %}'
        ), $out);
        $paramIfRx = '/<\?php\s+if\s*\(\s*\$this->params->get\('
            . '\s*([\'"])([\w]+)\1(?:\s*,\s*([^)]+))?\)\s*\)\s*:\s*\?>/i';
        $out = (string) preg_replace_callback(
            $paramIfRx,
            static fn(array $m): string => $registerToken('{% if style_config.' . $m[2] . '|default(false) %}'),
            $out
        );
        $out = (string) preg_replace_callback(
            '/<\?php\s+else\s*:\s*\?>/i', static fn(): string => $registerToken('{% else %}'), $out
        );

        return (string) preg_replace_callback(
            '/<\?php\s+endif\s*;?\s*\?>/i', static fn(): string => $registerToken('{% endif %}'), $out
        );
    }

    private function buildCountPositionExpr(string $expr, string $slug): string
    {
        if (preg_match(self::SAFE_COUNT_EXPR_RX, $expr) !== 1) {
            throw new TemplatePackageImportException('Invalid countModules() expression in template layout.');
        }
        $safeExpr = str_replace(['\\', "'"], ['\\\\', "\\'"], $expr);
        if (!PositionFallbackResolver::expressionHasCanonicalFallbacks($expr)) {
            return "count_position('{$safeExpr}')";
        }
        $safeSlug = (string) preg_replace(self::NON_SLUG_CHARS_RX, '', $slug);

        return "count_position('{$safeExpr}', '{$safeSlug}', {'slot_fallback': true})";
    }

    private function balanceTwigIfBlocks(string $source): string
    {
        $pattern = '/\{%-?\s*(if\b[^%]*|elseif\b[^%]*|else\b|endif\b)\s*-?%\}/i';
        $depth = 0;
        $result = (string) preg_replace_callback($pattern, static function (array $m) use (&$depth): string {
            return self::rewriteTwigBranchToken($m[0], $m[1], $depth);
        }, $source);

        return $depth > 0 ? $result . str_repeat('{% endif %}', $depth) : $result;
    }

    private static function rewriteTwigBranchToken(string $fullTag, string $directive, int &$depth): string
    {
        $kw = strtolower(strtok(trim($directive), " \t\r\n") ?: '');
        if ($kw === 'if') {
            ++$depth;
            return $fullTag;
        }
        if ($depth === 0 && ($kw === 'endif' || $kw === 'elseif' || $kw === 'else')) {
            return '';
        }
        if ($kw === 'endif') {
            --$depth;
        }

        return $fullTag;
    }

    /** @param callable(string): string $registerToken */
    private function convertPhpEchoExpressions(string $source, callable $registerToken): string
    {
        $out = (string) preg_replace_callback(
            '/<\?(?:php\s+echo|=)\s*\$this->language\s*;?\s*\?>/i',
            static fn(): string => $registerToken("{{ current_locale|default('pl')|e('html_attr') }}"),
            $source
        );
        $out = (string) preg_replace('/<\?(?:php\s+echo|=)\s*\$this->direction\s*;?\s*\?>/i', 'ltr', $out);
        $echoParamRx = '/<\?(?:php\s+echo|=)\s*\$this->params->get\('
            . '\s*([\'"])([a-zA-Z0-9_]+)\1(?:\s*,\s*([\'"])([^\'"]*)\3)?\s*\)\s*;?\s*\?>/i';

        return (string) preg_replace_callback(
            $echoParamRx,
            static function (array $m) use ($registerToken): string {
                $escaped = isset($m[4]) ? str_replace(['\\', "'"], ['\\\\', "\\'"], $m[4]) : '';
                $def = "'" . $escaped . "'";
                return $registerToken("{{ style_config.{$m[2]}|default({$def})|e('html') }}");
            },
            $out
        );
    }

    private function stripRemainingPhpTags(string $source): string
    {
        $clean = $source;
        for ($i = 0; $i < 4; $i++) {
            $next = (string) preg_replace('/<\?(?:php|=)?[\s\S]*?\?>/i', '', $clean);
            $next = str_ireplace(['<?php', '<?=', '<?', '?>'], '', $next);
            if ($next === $clean) {
                break;
            }
            $clean = $next;
        }

        return $clean;
    }

    /** @param list<string> $cssAssetUris */
    private function convertSlotIncludes(string $source, string $slug, array $cssAssetUris, bool $usesFa): string
    {
        $headBlock = $this->buildHeadSnippet($cssAssetUris, $usesFa);
        $scriptsBlock = $this->buildScriptsSnippet();
        $headInjected = false;
        $scriptsInjected = false;

        return (string) preg_replace_callback(
            '#<(?:tpl|ammonly):include\b([^>]*)/?>#i',
            function (array $m) use ($slug, $headBlock, $scriptsBlock, &$headInjected, &$scriptsInjected): string {
                return $this->mapSlotDirective(
                    $this->parseAttributes($m[1]), $slug, $headBlock, $scriptsBlock, $headInjected, $scriptsInjected
                );
            },
            $source
        );
    }

    /** @param array<string, string> $attrs */
    private function mapSlotDirective(
        array $attrs, string $slug, string $headBlock, string $scriptsBlock, bool &$headInjected, bool &$scriptsInjected
    ): string {
        $type = strtolower($attrs['type'] ?? '');
        if (in_array($type, ['head', 'metas', 'styles'], true)) {
            $out = $headInjected ? '' : $headBlock;
            $headInjected = true;
            return $out;
        }
        if ($type === 'scripts') {
            $out = $scriptsInjected ? '' : $scriptsBlock;
            $scriptsInjected = true;
            return $out;
        }

        return match ($type) {
            'modules', 'position', 'slot' => $this->renderModulesDirective($attrs, $slug),
            'component', 'content'        => '{% block content %}{% endblock %}',
            'message', 'messages'         => "{% include 'layouts/partials/_system_messages.twig' ignore missing %}",
            default                       => '',
        };
    }

    /** @param array<string, string> $attrs */
    private function renderModulesDirective(array $attrs, string $slug): string
    {
        $pos = (string) preg_replace(self::NON_SLUG_CHARS_RX, '', $attrs['name'] ?? '');
        if ($pos === '') {
            return '';
        }
        $rawStyle = (string) preg_replace(self::NON_SLUG_CHARS_RX, '', $attrs['style'] ?? 'none');
        $style = str_contains($rawStyle, '-') ? substr($rawStyle, strrpos($rawStyle, '-') + 1) : $rawStyle;
        $chrome = $style !== '' ? $style : 'none';
        $optSuffix = PositionFallbackResolver::resolveCanonicalFallbacks($pos) !== []
            ? ", 'slot_fallback': true"
            : '';

        return sprintf("{{ render_position('%s', '%s', {'chrome': '%s'%s}) }}", $pos, $slug, $chrome, $optSuffix);
    }

    private function augmentHtmlRootAttributes(string $source): string
    {
        $attrs = " data-tier=\"{{ active_tier|default('panel')|e('html_attr') }}\""
            . " data-theme=\"{{ active_theme|default('tabler')|e('html_attr') }}\""
            . " data-bs-theme=\"{{ active_theme_mode|default('light')|e('html_attr') }}\""
            . " data-shell-template-id=\"{{ active_shell_template.template_id|default(0)|e('html_attr') }}\"";

        return (string) preg_replace_callback(
            '/<html\b([^>]*)>/i',
            static fn(array $m): string => str_contains($m[1], 'data-shell-template-id')
                ? $m[0]
                : '<html' . $m[1] . $attrs . '>',
            $source,
            1
        );
    }

    /**
     * @param list<string> $cssAssetUris
     */
    private function ensureCompanionCollectorAndHead(
        string $source,
        array $cssAssetUris,
        bool $usesFa,
    ): string {
        if (!str_contains($source, 'csrf_meta()')) {
            $head = $this->buildHeadSnippet($cssAssetUris, $usesFa);
            $source = str_contains($source, '</head>')
                ? (string) preg_replace('#</head>#i', $head . "\n</head>", $source, 1)
                : $head . "\n" . $source;
        }
        if (!str_contains($source, '{% block content %}')) {
            $source = $this->injectBeforeClosingBody($source, '{% block content %}{% endblock %}');
        }
        if (!str_contains($source, '{% block scripts %}')) {
            $source = $this->injectBeforeClosingBody($source, $this->buildScriptsSnippet());
        }
        if (!str_contains($source, 'render_position_companions()')) {
            $source = $this->injectBeforeClosingBody($source, '{{ render_position_companions() }}');
        }

        return $source;
    }

    private function injectBeforeClosingBody(string $source, string $snippet): string
    {
        return str_contains($source, '</body>')
            ? (string) preg_replace('#</body>#i', $snippet . "\n</body>", $source, 1)
            : $source . "\n" . $snippet;
    }

    /** @param list<string> $cssAssetUris */
    private function buildHeadSnippet(array $cssAssetUris, bool $usesFa): string
    {
        $lines = [
            '<meta charset="utf-8">',
            '<meta name="viewport" content="width=device-width, initial-scale=1">',
            '{{ csrf_meta() }}',
            '<title>{% block title %}{{ pageTitle|default(app_name|default(\'Ammonly\'))'
                . '|e(\'html\') }}{% endblock %}</title>',
            '<link rel="stylesheet" href="/assets/vendor/tabler/tabler.min.css">',
            '<link rel="stylesheet" href="/assets/vendor/bootstrap-icons/bootstrap-icons.min.css">',
        ];
        if ($usesFa) {
            $lines[] = '<link rel="stylesheet" href="/assets/vendor/fontawesome/css/all.min.css">';
        }
        $lines[] = '<link rel="stylesheet" href="{{ asset(\'/assets/vendor/ammonly/ammonly.min.css\') }}">';
        foreach ($cssAssetUris as $cssUri) {
            $safe = htmlspecialchars($cssUri, ENT_QUOTES, 'UTF-8');
            $lines[] = '<link rel="stylesheet" href="' . $safe . '">';
        }
        $lines[] = '{% if active_shell_template.template_id|default(0) > 0 %}'
            . '{% set tpl_token_url = (base_path|default(\'\')) ~ \'/assets/theme-tokens/\' '
            . '~ active_shell_template.template_id ~ \'.css?v=\' '
            . '~ (active_shell_template.version_hash|default(\'1\')) %}'
            . '<link rel="stylesheet" href="{{ tpl_token_url|e(\'html_attr\') }}">{% endif %}';
        $lines[] = '{% block styles %}{% endblock %}';

        return implode("\n", $lines);
    }

    private function buildScriptsSnippet(): string
    {
        $lines = [
            '<script {{ csp_script_attr() }} src="/assets/vendor/tabler/tabler.min.js" defer></script>',
            '<script {{ csp_script_attr() }} src="/assets/vendor/htmx/htmx.min.js" defer></script>',
            '<script {{ csp_script_attr() }} '
                . 'src="{{ asset(\'/assets/vendor/ammonly/ammonly-core.min.js\') }}" defer></script>',
            '{% block scripts %}{% endblock %}',
        ];

        return implode("\n", $lines);
    }

    /** @return array<string, string> */
    private function parseAttributes(string $attrString): array
    {
        $attrs = [];
        $attrRx = '/([a-zA-Z0-9_:-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/';
        if (preg_match_all($attrRx, $attrString, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $attrs[strtolower($match[1])] = $match[2] !== '' ? $match[2] : ($match[3] ?? '');
            }
        }
        return $attrs;
    }
}
