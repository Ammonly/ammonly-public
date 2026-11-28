<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Csrf;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Csrf\CsrfTokenInterface;
use Yiisoft\Csrf\MaskedCsrfToken;
use Yiisoft\Session\SessionInterface;

/**
 * Yii Session-Backed CSRF Token Manager with `yiisoft/csrf` BREACH Masking.
 *
 * Implements both `CsrfTokenManagerInterface` and `Yiisoft\Csrf\CsrfTokenInterface`,
 * storing cryptographically strong 256-bit tokens in Yii3 Session storage while
 * emitting per-render XOR-masked tokens (`MaskedCsrfToken`) to defeat BREACH/CRIME.
 *
 * @package App\Core\Security\Csrf
 */
final class YiiSessionCsrfTokenManager implements CsrfTokenManagerInterface, CsrfTokenInterface
{
    /** @var string Session storage key for active CSRF token. */
    public const string SESSION_CSRF_KEY = '_ammonly_csrf_token';

    private readonly MaskedCsrfToken $maskedToken;

    /**
     * YiiSessionCsrfTokenManager constructor.
     *
     * @param SessionInterface $session Active Yii3 session instance.
     */
    public function __construct(
        private readonly SessionInterface $session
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

    /**
     * {@inheritdoc}
     */
    public function validateToken(?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }

        $activeToken = $this->getToken();
        if ($activeToken === '') {
            return false;
        }

        return $this->maskedToken->validate($token) || hash_equals($activeToken, $token);
    }

    /**
     * {@inheritdoc}
     */
    public function regenerateToken(): string
    {
        $this->ensureSessionActive();
        return $this->generateAndStoreToken();
    }

    /**
     * Generates a random 32-byte hex token and persists it to active session.
     *
     * @return string Generated CSRF token.
     */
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

    /**
     * Ensures session storage is active.
     */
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

