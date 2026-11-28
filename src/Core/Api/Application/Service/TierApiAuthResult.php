<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiMethodDefinition;

/**
 * Value Object representing the result of tier API authorization check.
 *
 * @package App\Core\Api\Application\Service
 */
final readonly class TierApiAuthResult
{
    /**
     * TierApiAuthResult constructor.
     */
    public function __construct(
        public bool $authorized,
        public ?ApiMethodDefinition $definition = null,
        public ?string $errorCode = null,
        public string $errorMessage = '',
        public int $httpStatus = 200
    ) {
    }

    public static function ok(ApiMethodDefinition $definition): self
    {
        return new self(
            authorized: true,
            definition: $definition
        );
    }

    public static function allow(?ApiMethodDefinition $definition = null): self
    {
        return new self(
            authorized: true,
            definition: $definition
        );
    }

    public static function forbidden(string $code, string $message, int $status = 403): self
    {
        return new self(
            authorized: false,
            errorCode: $code,
            errorMessage: $message,
            httpStatus: $status
        );
    }

    public function isAuthorized(): bool
    {
        return $this->authorized;
    }

    public function isForbidden(): bool
    {
        return !$this->authorized;
    }
}
