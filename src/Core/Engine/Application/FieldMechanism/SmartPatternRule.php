<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\FieldMechanism;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Attribute;
use Yiisoft\Validator\DumpedRuleInterface;
use Yiisoft\Validator\Rule\Trait\SkipOnEmptyTrait;
use Yiisoft\Validator\Rule\Trait\SkipOnErrorTrait;
use Yiisoft\Validator\SkipOnEmptyInterface;
use Yiisoft\Validator\SkipOnErrorInterface;

/**
 * Yii3 Validator rule wrapping `SmartPatternEngine` (`Regex + <:fn:>`), implementing
 * `DumpedRuleInterface` so `RulesDumper::asArray()` exports identical validation and mask rules to JS.
 *
 * @package App\Core\Engine\Application\FieldMechanism
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final class SmartPatternRule implements
    DumpedRuleInterface,
    SkipOnEmptyInterface,
    SkipOnErrorInterface
{
    use SkipOnEmptyTrait;
    use SkipOnErrorTrait;

    public const string RULE_NAME = 'ammonly.smartPattern';

    private SmartPatternEngine $engine;

    public function __construct(
        private readonly string $pattern,
        private readonly string $fieldLabel = 'Value',
        ?SmartPatternEngine $engine = null,
        bool|callable|null $skipOnEmpty = true,
        private bool $skipOnError = false,
    ) {
        $this->engine = $engine ?? new SmartPatternEngine();
        $this->skipOnEmpty = $skipOnEmpty;
    }

    public function getName(): string
    {
        return self::RULE_NAME;
    }

    public function getPattern(): string
    {
        return $this->pattern;
    }

    public function getFieldLabel(): string
    {
        return $this->fieldLabel;
    }

    public function getEngine(): SmartPatternEngine
    {
        return $this->engine;
    }

    public function getHandler(): string
    {
        return SmartPatternRuleHandler::class;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        $exported = $this->engine->exportClientPatternMetadata($this->pattern);

        return [
            'pattern'     => $this->pattern,
            'jsRegex'     => $exported['jsRegex'],
            'flags'       => $exported['flags'],
            'tokens'      => $exported['tokens'],
            'refFields'   => $exported['refFields'],
            'skipOnEmpty' => $this->getSkipOnEmptyOption(),
            'skipOnError' => $this->skipOnError,
            'message'     => [
                'template'   => sprintf('Field "%s" does not match the required format.', $this->fieldLabel),
                'parameters' => ['field' => $this->fieldLabel],
            ],
        ];
    }
}
