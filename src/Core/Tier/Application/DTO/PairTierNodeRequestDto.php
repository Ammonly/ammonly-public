<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for pairing a remote standalone tier instance with Panel.
 *
 * @package App\Core\Tier\Application\DTO
 */
final class PairTierNodeRequestDto
{
    private const array ALLOWED_ENVIRONMENTS = ['production', 'staging', 'development'];

    #[Required(message: 'Join Token is required.')]
    #[Length(min: 32, max: 8192, lessThanMinMessage: 'Join Token is too short.')]
    public string $joinToken = '';

    #[Length(max: 128)]
    public string $expectedFingerprint = '';

    #[In(self::ALLOWED_ENVIRONMENTS, strict: true, message: 'Invalid environment name.')]
    public string $environment = 'production';

    public function __construct(
        string $joinToken = '',
        string $expectedFingerprint = '',
        string $environment = 'production',
    ) {
        $this->joinToken = trim($joinToken);
        $this->expectedFingerprint = trim($expectedFingerprint);
        $this->environment = trim($environment) !== '' ? strtolower(trim($environment)) : 'production';
    }
}
