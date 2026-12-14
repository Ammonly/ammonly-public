<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Validator\TierInputValidator;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/system/tier-context/switch`.
 *
 * Persists the active managed tier in Panel session without polluting browser `GET` URLs.
 *
 * @package App\Core\Tier\Application\DTO
 */
final readonly class SwitchAdminTierContextDto
{
    private const string DEFAULT_REDIRECT_PATH = '/dashboard';

    public function __construct(
        #[Required(message: 'Target tier is required.')]
        #[Regex(pattern: '/^[a-z][a-z0-9_-]{1,31}$/', message: 'Target tier format is invalid.')]
        #[Callback(callback: [TierInputValidator::class, 'validateCanonicalTier'])]
        public ?string $tier = null,
        #[Length(max: 255, skipOnEmpty: true)]
        public string $currentPath = self::DEFAULT_REDIRECT_PATH,
    ) {
    }

    public function resolvedTierSlug(): string
    {
        return is_string($this->tier) ? strtolower(trim($this->tier)) : 'panel';
    }

    public function resolvedCurrentPath(): string
    {
        $trimmed = trim($this->currentPath);
        if ($trimmed === '' || !str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//')) {
            return self::DEFAULT_REDIRECT_PATH;
        }
        $parsed = \App\Shared\Http\SafeUriParser::parse($trimmed);
        $path = (string) ($parsed->path ?? self::DEFAULT_REDIRECT_PATH);

        return $path !== '' && str_starts_with($path, '/') ? $path : self::DEFAULT_REDIRECT_PATH;
    }
}
