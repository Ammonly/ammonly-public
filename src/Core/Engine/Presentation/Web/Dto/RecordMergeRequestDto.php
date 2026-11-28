<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /htmx/engine/{module}/merge`.
 *
 * @package App\Core\Engine\Presentation\Web\Dto
 */
final readonly class RecordMergeRequestDto
{
    private const int MAX_MERGED_IDS = 100;
    private const string ERR_MASTER_ID = 'master_id must be a positive integer.';
    private const string ERR_MERGED_IDS = 'merged_ids must contain between 1 and 100 positive integer record IDs.';
    private const string ERR_FIELD_OVERRIDES = 'field_overrides must map valid field names to scalar values.';

    /**
     * @param array<int|string, mixed>|string $mergedIds
     * @param array<int|string, mixed>        $fieldOverrides
     */
    public function __construct(
        #[Data('master_id')]
        #[Required(message: 'master_id is required.')]
        #[Integer(
            min: 1,
            incorrectInputMessage: self::ERR_MASTER_ID,
            notNumberMessage: self::ERR_MASTER_ID,
            lessThanMinMessage: self::ERR_MASTER_ID,
        )]
        public int|string|null $masterId = null,
        #[Data('merged_ids')]
        #[Callback(method: 'validateMergedIds')]
        public array|string $mergedIds = [],
        #[Data('field_overrides')]
        #[Callback(method: 'validateFieldOverrides')]
        public array $fieldOverrides = [],
    ) {
    }

    /** Validates `merged_ids` accepts positive integer list or comma-separated positive integers. */
    public function validateMergedIds(mixed $value): Result
    {
        $result = new Result();
        $items = $this->splitRawMergedIds($value);
        if ($items === [] || count($items) > self::MAX_MERGED_IDS) {
            return $result->addError(self::ERR_MERGED_IDS);
        }

        foreach ($items as $item) {
            if (!$this->isPositiveIntegerToken($item)) {
                return $result->addError(self::ERR_MERGED_IDS);
            }
        }

        return $result;
    }

    /** Validates `field_overrides` contains only identifier keys and scalar/null values. */
    public function validateFieldOverrides(mixed $value): Result
    {
        $result = new Result();
        if (!is_array($value)) {
            return $result->addError(self::ERR_FIELD_OVERRIDES);
        }
        foreach ($value as $key => $val) {
            $validKey = is_string($key) && preg_match('/^[a-zA-Z_]\w{0,63}$/', $key) === 1;
            if (!$validKey || ($val !== null && !is_scalar($val))) {
                return $result->addError(self::ERR_FIELD_OVERRIDES);
            }
        }

        return $result;
    }

    /** Returns validated positive integer master record ID. */
    public function resolvedMasterId(): int
    {
        return (int) ($this->masterId ?? 0);
    }

    /**
     * Returns validated positive integer list of merged record IDs.
     *
     * @return list<int>
     */
    public function resolvedMergedIds(): array
    {
        $items = $this->splitRawMergedIds($this->mergedIds);

        return array_values(array_map(static fn(mixed $v): int => (int) $v, $items));
    }

    /**
     * Returns validated field override map.
     *
     * @return array<string, mixed>
     */
    public function resolvedFieldOverrides(): array
    {
        $overrides = [];
        foreach ($this->fieldOverrides as $key => $val) {
            if (is_string($key)) {
                $overrides[$key] = $val;
            }
        }

        return $overrides;
    }

    /** @return list<mixed> */
    private function splitRawMergedIds(mixed $value): array
    {
        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? [] : array_map('trim', explode(',', $trimmed));
        }

        return is_array($value) ? array_values($value) : [];
    }

    private function isPositiveIntegerToken(mixed $token): bool
    {
        if (is_int($token)) {
            return $token > 0;
        }

        return is_string($token) && preg_match('/^[1-9]\d*$/', trim($token)) === 1;
    }
}
