<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Contract for an Axis-3 single-field duplicate normalization and token-generation strategy.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface DuplicateMatcherInterface
{
    /** Unique lowercase snake_case matcher key matching Picklist `181` or module-registered value. */
    public function name(): string;

    /** Human-readable English label (translated via i18n catalogs). */
    public function label(): string;

    /**
     * List of canonical `UIType` machine names allowed to use this duplicate matcher.
     *
     * @return list<string>
     */
    public function compatibleUiTypes(): array;

    /**
     * Extracts normalized comparison tokens from a field value (hashed via SHA-256 by the duplicate engine).
     *
     * @param mixed                $value   Raw or normalized field value.
     * @param FieldMetadata        $field   Field metadata definition.
     * @param array<string, mixed> $context Active record payload context.
     * @return list<string> Non-empty canonical lowercase tokens.
     */
    public function buildTokens(mixed $value, FieldMetadata $field, array $context = []): array;
}
