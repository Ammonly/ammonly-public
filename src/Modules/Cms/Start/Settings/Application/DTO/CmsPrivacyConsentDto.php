<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;

/**
 * Validated request DTO for saving cookie consent choices (Guest or Customer).
 *
 * @package App\Modules\Cms\Start\Settings\Application\DTO
 */
final class CmsPrivacyConsentDto
{
    #[In(['essential', 'functional', 'all', 'custom'], skipOnEmpty: true, message: 'Invalid consent preset.')]
    public ?string $preset = null;

    public bool $functional = false;
    public bool $analytics = false;
    public bool $marketing = false;

    public function __construct(
        ?string $preset = null,
        mixed $functional = false,
        mixed $analytics = false,
        mixed $marketing = false
    ) {
        $this->preset = self::parsePreset($preset);
        $this->functional = self::parseBool($functional);
        $this->analytics = self::parseBool($analytics);
        $this->marketing = self::parseBool($marketing);
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'preset'     => $this->preset = self::parsePreset($value),
            'functional' => $this->functional = self::parseBool($value),
            'analytics'  => $this->analytics = self::parseBool($value),
            'marketing'  => $this->marketing = self::parseBool($value),
            default      => null,
        };
    }

    private static function parsePreset(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = strtolower(trim($value));

        return $clean === '' ? null : $clean;
    }

    /**
     * Resolves canonical consent matrix where `essential` is always locked true.
     *
     * @return array{essential: bool, functional: bool, analytics: bool, marketing: bool, mode: string}
     */
    public function resolveCategories(): array
    {
        $preset = is_string($this->preset) ? strtolower(trim($this->preset)) : null;
        [$func, $ana, $mkt] = match ($preset) {
            'essential'  => [false, false, false],
            'functional' => [true, false, false],
            'all'        => [true, true, true],
            default      => [$this->functional, $this->analytics, $this->marketing],
        };

        $mode = 'essential';
        if ($func && $ana && $mkt) {
            $mode = 'all';
        } elseif ($func || $ana || $mkt) {
            $mode = 'functional';
        }

        return [
            'essential'  => true,
            'functional' => $func,
            'analytics'  => $ana,
            'marketing'  => $mkt,
            'mode'       => $mode,
        ];
    }

    private static function parseBool(mixed $val): bool
    {
        if (is_bool($val)) {
            return $val;
        }
        if (is_int($val) || is_float($val)) {
            return (int) $val === 1;
        }

        return is_string($val) && in_array(strtolower(trim($val)), ['1', 'true', 'on', 'yes'], true);
    }
}
