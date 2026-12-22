<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\FieldMechanism;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Registry\FieldMechanismRegistry;
use App\Core\Engine\Application\Registry\FieldMechanismRegistryFactory;
use App\Core\Engine\Domain\Contract\FieldPatternEvaluatorInterface;
use App\Core\Engine\Domain\Contract\PatternFunctionInterface;
use App\Core\Engine\Domain\Model\FieldMetadata;
use Yiisoft\Validator\Helper\RulesDumper;

/**
 * Compiles, validates (with static ReDoS protection), normalizes, and dumps Axis-1 extended
 * regex patterns embedding `<:fn:>` and `<:fn(field_key):>` function tokens.
 *
 * @package App\Core\Engine\Application\FieldMechanism
 */
final readonly class SmartPatternEngine implements FieldPatternEvaluatorInterface
{
    private const int MAX_PATTERN_LENGTH = 512;
    private const string TOKEN_REGEX = '/<:([a-z][a-z0-9_]{1,63})(?:\(\s*(\w{1,64})\s*\))?:>/';
    private const string REDOS_QUANTIFIER_REGEX =
        '/(?:\([^()]*[+*][^()]*\)\s*(?:[+*]|\{\d)|(\+|\*|\{[^}]*\})\s*(?:[+*]|\{\d))/';

    private FieldMechanismRegistry $registry;

    public function __construct(?FieldMechanismRegistry $registry = null)
    {
        $this->registry = $registry ?? FieldMechanismRegistryFactory::createDefault();
    }

    public function getRegistry(): FieldMechanismRegistry
    {
        return $this->registry;
    }

    /**
     * Validates pattern syntax, ReDoS safety, registered `<:fn:>` tokens, and `UIType` compatibility.
     *
     * @return string|null Error message when invalid, or `null` when valid.
     */
    public function validateDefinition(string $rawPattern, ?string $uitypeName = null): ?string
    {
        $trimmed = trim($rawPattern);
        if ($trimmed === '') {
            return null;
        }
        if (strlen($trimmed) > self::MAX_PATTERN_LENGTH) {
            return sprintf('Input pattern cannot exceed %d characters.', self::MAX_PATTERN_LENGTH);
        }

        [$innerRegex, $flags, $delimError] = self::extractInnerPatternAndFlags($trimmed);
        $redosErr = preg_match(self::REDOS_QUANTIFIER_REGEX, $innerRegex) === 1
            ? 'Input pattern contains unsafe nested quantifiers (potential ReDoS).'
            : null;
        [$compiledPcre, $tokenError] = ($delimError === null && $redosErr === null)
            ? $this->compileTokens($innerRegex, $flags, $uitypeName)
            : ['', null];

        return $delimError
            ?? $redosErr
            ?? $tokenError
            ?? (self::isValidPcre($compiledPcre) ? null : 'Input pattern is not a valid PCRE regular expression.');
    }

    /**
     * Evaluates user input against `rawPattern`, invoking `<:fn:>` checksum validators and storage normalizers.
     *
     * @param array<string, mixed> $context
     */
    public function evaluate(
        string $rawPattern,
        string $rawInput,
        array $context = [],
        string $fieldLabel = 'Value',
    ): SmartPatternEvaluationResult {
        $trimmedPattern = trim($rawPattern);
        $trimmedInput = trim($rawInput);
        if ($trimmedPattern === '' || $trimmedInput === '') {
            return new SmartPatternEvaluationResult(true, $trimmedInput);
        }

        [$innerRegex, $flags, $delimError] = self::extractInnerPatternAndFlags($trimmedPattern);
        $hasConfigErr = $delimError !== null || preg_match(self::REDOS_QUANTIFIER_REGEX, $innerRegex) === 1;
        [$compiledPcre, $tokenError, $bindings] = $hasConfigErr
            ? ['', 'invalid', []]
            : $this->compileTokens($innerRegex, $flags, null);
        if ($hasConfigErr || $tokenError !== null) {
            return new SmartPatternEvaluationResult(
                false,
                $trimmedInput,
                sprintf('Field "%s" has an invalid format configuration.', $fieldLabel)
            );
        }

        [$matched, $matches] = self::safePregMatchWithOffsets($compiledPcre, $trimmedInput);

        return $matched === 1
            ? $this->verifyAndNormalizeCaptures($trimmedInput, $matches, $bindings, $context, $fieldLabel)
            : new SmartPatternEvaluationResult(
                false,
                $trimmedInput,
                sprintf('Field "%s" does not match the required format.', $fieldLabel)
            );
    }

    /**
     * @param array<string, mixed> $context
     * @return array{valid: bool, value: string, error: ?string}
     */
    public function evaluateToTuple(
        string $rawPattern,
        string $rawInput,
        array $context = [],
        string $fieldLabel = 'Value',
    ): array {
        $res = $this->evaluate($rawPattern, $rawInput, $context, $fieldLabel);

        return ['valid' => $res->isValid, 'value' => $res->storageValue, 'error' => $res->errorMessage];
    }

    /**
     * Normalizes raw input for database write when valid; returns trimmed original string when invalid
     * so downstream validation reports a clean 422 error instead of silently coercing garbage.
     *
     * @param array<string, mixed> $context
     */
    public function normalizeForWrite(string $rawPattern, mixed $rawValue, array $context = []): mixed
    {
        if (!is_scalar($rawValue)) {
            return $rawValue;
        }
        $str = trim((string) $rawValue);
        if ($str === '' || trim($rawPattern) === '') {
            return $rawValue;
        }
        $res = $this->evaluate($rawPattern, $str, $context);

        return $res->isValid ? $res->storageValue : $rawValue;
    }

    /**
     * Builds the client-side 3-axis descriptor (including Yii3 `RulesDumper` output) for Twig `data-am-mechanism`.
     *
     * @return array<string, mixed>
     */
    public function buildClientDescriptor(FieldMetadata $field): array
    {
        $spec = [];
        $widget = trim((string) ($field->uiWidget ?? ''));
        if ($widget !== '' && $widget !== 'default') {
            $spec['widget'] = $widget;
        }
        if ($field->duplicateMode !== 'none') {
            $spec['dupMode'] = $field->duplicateMode;
            $spec['dupMatcher'] = $field->duplicateMatcher ?? 'exact_normalized';
        }
        $pattern = trim((string) ($field->inputPattern ?? ''));
        if ($pattern !== '') {
            $rule = new SmartPatternRule($pattern, $field->label, $this);
            $dumped = RulesDumper::asArray([$rule]);
            $spec['patternRule'] = $dumped[0] ?? [];
        }
        foreach (['min', 'max', 'allow_negative', 'block_past_dates', 'step'] as $rk) {
            if (array_key_exists($rk, $field->validationRules)) {
                $spec['bounds'][$rk] = $field->validationRules[$rk];
            }
        }

        return $spec;
    }

    /**
     * Compiles `<:fn:>` tokens into JS-compatible regex + token metadata for `SmartPatternRule::getOptions()`.
     *
     * @return array{jsRegex: string, flags: string, tokens: list<array<string, mixed>>, refFields: list<string>}
     */
    public function exportClientPatternMetadata(string $rawPattern): array
    {
        [$innerRegex, $flags] = self::extractInnerPatternAndFlags(trim($rawPattern));
        $tokens = [];
        $refFields = [];
        $idx = 0;
        $jsRegex = (string) preg_replace_callback(
            self::TOKEN_REGEX,
            function (array $m) use (&$tokens, &$refFields, &$idx): string {
                $fnName = $m[1];
                $argField = $m[2] ?? null;
                if ($argField !== null && !in_array($argField, $refFields, true)) {
                    $refFields[] = $argField;
                }
                $fn = $this->registry->getPatternFunction($fnName);
                $sub = $fn !== null ? $fn->subPattern() : '.+';
                $groupId = '__amf' . ($idx++);
                $tokens[] = [
                    'group'    => $groupId,
                    'fn'       => $fnName,
                    'argField' => $argField,
                    'mask'     => $fn !== null ? $fn->inputMaskSpec() : [],
                ];

                return '(?<' . $groupId . '>' . $sub . ')';
            },
            $innerRegex
        );

        return [
            'jsRegex'   => $jsRegex,
            'flags'     => str_contains($flags, 'i') ? 'iu' : 'u',
            'tokens'    => $tokens,
            'refFields' => $refFields,
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: ?string}
     */
    private static function extractInnerPatternAndFlags(string $trimmed): array
    {
        if (!str_starts_with($trimmed, '/') || strlen($trimmed) < 3) {
            return [$trimmed, 'u', null];
        }
        $lastSlash = strrpos($trimmed, '/');
        if ($lastSlash === false || $lastSlash === 0) {
            return ['', '', 'Unterminated regex delimiter "/".'];
        }
        $flags = substr($trimmed, $lastSlash + 1);
        $flagErr = ($flags !== '' && preg_match('/^[imsxuADU]+$/', $flags) !== 1)
            ? sprintf('Unsupported regex modifier flags "%s".', $flags)
            : null;
        $cleanFlags = str_contains($flags, 'u') ? $flags : ($flags . 'u');

        return $flagErr !== null
            ? ['', '', $flagErr]
            : [substr($trimmed, 1, $lastSlash - 1), $cleanFlags, null];
    }

    /**
     * @return array{
     *     0: string,
     *     1: ?string,
     *     2: array<string, array{fn: PatternFunctionInterface, arg: ?string}>
     * }
     */
    private function compileTokens(string $innerRegex, string $flags, ?string $uitypeName): array
    {
        $bindings = [];
        $error = null;
        $idx = 0;

        $expanded = (string) preg_replace_callback(
            self::TOKEN_REGEX,
            function (array $m) use (&$bindings, &$error, &$idx, $uitypeName): string {
                $fnName = $m[1];
                $argField = $m[2] ?? null;
                $fn = $this->registry->getPatternFunction($fnName);
                if ($fn === null) {
                    $error ??= sprintf('Unknown pattern function "<:%s:>".', $fnName);
                    return '(?:.+)';
                }
                if ($uitypeName !== null && !$this->registry->isPatternFunctionCompatible($fnName, $uitypeName)) {
                    $error ??= sprintf(
                        'Pattern function "<:%s:>" is not compatible with UiType "%s".',
                        $fnName,
                        $uitypeName
                    );
                }
                $groupKey = '__amf' . ($idx++);
                $bindings[$groupKey] = ['fn' => $fn, 'arg' => $argField];

                return '(?P<' . $groupKey . '>' . $fn->subPattern() . ')';
            },
            $innerRegex
        );

        $escapedBody = str_replace('~', '\~', $expanded);

        return ['~' . $escapedBody . '~' . $flags, $error, $bindings];
    }

    /**
     * @param array<int|string, array{0: string, 1: int}>                      $matches
     * @param array<string, array{fn: PatternFunctionInterface, arg: ?string}> $bindings
     * @param array<string, mixed>                                             $context
     */
    private function verifyAndNormalizeCaptures(
        string $input,
        array $matches,
        array $bindings,
        array $context,
        string $fieldLabel,
    ): SmartPatternEvaluationResult {
        $replacements = [];
        $matchedFns = [];

        foreach ($bindings as $groupKey => $meta) {
            $cap = $matches[$groupKey] ?? null;
            if (!is_array($cap) || $cap[1] < 0 || $cap[0] === '') {
                continue;
            }
            $fragment = (string) $cap[0];
            $offset = (int) $cap[1];
            $fn = $meta['fn'];
            if (!$fn->validate($fragment, $context, $meta['arg'])) {
                return new SmartPatternEvaluationResult(
                    false,
                    $input,
                    sprintf('Field "%s" failed %s checksum or format verification.', $fieldLabel, $fn->label())
                );
            }
            $matchedFns[] = $fn->name();
            $replacements[] = [
                'offset' => $offset,
                'length' => strlen($fragment),
                'value'  => $fn->toStorage($fragment, $context, $meta['arg']),
            ];
        }

        usort($replacements, static fn(array $a, array $b): int => $b['offset'] <=> $a['offset']);
        $normalized = $input;
        foreach ($replacements as $rep) {
            $normalized = substr_replace($normalized, $rep['value'], $rep['offset'], $rep['length']);
        }

        return new SmartPatternEvaluationResult(true, $normalized, null, $matchedFns);
    }

    private static function isValidPcre(string $pcre): bool
    {
        set_error_handler(static fn(): bool => true);
        try {
            return preg_match($pcre, '') !== false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return array{0: int|false, 1: array<int|string, array{0: string, 1: int}>}
     */
    private static function safePregMatchWithOffsets(string $pcre, string $subject): array
    {
        set_error_handler(static fn(): bool => true);
        try {
            $captured = [];
            $res = preg_match($pcre, $subject, $captured, PREG_OFFSET_CAPTURE);
            /** @var array<int|string, array{0: string, 1: int}> $typed */
            $typed = $captured;

            return [$res, $typed];
        } finally {
            restore_error_handler();
        }
    }
}
