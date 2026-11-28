<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PrefixMetadata;
use App\Core\Engine\Domain\Repository\PrefixRepositoryInterface;
use App\Core\Engine\Domain\Repository\SeriesAwarePrefixRepositoryInterface;
use DateTimeImmutable;

/**
 * Coordinates generating unique, human-readable record prefix numbers upon record creation.
 */
final readonly class PrefixGeneratorService
{
    public function __construct(
        private PrefixRepositoryInterface $prefixRepo,
        private ?DistributedLockService $lockService = null,
    ) {
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $inputData
     * @return array<string, mixed>
     */
    public function generateForCreate(
        ModuleMetadata $module,
        array          $fields,
        array          $inputData,
        ?DateTimeImmutable $now = null,
    ): array {
        $prefixRules = $this->prefixRepo->findActiveByModule($module->id);
        if ($prefixRules === []) {
            return $inputData;
        }

        $fieldsById = [];
        foreach ($fields as $field) {
            $fieldsById[$field->id] = $field;
        }

        $effectiveNow = $now ?? new DateTimeImmutable();

        foreach ($prefixRules as $rule) {
            $targetField = $fieldsById[$rule->fieldId] ?? null;
            if (!$this->isEligiblePrefixTarget($targetField, $module->primaryKey)) {
                continue;
            }
            /** @var FieldMetadata $targetField */

            // If value is already set and non-empty (and not default/placeholder), keep it
            $currentVal = $inputData[$targetField->fieldKey] ?? null;
            if ($currentVal !== null && $currentVal !== '' && $currentVal !== '[auto]') {
                continue;
            }

            $seriesKey = $this->resolveDynamicSeriesKey($rule, $fields, $inputData, $effectiveNow);
            $allocatedNumber = $this->acquireSynchronizedNextNumber($rule->id, $effectiveNow, $seriesKey);
            $generatedCode = $this->buildPrefixString($rule, $allocatedNumber, $fields, $inputData, $effectiveNow);

            $inputData[$targetField->fieldKey] = $generatedCode;
        }

        return $inputData;
    }

    private function isEligiblePrefixTarget(?FieldMetadata $field, string $primaryKey): bool
    {
        return $field !== null
            && $field->fieldKey !== $primaryKey
            && !$field->isSystem
            && $field->uitypeName !== 'integer';
    }

    /**
     * Explicitly allocates a gapless series number for an existing record (e.g. upon invoice approval).
     *
     * @param int                       $moduleId Target module ID.
     * @param array<int, FieldMetadata> $fields   Module field definitions.
     * @param array<string, mixed>      $data     Record payload containing series discriminator values.
     */
    public function allocateSeriesNumber(
        int $moduleId,
        array $fields,
        array $data,
        ?DateTimeImmutable $now = null
    ): ?string {
        $prefixRules = $this->prefixRepo->findActiveByModule($moduleId);
        if ($prefixRules === []) {
            return null;
        }

        $effectiveNow = $now ?? new DateTimeImmutable();
        $rule = $prefixRules[0];
        $seriesKey = $this->resolveDynamicSeriesKey($rule, $fields, $data, $effectiveNow);
        $allocated = $this->acquireSynchronizedNextNumber($rule->id, $effectiveNow, $seriesKey);

        return $this->buildPrefixString($rule, $allocated, $fields, $data, $effectiveNow);
    }

    /**
     * Generates and increments the next formatted prefix string for a given module ID.
     *
     * @param int    $moduleId Module primary key ID.
     * @param string $fieldKey Optional field key hint.
     * @return string|null Generated prefix string or null when no active rule exists.
     */
    public function generateNextValue(int $moduleId, string $fieldKey = ''): ?string
    {
        $prefixRules = $this->prefixRepo->findActiveByModule($moduleId);
        if ($prefixRules === []) {
            return null;
        }

        $now = new DateTimeImmutable();
        $rule = $prefixRules[0];
        $allocatedNumber = $this->acquireSynchronizedNextNumber($rule->id, $now);

        return $this->buildPrefixString($rule, $allocatedNumber, [], $fieldKey !== '' ? [$fieldKey => ''] : [], $now);
    }

    /**
     * Acquires the next sequence number under a distributed mutex lock when configured.
     */
    private function acquireSynchronizedNextNumber(
        int $ruleId,
        DateTimeImmutable $now,
        string $seriesKey = ''
    ): int {
        $useSeries = $seriesKey !== '' && $this->prefixRepo instanceof SeriesAwarePrefixRepositoryInterface;
        $lockKey = $useSeries ? "prefix:rule:{$ruleId}:{$seriesKey}" : "prefix:rule:{$ruleId}";
        $acquirer = function () use ($useSeries, $ruleId, $seriesKey, $now): int {
            /** @var SeriesAwarePrefixRepositoryInterface $seriesRepo */
            $seriesRepo = $this->prefixRepo;
            return $useSeries
                ? $seriesRepo->acquireNextSeriesNumber($ruleId, $seriesKey, $now)
                : $this->prefixRepo->acquireNextNumber($ruleId, $now);
        };

        return $this->lockService !== null
            ? (int) $this->lockService->executeSynchronized($lockKey, $acquirer, 5)
            : $acquirer();
    }

    /**
     * Extracts a deterministic sub-series key when a pattern contains field or picklist discriminators.
     *
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $data
     */
    private function resolveDynamicSeriesKey(
        PrefixMetadata $rule,
        array $fields,
        array $data,
        DateTimeImmutable $now,
    ): string {
        $pattern = trim((string) ($rule->pattern ?? ''));
        if ($pattern === '') {
            return '';
        }

        $temporalOrSeq = [
            'YYYY', 'YEAR', 'YY', 'MM', 'MONTH', 'M', 'DD', 'DAY', 'D',
            'QUARTER', 'Q', 'WEEK', 'W', 'NUMBER', 'NR', 'NUM', 'PREFIX', 'SHORT_PREFIX', 'POSTFIX',
        ];
        $hasDynamicTag = preg_match('/\{picklist:\w+\}/', $pattern) === 1;
        if (!$hasDynamicTag && preg_match_all('/\{([A-Za-z_]\w*)\}/', $pattern, $matches) > 0) {
            foreach ($matches[1] as $token) {
                if (!in_array(strtoupper($token), $temporalOrSeq, true)) {
                    $hasDynamicTag = true;
                    break;
                }
            }
        }
        if (!$hasDynamicTag) {
            return '';
        }

        $stripped = (string) preg_replace(
            '/\{(?:0+|NUMBER|NR|NUM|YYYY|YEAR|YY|MM|MONTH|M|DD|DAY|D|QUARTER|Q|WEEK|W)\}/i',
            '',
            $pattern
        );
        $resolved = $this->interpolatePattern($stripped, $rule, '', $fields, $data, $now);

        return substr(trim($resolved, '/-_ '), 0, 120);
    }

    /**
     * Generates a live WYSIWYG preview representation of a prefix rule for UI/Simulator.
     *
     * @param PrefixMetadata            $rule       Prefix configuration rule.
     * @param array<int, FieldMetadata> $fields     Available module fields.
     * @param array<string, mixed>      $sampleData Sample field values for template variable resolution.
     * @param DateTimeImmutable|null    $now        Optional fixed point in time.
     * @return string Formatted preview string (e.g. "#IT-2026-08-01000").
     */
    public function formatPreview(
        PrefixMetadata     $rule,
        array              $fields = [],
        array              $sampleData = [],
        ?DateTimeImmutable $now = null,
    ): string {
        $currentTime = $now ?? new DateTimeImmutable();
        $sampleNumber = $rule->currentNumber > 0 ? $rule->currentNumber : $rule->startNumber;

        return $this->buildPrefixString($rule, $sampleNumber, $fields, $sampleData, $currentTime);
    }

    /**
     * Builds the complete prefix string based on static prefix/postfix or dynamic pattern.
     *
     * @param PrefixMetadata            $rule       Prefix configuration rule.
     * @param int                       $number     Sequence number to format.
     * @param array<int, FieldMetadata> $fields     Available module fields.
     * @param array<string, mixed>      $data       Record data payload.
     * @param DateTimeImmutable         $now        Current date and time.
     * @return string Formatted prefix code.
     */
    private function buildPrefixString(
        PrefixMetadata     $rule,
        int                $number,
        array              $fields,
        array              $data,
        DateTimeImmutable  $now,
    ): string {
        $paddedNumber = $this->padNumber($number, $rule->leadingZeros);

        if ($rule->pattern !== null && trim($rule->pattern) !== '') {
            return $this->interpolatePattern($rule->pattern, $rule, $paddedNumber, $fields, $data, $now);
        }

        return $rule->prefix . $paddedNumber . $rule->postfix;
    }

    /**
     * Pads an integer sequence number with leading zeros according to configuration.
     *
     * @param int $number       Raw sequence integer.
     * @param int $leadingZeros Number of total digits (0 for no padding).
     * @return string Padded numeric string.
     */
    private function padNumber(int $number, int $leadingZeros): string
    {
        if ($leadingZeros <= 0) {
            return (string) $number;
        }

        return str_pad((string) $number, $leadingZeros, '0', STR_PAD_LEFT);
    }

    /**
     * Interpolates all placeholders in a pattern string.
     *
     * @param string                    $pattern      Pattern template.
     * @param PrefixMetadata            $rule         Prefix metadata rule.
     * @param string                    $paddedNumber Pre-padded sequence number string.
     * @param array<int, FieldMetadata> $fields       Module fields.
     * @param array<string, mixed>      $data         Input data for picklist / relational variables.
     * @param DateTimeImmutable         $now          Current timestamp.
     * @return string Fully interpolated string without whitespace.
     */
    private function interpolatePattern(
        string            $pattern,
        PrefixMetadata    $rule,
        string            $paddedNumber,
        array             $fields,
        array             $data,
        DateTimeImmutable $now,
    ): string {
        $quarter = 'Q' . (int) ceil(((int) $now->format('n')) / 3);

        $replacements = [
            '{YYYY}'    => $now->format('Y'),
            '{YEAR}'    => $now->format('Y'),
            '{YY}'      => $now->format('y'),
            '{MM}'      => $now->format('m'),
            '{MONTH}'   => $now->format('m'),
            '{M}'       => $now->format('n'),
            '{DD}'      => $now->format('d'),
            '{DAY}'     => $now->format('d'),
            '{D}'       => $now->format('j'),
            '{QUARTER}' => $quarter,
            '{Q}'       => $quarter,
            '{WEEK}'    => $now->format('W'),
            '{W}'       => $now->format('W'),
            '{NUMBER}'       => $paddedNumber,
            '{NR}'           => $paddedNumber,
            '{NUM}'          => $paddedNumber,
            '{PREFIX}'       => $rule->prefix,
            '{SHORT_PREFIX}' => $rule->prefix,
            '{POSTFIX}'      => $rule->postfix,
        ];

        // Replace picklist tags: {picklist:field_key} or {picklist_key}
        $fieldsByKey = [];
        foreach ($fields as $f) {
            $fieldsByKey[$f->fieldKey] = $f;
        }

        $result = strtr($pattern, $replacements);
        $result = (string) preg_replace_callback(
            '/\{0+\}/',
            static fn(array $m): string => str_pad($paddedNumber, strlen($m[0]) - 2, '0', STR_PAD_LEFT),
            $result
        );

        // Regex replace {picklist:(\w+)}
        $result = (string) preg_replace_callback(
            '/\{picklist:(\w+)\}/',
            function (array $matches) use ($fieldsByKey, $data): string {
                return $this->resolveFieldTagValue($matches[1], $fieldsByKey, $data, false);
            },
            $result
        );

        // Regex replace {field_key} for remaining direct module fields
        $result = (string) preg_replace_callback(
            '/\{(\w+)\}/',
            function (array $matches) use ($fieldsByKey, $data): string {
                $fieldKey = $matches[1];
                if (!array_key_exists($fieldKey, $data)) {
                    return $matches[0];
                }
                return $this->resolveFieldTagValue($fieldKey, $fieldsByKey, $data, true);
            },
            $result
        );

        return trim($result);
    }

    /**
     * Resolves picklist short code or string value for a pattern field tag.
     *
     * @param string                     $fieldKey    Field machine name.
     * @param array<string, FieldMetadata> $fieldsByKey Indexed field metadata.
     * @param array<string, mixed>       $data        Record input payload.
     * @param bool                       $fallbackRaw Whether to fall back to raw string.
     * @return string Sanitized tag value.
     */
    private function resolveFieldTagValue(
        string $fieldKey,
        array  $fieldsByKey,
        array  $data,
        bool   $fallbackRaw
    ): string {
        $val = $data[$fieldKey] ?? null;
        $field = $fieldsByKey[$fieldKey] ?? null;

        if ($field !== null && $field->picklistId !== null && $val !== null && $val !== '') {
            $short = $this->prefixRepo->findPicklistShortCode($val, $field->picklistId);
            if ($short !== null && $short !== '') {
                return $this->sanitizeTagValue($short);
            }
        }

        if ($val !== null && ($fallbackRaw || $val !== '')) {
            return $this->sanitizeTagValue((string) $val);
        }

        return '';
    }

    /**
     * Sanitizes a tag value to remove forbidden characters and whitespace.
     *
     * @param string $value Raw string value.
     * @return string Sanitized code-safe string.
     */
    private function sanitizeTagValue(string $value): string
    {
        // Replace spaces with hyphens and strip non-alphanumeric chars except - and _
        $sanitized = (string) preg_replace('/\s+/', '-', trim($value));
        return (string) preg_replace('/[^A-Za-z0-9_\-\/]/', '', $sanitized);
    }
}
