<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\FieldMechanism;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Exception\UnexpectedRuleException;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\RuleHandlerInterface;
use Yiisoft\Validator\RuleInterface;
use Yiisoft\Validator\ValidationContext;

/**
 * Yii3 `RuleHandlerInterface` executing `SmartPatternRule` against scalar values and DTO/array datasets.
 *
 * @package App\Core\Engine\Application\FieldMechanism
 */
final readonly class SmartPatternRuleHandler implements RuleHandlerInterface
{
    public function validate(mixed $value, RuleInterface $rule, ValidationContext $context): Result
    {
        if (!$rule instanceof SmartPatternRule) {
            throw new UnexpectedRuleException(SmartPatternRule::class, $rule);
        }

        $result = new Result();
        if (!is_scalar($value)) {
            $result->addError(sprintf('Field "%s" must be a scalar text value.', $rule->getFieldLabel()));
            return $result;
        }

        $dataSet = $context->getGlobalDataSet();
        $rowContext = $dataSet->getData() ?? [];
        $eval = $rule->getEngine()->evaluate(
            $rule->getPattern(),
            (string) $value,
            $rowContext,
            $rule->getFieldLabel()
        );

        if (!$eval->isValid) {
            $result->addError(
                $eval->errorMessage ?? sprintf('Field "%s" does not match the required format.', $rule->getFieldLabel())
            );
        }

        return $result;
    }
}
