<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Password;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Validates password strength in accordance with NIST SP 800-63B and OWASP ASVS standards.
 *
 * Checks minimum length, contextual user attributes (username, email),
 * predictable/trivial patterns, and compromised password breach lists.
 *
 * @package App\Core\Security\Password
 */
final readonly class PasswordStrengthValidator
{
    /** @var int Minimum password character length according to NIST SP 800-63B. */
    public const int MIN_PASSWORD_LENGTH = 12;

    public function __construct(
        private CompromisedPasswordValidatorInterface $compromisedValidator = new HibpCompromisedPasswordValidator()
    ) {
    }

    /**
     * Validates new password strength in accordance with NIST SP 800-63B.
     *
     * @param string $password Proposed password.
     * @param string $username User login name.
     * @param string $email User email.
     * @return string|null Error message or null if compliant.
     */
    public function validate(string $password, string $username, string $email): ?string
    {
        $minLength = max(
            self::MIN_PASSWORD_LENGTH,
            RuntimeSettingResolver::getInt('auth_min_password_length', null, AppTier::panel()->prefix(), 128)
        );
        if (mb_strlen($password) < $minLength) {
            return sprintf('Password must be at least %d characters long.', $minLength);
        }

        $contextError = $this->checkPasswordContextRestrictions($password, $username, $email);
        if ($contextError !== null) {
            return $contextError;
        }

        return $this->checkTrivialPasswords($password);
    }

    private function checkPasswordContextRestrictions(string $password, string $username, string $email): ?string
    {
        $lowerPwd = mb_strtolower($password);
        $lowerUser = mb_strtolower($username);
        $emailPrefix = mb_strtolower(explode('@', $email)[0] ?? '');

        if ($lowerUser !== '' && str_contains($lowerPwd, $lowerUser)) {
            return 'Password cannot contain your username.';
        }

        if ($emailPrefix !== '') {
            $tokens = preg_split('/[._\-+]/', $emailPrefix) ?: [];
            $tokens[] = $emailPrefix;
            foreach ($tokens as $token) {
                if (mb_strlen($token) >= 3 && str_contains($lowerPwd, $token)) {
                    return 'Password cannot contain parts of your email address.';
                }
            }
        }

        return null;
    }

    private function checkTrivialPasswords(string $password): ?string
    {
        $lowerPwd = mb_strtolower($password);
        $trivial = ['password1234', 'haslo1234567', 'admin1234567', 'welcome12345'];
        foreach ($trivial as $bad) {
            if (str_contains($lowerPwd, $bad)) {
                return 'Password is too predictable or easily guessable.';
            }
        }

        if ($this->compromisedValidator->isCompromised($password)) {
            return 'The chosen password has appeared in a data breach. Please choose a different password.';
        }

        return null;
    }
}
