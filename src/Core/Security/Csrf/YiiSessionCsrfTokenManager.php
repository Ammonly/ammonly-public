<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Csrf;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Csrf\CsrfTokenInterface;
use Yiisoft\Csrf\MaskedCsrfToken;
use Yiisoft\Session\SessionInterface;

/**
 * Yii Session-Backed & Stateless Pre-Session Guest CSRF Token Manager with `yiisoft/csrf` BREACH Masking.
 *
 * Implements both `CsrfTokenManagerInterface` and `Yiisoft\Csrf\CsrfTokenInterface`:
 * - Uses cryptographically strong 256-bit tokens stored in Yii3 Session storage once a stateful or
 *   authenticated session exists,
 * - Delegates cookieless/stateless anonymous guest requests to `StatelessGuestCsrfCookieService` when
 *   configured so read-only anonymous GET traffic never inserts rows into `{prefix}mod_user_sessions`,
 * - Emits per-render XOR-masked tokens (`MaskedCsrfToken`) to defeat BREACH/CRIME.
 */
final class YiiSessionCsrfTokenManager implements CsrfTokenManagerInterface, CsrfTokenInterface
{
    /** @var string Session storage key for active CSRF token. */
    public const string SESSION_CSRF_KEY = '_ammonly_csrf_token';

    private readonly MaskedCsrfToken $maskedToken;

    public function __construct(
        private readonly SessionInterface $session,
        private readonly ?StatelessGuestCsrfCookieService $guestCsrfCookies = null,
    ) {
        $this->maskedToken = new MaskedCsrfToken(new class ($this) implements CsrfTokenInterface {
            public function __construct(private readonly YiiSessionCsrfTokenManager $manager)
            {
            }

            public function getValue(): string
            {
                return $this->manager->getToken();
            }

            public function validate(string $token): bool
            {
                $active = $this->manager->getToken();

                return $active !== '' && $token !== '' && hash_equals($active, $token);
            }
        });
    }

    /**
     * Returns a randomized BREACH-masked CSRF token via `Yiisoft\Csrf\MaskedCsrfToken`.
     */
    public function getValue(): string
    {
        return $this->maskedToken->getValue();
    }

    /**
     * Validates a masked or raw CSRF token string via `Yiisoft\Csrf\CsrfTokenInterface`.
     */
    public function validate(string $token): bool
    {
        return $this->validateToken($token);
    }

    /**
     * {@inheritdoc}
     */
    public function getToken(): string
    {
        if ($this->guestCsrfCookies === null) {
            return $this->getOrCreateSessionToken();
        }

        $existingSessionToken = $this->readExistingSessionToken();
        if ($existingSessionToken !== '') {
            return $existingSessionToken;
        }

        return $this->hasStatefulSessionPayload()
            ? $this->getOrCreateSessionToken()
            : $this->guestCsrfCookies->getOrIssueToken();
    }

    /**
     * {@inheritdoc}
     */
    public function validateToken(?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }

        if ($this->guestCsrfCookies === null) {
            $activeToken = $this->getOrCreateSessionToken();

            return $activeToken !== ''
                && ($this->maskedToken->validate($token) || hash_equals($activeToken, $token));
        }

        return $this->validateHybridSessionOrGuestToken($token);
    }

    /**
     * {@inheritdoc}
     */
    public function regenerateToken(): string
    {
        if ($this->guestCsrfCookies !== null && !$this->hasStatefulSessionPayload()) {
            return $this->guestCsrfCookies->regenerateToken();
        }

        $this->ensureSessionActive();

        return $this->generateAndStoreToken();
    }

    private function validateHybridSessionOrGuestToken(string $token): bool
    {
        $existingSessionToken = $this->readExistingSessionToken();
        if ($existingSessionToken !== '') {
            $matchesSession = $this->validateAgainstKnownSecret($existingSessionToken, $token);
            if ($matchesSession || $this->hasAuthenticatedSessionActor()) {
                return $matchesSession;
            }
        } elseif ($this->hasAuthenticatedSessionActor()) {
            $this->generateAndStoreToken();

            return false;
        }

        return $this->guestCsrfCookies !== null
            && $this->guestCsrfCookies->validateSubmittedToken($token);
    }

    private function getOrCreateSessionToken(): string
    {
        $this->ensureSessionActive();

        try {
            if ($this->session->has(self::SESSION_CSRF_KEY)) {
                $token = (string) $this->session->get(self::SESSION_CSRF_KEY);
                if ($token !== '') {
                    return $token;
                }
            }
        } catch (\Exception $e) {
            error_log('[YiiSessionCsrfTokenManager] Session get failed: ' . $e->getMessage());
        }

        return $this->generateAndStoreToken();
    }

    private function readExistingSessionToken(): string
    {
        if (!$this->session->isActive() && $this->session->getId() === null) {
            return '';
        }

        try {
            if ($this->session->has(self::SESSION_CSRF_KEY)) {
                return (string) $this->session->get(self::SESSION_CSRF_KEY);
            }
        } catch (\Exception $e) {
            error_log('[YiiSessionCsrfTokenManager] Existing session read failed: ' . $e->getMessage());
        }

        return '';
    }

    private function hasStatefulSessionPayload(): bool
    {
        if (!$this->session->isActive() && $this->session->getId() === null) {
            return false;
        }

        try {
            return $this->session->all() !== [];
        } catch (\Exception $e) {
            error_log('[YiiSessionCsrfTokenManager] Session inspection failed: ' . $e->getMessage());

            return false;
        }
    }

    private function hasAuthenticatedSessionActor(): bool
    {
        if (!$this->session->isActive() && $this->session->getId() === null) {
            return false;
        }

        try {
            return (int) $this->session->get('user_id', 0) > 0
                || is_array($this->session->get('user'))
                || (int) $this->session->get('cms_customer_id', 0) > 0
                || (int) $this->session->get('portal_actor_id', 0) > 0;
        } catch (\Exception $e) {
            error_log('[YiiSessionCsrfTokenManager] Session actor check failed: ' . $e->getMessage());

            return false;
        }
    }

    private function validateAgainstKnownSecret(string $secret, string $candidate): bool
    {
        if (hash_equals($secret, $candidate)) {
            return true;
        }

        $verifier = new MaskedCsrfToken(new class ($secret) implements CsrfTokenInterface {
            public function __construct(private readonly string $secret)
            {
            }

            public function getValue(): string
            {
                return $this->secret;
            }

            public function validate(string $token): bool
            {
                return $token !== '' && hash_equals($this->secret, $token);
            }
        });

        return $verifier->validate($candidate);
    }

    private function generateAndStoreToken(): string
    {
        $newToken = bin2hex(random_bytes(32));
        try {
            $this->session->set(self::SESSION_CSRF_KEY, $newToken);
        } catch (\Exception $e) {
            error_log('[YiiSessionCsrfTokenManager] Session set failed: ' . $e->getMessage());
        }

        return $newToken;
    }

    private function ensureSessionActive(): void
    {
        if (!$this->session->isActive()) {
            try {
                $this->session->open();
            } catch (\Exception $e) {
                error_log('[YiiSessionCsrfTokenManager] Session open failed: ' . $e->getMessage());
            }
        }
    }
}
