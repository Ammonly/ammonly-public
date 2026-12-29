<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Defines allowed primary authentication mechanisms for a user identity.
 */
enum UserAuthMode: string
{
    case LocalAndSso = 'local_and_sso';
    case LocalOnly = 'local_only';
    case SsoOnly = 'sso_only';

    public static function fromNullable(?string $raw): self
    {
        if ($raw === null || trim($raw) === '') {
            return self::LocalAndSso;
        }

        return self::tryFrom(strtolower(trim($raw))) ?? self::LocalAndSso;
    }

    public function allowsLocalPassword(): bool
    {
        return $this !== self::SsoOnly;
    }

    public function allowsFederatedSso(): bool
    {
        return $this !== self::LocalOnly;
    }
}
