<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Validator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Yiisoft\Validator\Result;

/**
 * Reusable Yii3 Validator callbacks validating dynamic architectural tier slugs,
 * numeric tier IDs, and impersonation contexts against `TierRegistry`.
 *
 * @package App\Core\Tier\Application\Validator
 */
final readonly class TierInputValidator
{
    /**
     * Validates a canonical lowercase tier slug (e.g. `panel`, `crm`, or a registered extension tier).
     */
    public static function validateCanonicalTier(mixed $value): Result
    {
        $result = new Result();
        if (!is_string($value) || AppTier::tryFrom(trim($value)) === null) {
            $result->addError('Invalid target tier.');
        }

        return $result;
    }

    /**
     * Validates a numeric architectural tier ID against all registered `TierRegistry` descriptors.
     */
    public static function validateTierId(mixed $value): Result
    {
        $result = new Result();
        $isNumericInt = is_int($value) || (is_string($value) && ctype_digit($value));
        if (!$isNumericInt || TierRegistry::findById((int) $value) === null) {
            $result->addError('Unsupported architectural tier ID.');
        }

        return $result;
    }

    /**
     * Validates an impersonation target context (`''`, `'local'`, or any registered tier slug/alias).
     */
    public static function validateImpersonationContext(mixed $value): Result
    {
        $result = new Result();
        if (!is_string($value)) {
            $result->addError('Invalid impersonation target context.');
            return $result;
        }

        $clean = strtolower(trim($value));
        if ($clean === '' || $clean === 'local') {
            return $result;
        }

        if (AppTier::tryFromProfile($clean) === null) {
            $result->addError('Invalid impersonation target context.');
        }

        return $result;
    }
}
