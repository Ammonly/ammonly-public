<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Supported federated Single Sign-On protocols.
 */
enum SsoProtocol: string
{
    case Oidc = 'oidc';
    case Saml2 = 'saml2';

    public static function fromString(string $raw): self
    {
        return self::tryFrom(strtolower(trim($raw))) ?? self::Oidc;
    }
}
