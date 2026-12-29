<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Format\Application\Service\UserNumberFormatService;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Settings\Application\Service\DefaultCurrencyResolver;
use App\Core\Template\Application\Service\Translation\TemplateLabelTranslator;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Closure;
use DateTimeImmutable;
use Exception;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;

/**
 * Custom Twig Functions and Filters for Email & PDF Templates with internal cost/margin CBAC.
 */
final class TemplateTwigExtension extends AbstractAttributeTwigExtension
{
    private const array SENSITIVE_COST_COLUMNS = [
        'purchase_cost', 'cost', 'purchase_price', 'margin_percent', 'margin', 'margin_amount',
    ];

    private TemplateVisualComponentRenderer $renderer;
    private readonly UserNumberFormatService $formatService;

    /**
     * @param (Closure(array<string, mixed>, array<string, mixed>): string)|null $ksefQrRenderer
     */
    public function __construct(
        ?TemplateVisualComponentRenderer $renderer = null,
        ?UserNumberFormatService $formatService = null,
        private readonly ?Closure $dnsResolver = null,
        private readonly bool $allowInternalTables = false,
        private readonly ?PermissionGuard $permissionGuard = null,
        private readonly ?PermissionContext $permissionContext = null,
        private readonly string $defaultModuleName = 'invoices',
        private readonly ?Closure $ksefQrRenderer = null,
    ) {
        $this->formatService = $formatService ?? new UserNumberFormatService();
        $this->renderer = $renderer ?? new TemplateVisualComponentRenderer([$this, 'formatCurrency']);
    }

    #[AsTwigFunction('company_logo', isSafe: ['html'])]
    public function companyLogo(int $maxWidth = 180, int $maxHeight = 60, string $alt = 'Company Logo'): string
    {
        return $this->renderer->companyLogo($maxWidth, $maxHeight, $alt);
    }

    /** @param array<int, string> $columns @param array<string, mixed> $options */
    public function relatedTable(string $relationName, array $columns = [], array $options = []): string
    {
        return $this->renderer->relatedTable($relationName, $columns, $options);
    }

    /** @param array<string, mixed> $context @param array<int, string> $columns @param array<string, mixed> $options */
    #[AsTwigFunction('related_table', needsContext: true, isSafe: ['html'])]
    public function relatedTableTwig(
        array $context, string $relationName, array $columns = [], array $options = []
    ): string {
        if (!isset($options['record']) && isset($context['record']) && is_array($context['record'])) {
            $options['record'] = $context['record'];
        }
        if (!$this->canExposeInternalCosts($context, $options)) {
            [$columns, $options] = $this->stripInternalCostData($columns, $options);
        }
        return $this->relatedTable($relationName, $columns, $options);
    }

    /** @param array<int, string> $columns @param array<string, mixed> $options */
    public function relatedTableInternal(string $relationName, array $columns = [], array $options = []): string
    {
        if (!$this->canExposeInternalCosts([], $options)) {
            [$columns, $options] = $this->stripInternalCostData($columns, $options);
            return $this->relatedTable($relationName, $columns, $options);
        }
        $options['is_internal'] = true;
        return $this->relatedTable($relationName, $columns, $options);
    }

    /** @param array<string, mixed> $context @param array<int, string> $columns @param array<string, mixed> $options */
    #[AsTwigFunction('related_table_internal', needsContext: true, isSafe: ['html'])]
    public function relatedTableInternalTwig(
        array $context, string $relationName, array $columns = [], array $options = []
    ): string {
        $options['is_internal'] = true;
        return $this->relatedTableTwig($context, $relationName, $columns, $options);
    }

    /** @param array<string, mixed> $context @param array<string, mixed> $options */
    #[AsTwigFunction('render_component', needsContext: true, isSafe: ['html'])]
    public function renderComponentTwig(array $context, string $name, array $options = []): string
    {
        if (!isset($options['record']) && isset($context['record']) && is_array($context['record'])) {
            $options['record'] = $context['record'];
        }
        if ($name === 'related_table' || $name === 'related_table_internal') {
            $relationName = (string)($options['relation'] ?? 'items');
            /** @var array<int, string> $columns */
            $columns = is_array($options['columns'] ?? null) ? $options['columns'] : [];
            return $name === 'related_table_internal'
                ? $this->relatedTableInternalTwig($context, $relationName, $columns, $options)
                : $this->relatedTableTwig($context, $relationName, $columns, $options);
        }
        return $this->renderComponent($name, $options);
    }

    /** @param array<string, mixed> $options */
    public function renderComponent(string $name, array $options = []): string
    {
        if ($name === 'related_table' || $name === 'related_table_internal') {
            $relationName = (string)($options['relation'] ?? 'items');
            /** @var array<int, string> $columns */
            $columns = is_array($options['columns'] ?? null) ? $options['columns'] : [];
            return $name === 'related_table_internal'
                ? $this->relatedTableInternal($relationName, $columns, $options)
                : $this->relatedTable($relationName, $columns, $options);
        }

        return match ($name) {
            'company_logo' => $this->companyLogo(
                (int)($options['max_width'] ?? 180),
                (int)($options['max_height'] ?? 60),
                (string)($options['alt'] ?? 'Company Logo')
            ),
            'qr_code' => $this->qrCode((string)($options['data'] ?? ''), (int)($options['size'] ?? 120)),
            'barcode' => $this->barcode((string)($options['data'] ?? ''), (string)($options['type'] ?? 'C128')),
            'bank_transfer_qr' => $this->bankTransferQr(
                (string)($options['account'] ?? ''), (string)($options['recipient'] ?? ''),
                $options['amount'] ?? 0, (string)($options['title'] ?? ''), (string)($options['currency'] ?? '')
            ),
            'verification_badge' => $this->verificationBadge(
                (string)($options['hash'] ?? ''),
                isset($options['base_url']) ? (string)$options['base_url'] : null
            ),
            'chart_sparkline' => $this->chartSparkline(
                (array)($options['values'] ?? []), (string)($options['type'] ?? 'bar'),
                (int)($options['width'] ?? 120), (int)($options['height'] ?? 32),
                (string)($options['color'] ?? '#2563eb')
            ),
            'page_break' => $this->pageBreak(),
            'status_badge' => $this->statusBadge((string)($options['status'] ?? ''), (string)($options['label'] ?? '')),
            default => '',
        };
    }

    #[AsTwigFunction('qr_code', isSafe: ['html'])]
    public function qrCode(string $data, int $size = 120): string
    {
        return $this->renderer->qrCode($data, $size);
    }

    /** @param array<string, mixed> $record @param array<string, mixed> $options */
    #[AsTwigFunction('ksef_qr_block', isSafe: ['html'])]
    public function ksefQrBlock(array $record, array $options = []): string
    {
        return $this->ksefQrRenderer !== null ? ($this->ksefQrRenderer)($record, $options) : '';
    }

    #[AsTwigFunction('barcode', isSafe: ['html'])]
    public function barcode(string $code, string $type = 'C128'): string
    {
        return $this->renderer->barcode($code, $type);
    }

    #[AsTwigFunction('bank_transfer_qr', isSafe: ['html'])]
    public function bankTransferQr(
        string $account, string $recipient, float|int|string $amount, string $title, string $currency = ''
    ): string {
        return $this->renderer->bankTransferQr($account, $recipient, $amount, $title, $currency);
    }

    #[AsTwigFunction('verification_badge', isSafe: ['html'])]
    public function verificationBadge(string $hash, ?string $baseUrl = null): string
    {
        return $this->renderer->verificationBadge($hash, $baseUrl);
    }

    /** @param array<int, float|int> $values */
    #[AsTwigFunction('chart_sparkline', isSafe: ['html'])]
    public function chartSparkline(
        array $values, string $type = 'bar', int $width = 120, int $height = 32, string $color = '#2563eb'
    ): string {
        return $this->renderer->chartSparkline($values, $type, $width, $height, $color);
    }

    /** @param string|array<string,mixed> $locale @param array<string, mixed> $replacements */
    #[AsTwigFunction('t', isSafe: ['html'])]
    #[AsTwigFilter('t', isSafe: ['html'])]
    public function translate(string $key, string|array $locale = 'en', array $replacements = []): string
    {
        if (is_array($locale)) {
            $replacements = $locale;
            $locale = 'en';
        }
        $text = TemplateLabelTranslator::translate($key, null, $locale);
        if ($replacements === []) {
            return $text;
        }

        $openBrace = chr(123);
        $closeBrace = chr(125);
        $escapedMap = [];
        foreach ($replacements as $param => $value) {
            $safeVal = htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $rawParam = (string) $param;
            $cleanParam = trim($rawParam, ':' . $openBrace . $closeBrace);
            if ($cleanParam !== '') {
                $escapedMap[':' . $cleanParam] = $safeVal;
                $escapedMap[$openBrace . $cleanParam . $closeBrace] = $safeVal;
            }
            if (str_starts_with($rawParam, ':') || str_starts_with($rawParam, $openBrace)) {
                $escapedMap[$rawParam] = $safeVal;
            }
        }

        return $escapedMap !== [] ? strtr($text, $escapedMap) : $text;
    }

    #[AsTwigFilter('sanitize_rich_text', isSafe: ['html'])]
    public function sanitizeRichText(?string $html): string
    {
        return HtmlSanitizerService::sanitizeRichText((string) $html);
    }

    #[AsTwigFilter('safe_media_url')]
    public function safeMediaUrl(?string $url): string
    {
        $trimmed = trim((string) $url);
        if ($trimmed === '' || preg_match('/[\x00\r\n]/', $trimmed) === 1) {
            return '';
        }
        if (
            str_starts_with($trimmed, '/')
            && !str_starts_with($trimmed, '//')
            && !str_contains($trimmed, '..')
            && !str_contains($trimmed, '\\')
        ) {
            return $trimmed;
        }

        return str_starts_with(strtolower($trimmed), 'https://')
            && SsrfGuard::isUrlSafe($trimmed, false, $this->dnsResolver)
                ? $trimmed
                : '';
    }

    #[AsTwigFunction('page_break', isSafe: ['html'])]
    public function pageBreak(): string
    {
        return $this->renderer->pageBreak();
    }

    #[AsTwigFunction('status_badge', isSafe: ['html'])]
    public function statusBadge(string|int|null $status, string $label = ''): string
    {
        return $this->renderer->statusBadge($status, $label);
    }

    #[AsTwigFilter('format_currency')]
    public function formatCurrency(float|int|string|null $amount, string $currency = ''): string
    {
        $val = is_numeric($amount) ? (float) $amount : 0.0;
        $resolvedCurrency = trim($currency) !== ''
            ? trim($currency)
            : DefaultCurrencyResolver::resolveBootstrapDefault('');
        $formatted = number_format($val, 2, ',', ' ');

        return $resolvedCurrency !== '' ? ($formatted . ' ' . $resolvedCurrency) : $formatted;
    }

    public function formatNumber(float|int|string|null $number, int $decimals = 2): string
    {
        $val = is_numeric($number) ? (float)$number : 0.0;
        return $this->formatService->formatNumber($val, $decimals);
    }

    #[AsTwigFilter('format_date')]
    public function formatDate(?string $date, string $format = 'Y-m-d'): string
    {
        if ($date === null || trim($date) === '') {
            return '';
        }
        try {
            return (new DateTimeImmutable($date))->format($format);
        } catch (Exception) {
            return $date;
        }
    }

    #[AsTwigFilter('format_datetime')]
    public function formatDateTime(?string $date, string $format = 'Y-m-d H:i'): string
    {
        return $this->formatDate($date, $format);
    }

    #[AsTwigFunction('field_label', isSafe: ['html'])]
    public function fieldLabel(string $fieldKey, ?string $fallback = null, string $lang = 'en'): string
    {
        return TemplateLabelTranslator::translate($fieldKey, $fallback, $lang);
    }

    /** @param array<string, mixed> $context @param array<string, mixed> $options */
    private function canExposeInternalCosts(array $context, array $options): bool
    {
        $internalFlag = ($context['_allow_internal_tables'] ?? null) === true || $this->allowInternalTables;
        $guard = ($context['_permission_guard'] ?? null) instanceof PermissionGuard
            ? $context['_permission_guard']
            : $this->permissionGuard;
        $permCtx = ($context['_permission_context'] ?? null) instanceof PermissionContext
            ? $context['_permission_context']
            : $this->permissionContext;

        if (!$internalFlag || $guard === null || $permCtx === null || !$permCtx->isAuthenticated()) {
            return false;
        }

        $module = $this->resolveModuleForInternalCheck($context, $options);

        return $guard->canField($permCtx, $module, 'purchase_cost', 'read');
    }

    /** @param array<string, mixed> $context @param array<string, mixed> $options */
    private function resolveModuleForInternalCheck(array $context, array $options): string
    {
        if (is_string($options['module'] ?? null) && $options['module'] !== '') {
            return $options['module'];
        }
        if (is_string($context['_module_name'] ?? null) && $context['_module_name'] !== '') {
            return $context['_module_name'];
        }

        return $this->defaultModuleName;
    }

    /**
     * @param array<int, string>   $columns
     * @param array<string, mixed> $options
     * @return array{0: array<int, string>, 1: array<string, mixed>}
     */
    private function stripInternalCostData(array $columns, array $options): array
    {
        $options['is_internal'] = false;
        $options['include_margin'] = false;
        $options['show_cost_and_margin'] = false;
        $filteredCols = array_values(array_filter(
            $columns,
            static fn(string $col): bool => !in_array($col, self::SENSITIVE_COST_COLUMNS, true)
        ));

        return [$filteredCols, $options];
    }
}
