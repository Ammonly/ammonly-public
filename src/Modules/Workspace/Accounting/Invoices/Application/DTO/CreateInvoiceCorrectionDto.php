<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for creating a correction invoice (KOR, KOR_ZAL, KOR_ROZ).
 */
final class CreateInvoiceCorrectionDto
{
    #[Data('correction_reason')]
    #[Required]
    #[Length(min: 3, max: 255)]
    public string $correctionReason = '';

    #[Data('correction_type')]
    #[In([1, 2, 3])]
    public int $correctionType = 2;

    /** @var list<array<string, mixed>> */
    #[Data('lines')]
    #[Count(min: 1, max: 500)]
    #[Callback(method: 'validateLinesStructure')]
    public array $lines = [];

    public static function validateLinesStructure(mixed $value): Result
    {
        $result = new Result();
        if (!is_array($value)) {
            return $result->addError('Correction lines must be an array.');
        }
        foreach ($value as $idx => $line) {
            if (!is_array($line)) {
                $result->addError('Each correction line must be an object.', valuePath: [(string) $idx]);
                break;
            }
        }

        return $result;
    }
}
