<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Session\Domain\Model\SessionAuthMethod;

/**
 * Immutable value object representing authentication attempt audit parameters.
 *
 * @package App\Modules\Workspace\Start\Users\Domain\Model
 */
final readonly class AuthAttemptLog
{
    /**
     * AuthAttemptLog constructor.
     *
     * @param int|null    $userId          User ID if identified, null otherwise.
     * @param bool        $status          True for successful login, false for failure.
     * @param int         $failureReason   Failure code from AuthFailureReason.
     * @param string      $ipAddress       Client IP address.
     * @param string|null $userAgent       Client User-Agent string.
     * @param string|null $httpProtocol    HTTP protocol version.
     * @param string|null $requestId       Request correlation UUID.
     * @param string|null $loginIdentifier Login/username attempted.
     */
    public function __construct(
        public ?int $userId,
        public bool $status,
        public int $failureReason,
        public string $ipAddress,
        public ?string $userAgent = null,
        public ?string $httpProtocol = null,
        public ?string $requestId = null,
        public ?string $loginIdentifier = null,
        public string $userType = 'administrator',
        public int $actorTierId = 1,
        public string $eventType = 'login',
        public string $authMethod = SessionAuthMethod::PasswordLogin->value,
        public bool $mfaUsed = false,
        public ?string $sessionHash = null,
        public ?string $deviceType = null,
        public ?string $browserFamily = null,
        public ?string $osFamily = null,
        public ?string $acceptLanguage = null,
        public ?string $countryCode = null,
        public ?int $authDurationMs = null,
    ) {
    }
}
