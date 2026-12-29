<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Immutable Value Object representing a declarative cross-tier field mapping rule
 * in the human-readable format:
 *   `sourceTier.sourceModule.sourceField > targetTier.targetModule.targetField`
 *   `sourceTier.sourceModule.sourceField <-> targetTier.targetModule.targetField | @transform`
 *
 * @package App\Core\Sync\Domain\Model
 */
final readonly class DeclarativeTierMappingRule
{
    /**
     * @param array<string, string> $valueMap Optional static value translation map.
     */
    public function __construct(
        public string $sourceTier,
        public string $sourceModule,
        public string $sourceField,
        public string $operator,
        public string $targetTier,
        public string $targetModule,
        public string $targetField,
        public string $transform = 'direct',
        public string $description = '',
        public array $valueMap = []
    ) {
        if ($this->sourceTier === '' || $this->sourceModule === '' || $this->sourceField === '') {
            throw new InvalidArgumentException('Declarative mapping rule source path must not be empty.');
        }
        if ($this->targetTier === '' || $this->targetModule === '' || $this->targetField === '') {
            throw new InvalidArgumentException('Declarative mapping rule target path must not be empty.');
        }
        if (!in_array($this->operator, ['>', '<->', '<'], true)) {
            throw new InvalidArgumentException("Unsupported declarative mapping operator: {$this->operator}");
        }
    }

    /**
     * Parses a declarative expression such as:
     * `workspace.tickets.subject <-> cms.tickets.subject | @direct`
     * or `workspace.companies > cms.companies : tax_identifier > tax_identifier`.
     *
     * @param array<string, string> $valueMap
     */
    public static function fromExpression(
        string $expression,
        string $description = '',
        array $valueMap = [],
        string $defaultSourceTier = 'workspace',
        string $defaultTargetTier = 'cms',
        string $defaultModule = 'records'
    ): self {
        $trimmed = trim($expression);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Declarative mapping expression cannot be empty.');
        }

        $transform = 'direct';
        if (str_contains($trimmed, '|')) {
            [$trimmed, $rawTransform] = explode('|', $trimmed, 2);
            $trimmed = trim($trimmed);
            $cleanTransform = ltrim(trim($rawTransform), '@');
            if ($cleanTransform !== '') {
                $transform = $cleanTransform;
            }
        }

        if (str_contains($trimmed, '<->')) {
            $operator = '<->';
            [$leftRaw, $rightRaw] = explode('<->', $trimmed, 2);
        } elseif (str_contains($trimmed, '->')) {
            $operator = '>';
            [$leftRaw, $rightRaw] = explode('->', $trimmed, 2);
        } elseif (str_contains($trimmed, '>')) {
            $operator = '>';
            [$leftRaw, $rightRaw] = explode('>', $trimmed, 2);
        } elseif (str_contains($trimmed, '<')) {
            $operator = '<';
            [$leftRaw, $rightRaw] = explode('<', $trimmed, 2);
        } else {
            throw new InvalidArgumentException("Invalid declarative mapping expression: {$expression}");
        }

        [$sTier, $sModule, $sField] = self::parseEndpoint(
            trim($leftRaw),
            $defaultSourceTier,
            $defaultModule
        );
        [$tTier, $tModule, $tField] = self::parseEndpoint(
            trim($rightRaw),
            $defaultTargetTier,
            $sModule !== '' ? $sModule : $defaultModule
        );

        return new self(
            sourceTier: $sTier,
            sourceModule: $sModule,
            sourceField: $sField,
            operator: $operator,
            targetTier: $tTier,
            targetModule: $tModule,
            targetField: $tField,
            transform: $transform,
            description: $description,
            valueMap: $valueMap
        );
    }

    public function isBidirectional(): bool
    {
        return $this->operator === '<->';
    }

    /**
     * Formats the rule into the canonical `tier.module.field > tier.module.field` string.
     */
    public function toExpression(bool $includeTransform = true): string
    {
        $base = sprintf(
            '%s.%s.%s %s %s.%s.%s',
            $this->sourceTier,
            $this->sourceModule,
            $this->sourceField,
            $this->operator,
            $this->targetTier,
            $this->targetModule,
            $this->targetField
        );

        if ($includeTransform && $this->transform !== '' && $this->transform !== 'direct') {
            return $base . ' | @' . $this->transform;
        }

        return $base;
    }

    /**
     * Formats a concise `tier.field > tier.field` shorthand when module context is already known.
     */
    public function toShortExpression(): string
    {
        return sprintf(
            '%s.%s %s %s.%s',
            $this->sourceTier,
            $this->sourceField,
            $this->operator,
            $this->targetTier,
            $this->targetField
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'expression'       => $this->toExpression(),
            'short_expression' => $this->toShortExpression(),
            'source_tier'      => $this->sourceTier,
            'source_module'    => $this->sourceModule,
            'source_field'     => $this->sourceField,
            'operator'         => $this->operator,
            'direction'        => $this->isBidirectional() ? 'bidirectional' : 'one_way',
            'target_tier'      => $this->targetTier,
            'target_module'    => $this->targetModule,
            'target_field'     => $this->targetField,
            'transform'        => $this->transform,
            'description'      => $this->description,
            'value_map'        => $this->valueMap,
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private static function parseEndpoint(
        string $endpoint,
        string $defaultTier,
        string $defaultModule
    ): array {
        $parts = array_values(array_filter(explode('.', trim($endpoint)), static fn(string $p): bool => $p !== ''));
        if (count($parts) >= 3) {
            return [strtolower($parts[0]), strtolower($parts[1]), $parts[2]];
        }
        if (count($parts) === 2) {
            return [strtolower($parts[0]), strtolower($defaultModule), $parts[1]];
        }
        if (count($parts) === 1) {
            return [strtolower($defaultTier), strtolower($defaultModule), $parts[0]];
        }

        throw new InvalidArgumentException("Invalid mapping endpoint: {$endpoint}");
    }
}
