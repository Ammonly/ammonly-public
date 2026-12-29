<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiOwnershipMode;
use App\Core\Api\Domain\Model\ApiPlane;
use DateTimeImmutable;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated command DTO for provisioning or updating a tier-scoped API account in `system_api`.
 */
final readonly class ProvisionApiAccountDto
{
    /**
     * @param list<string> $allowedIps
     * @param list<string> $scopes
     */
    public function __construct(
        #[Required]
        #[Length(min: 2, max: 100)]
        public string $name = '',
        #[Number(min: 1, max: 4)]
        public int $tierId = 1,
        public ApiPlane $apiPlane = ApiPlane::User,
        public ?int $boundUserId = null,
        #[Number(min: 1)]
        public int $profileId = 1,
        #[Number(min: 1)]
        public int $accessId = 1,
        public ApiOwnershipMode $ownershipMode = ApiOwnershipMode::User,
        public bool $generateClientSecret = false,
        public ?string $mtlsFingerprint = null,
        #[Callback([self::class, 'validateAllowedIps'])]
        public array $allowedIps = [],
        public array $scopes = [],
        #[Number(min: 1, max: 60000)]
        public int $rateLimitPerMinute = 120,
        #[Number(min: 1, max: 1000000)]
        public int $maxRecordsPerHour = 10_000,
        #[Callback([self::class, 'validateExpiresAt'])]
        public ?string $expiresAt = null,
        public ?string $description = null,
        #[Number(min: 0, max: 3)]
        public int $specialAccess = 1,
    ) {
    }

    public static function validateAllowedIps(mixed $value): Result
    {
        $result = new Result();
        if (!is_array($value)) {
            return $result->addError('allowedIps must be a list of IP addresses or CIDR ranges.');
        }
        foreach ($value as $entry) {
            if (!is_string($entry) || !self::isValidIpOrCidr(trim($entry))) {
                $result->addError('Invalid IP address or CIDR range in allowedIps.');
                break;
            }
        }

        return $result;
    }

    public static function validateExpiresAt(mixed $value): Result
    {
        $result = new Result();
        if ($value === null || $value === '') {
            return $result;
        }
        if (!is_string($value)) {
            return $result->addError('expiresAt must be a valid datetime string.');
        }
        $trimmed = trim($value);
        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $trimmed)
            ?: DateTimeImmutable::createFromFormat(DateTimeImmutable::ATOM, $trimmed);
        if ($parsed === false) {
            $result->addError('expiresAt must use Y-m-d H:i:s or ISO-8601 format.');
        }

        return $result;
    }

    private static function isValidIpOrCidr(string $entry): bool
    {
        if ($entry === '') {
            return false;
        }
        if (!str_contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }
        [$ip, $mask] = explode('/', $entry, 2);
        $maxBits = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? 128 : 32;

        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && ctype_digit($mask)
            && (int) $mask >= 0
            && (int) $mask <= $maxBits;
    }
}
