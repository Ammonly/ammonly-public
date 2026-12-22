<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Password;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use LogicException;

/**
 * Spends one full password hash verification when a sign-in is refused before the account's own hash is checked
 * (unknown, blocked or locked account), so the response time does not reveal which accounts exist.
 *
 * @package App\Core\Security\Password
 */
final class PasswordTimingEqualizer
{
    /** @var string Bcrypt digest (cost 12) matching PHP 8.4+/8.6 PASSWORD_DEFAULT cost; no known password matches. */
    public const string BCRYPT_DIGEST = '$2y$12$bGwisHcfrnZtGUrFhOa9MOALHToe570E5iiehpnkuo4apir7q3z0q';

    /** @var string Argon2id digest matching default Argon2id parameters; no known password matches. */
    public const string ARGON2ID_DIGEST =
        '$argon2id$v=19$m=65536,t=4,p=1$eGVobENGN3F0anV5WnFHag$aOJMo0mVch2fUc/Mxan0S5T7XCt7CZ64bx0hLimDQkA';

    /** Returns the active password hashing algorithm (Argon2id when supported, else PASSWORD_DEFAULT). */
    public static function defaultAlgorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }

    /** Hashes a plain-text password with {@see self::defaultAlgorithm()} so account digests match the equalizer. */
    public static function hash(string $plainPassword): string
    {
        return password_hash($plainPassword, self::defaultAlgorithm());
    }

    /** Generates a cryptographically random password digest for non-password (SSO, virtual, AI, guest) accounts. */
    public static function hashRandomUnusable(): string
    {
        return self::hash(bin2hex(random_bytes(32)));
    }

    /**
     * Hashes a plain-text password during installation using Argon2id (with fast real Argon2id parameters under
     * PHPUnit so installer test suites stay within the sub-second unit budget while matching the Argon2id algorithm).
     */
    public static function hashForProvisioning(string $plainPassword, ?bool $fastTestParameters = null): string
    {
        $algo = self::defaultAlgorithm();
        $useFast = $fastTestParameters ?? defined('PHPUNIT_COMPOSER_INSTALL');
        $options = ($useFast && defined('PASSWORD_ARGON2ID') && $algo === PASSWORD_ARGON2ID)
            ? ['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1]
            : [];

        return password_hash($plainPassword, $algo, $options);
    }

    /** Generates a random unusable Argon2id digest for system daemon provisioning. */
    public static function hashRandomUnusableForProvisioning(?bool $fastTestParameters = null): string
    {
        return self::hashForProvisioning(bin2hex(random_bytes(32)), $fastTestParameters);
    }

    /** Checks whether a stored password digest requires rehashing under {@see self::defaultAlgorithm()}. */
    public static function needsRehash(string $passwordHash): bool
    {
        return $passwordHash !== '' && password_needs_rehash($passwordHash, self::defaultAlgorithm());
    }

    /** Returns the dummy timing-equalization digest matching {@see self::defaultAlgorithm()}. */
    public static function defaultDigest(): string
    {
        return defined('PASSWORD_ARGON2ID') ? self::ARGON2ID_DIGEST : self::BCRYPT_DIGEST;
    }

    /**
     * Verifies the password against a digest that must never match.
     *
     * @throws LogicException When the digest matches, which would let this guard authenticate somebody.
     */
    public static function equalize(string $password, string $digest): void
    {
        if (password_verify($password, $digest)) {
            throw new LogicException('The timing equalization digest must never match a password.');
        }
    }
}
