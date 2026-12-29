<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Attribute;
use Yiisoft\Hydrator\Attribute\Parameter\ParameterAttributeInterface;
use Yiisoft\Hydrator\Attribute\Parameter\ParameterAttributeResolverInterface;
use Yiisoft\Hydrator\AttributeHandling\Exception\UnexpectedAttributeException;
use Yiisoft\Hydrator\AttributeHandling\ParameterAttributeResolveContext;
use Yiisoft\Hydrator\Result;

/**
 * Native Yiisoft Hydrator parameter/property attribute resolving the first non-empty alias key.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class MapField implements ParameterAttributeInterface, ParameterAttributeResolverInterface
{
    /** @var list<string> */
    private array $aliases;

    public function __construct(string ...$aliases)
    {
        $this->aliases = array_values($aliases);
    }

    public function getParameterValue(
        ParameterAttributeInterface $attribute,
        ParameterAttributeResolveContext $context
    ): Result {
        if (!$attribute instanceof self) {
            throw new UnexpectedAttributeException(self::class, $attribute);
        }

        $data = $context->getData();
        $firstResolved = null;

        foreach ($this->aliases as $alias) {
            $result = $data->getValue($alias);
            if (!$result->isResolved()) {
                continue;
            }
            $value = $result->getValue();
            if ($firstResolved === null) {
                $firstResolved = $result;
            }
            if (is_string($value)) {
                if (trim($value) !== '') {
                    return $result;
                }
                continue;
            }
            if ($value !== null) {
                return $result;
            }
        }

        return $firstResolved ?? Result::fail();
    }

    public function getResolver(): self
    {
        return $this;
    }
}
