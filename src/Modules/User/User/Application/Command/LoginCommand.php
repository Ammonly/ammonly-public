<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Application\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * User Login Command DTO.
 *
 * Encapsulates credentials and client metadata submitted from login form.
 *
 * @package App\Modules\User\Application\Command
 */
final readonly class LoginCommand
{
    public string $email;
    public string $login;

    /**
     * LoginCommand constructor.
     *
     * @param string $email User email address.
     * @param string $password Submitted plain-text password.
     * @param string $ipAddress Client IP address.
     * @param string|null $userAgent Client User-Agent string.
     * @param string|null $httpProtocol HTTP protocol version string.
     * @param string|null $requestId Unique request identifier.
     */
    public function __construct(
        string $email,
        public string $password,
        public string $ipAddress = '127.0.0.1',
        public ?string $userAgent = null,
        public ?string $httpProtocol = null,
        public ?string $requestId = null,
    ) {
        $this->email = $email;
        $this->login = $email;
    }
}
