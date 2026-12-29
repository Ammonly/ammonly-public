<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DomainException;

/**
 * Domain exception raised when API account provisioning or rotation violates Zero-Trust security rules.
 */
final class ApiAccountProvisioningException extends DomainException
{
    public static function superuserForbiddenForExternalKey(): self
    {
        return new self(
            'External User-plane API accounts cannot be bound to superuser identities; '
            . 'assign a dedicated least-privilege tier user and profile.'
        );
    }

    public static function builtInSystemAccountProtected(string $operation): self
    {
        return new self(sprintf('Built-in system API account cannot undergo [%s].', $operation));
    }

    public static function invalidIdentityBinding(string $reason): self
    {
        return new self('Invalid API account identity binding: ' . $reason);
    }

    public static function accountNotFound(int $accountId): self
    {
        return new self(sprintf('API account #%d was not found on the target tier.', $accountId));
    }

    public static function reservedSystemAccountName(string $name): self
    {
        return new self(sprintf('Account name [%s] uses a reserved cluster/system prefix.', $name));
    }

    public static function privilegeCeilingExceeded(string $reason): self
    {
        return new self('Privilege ceiling exceeded: ' . $reason);
    }
}
