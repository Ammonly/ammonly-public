<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Sso\Domain\Repository\SsoAuthStateRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Utils\JsonArrayHelper;

/**
 * Core HMAC-signed MFA ticket issuer backed by atomic SQL state storage (zero runtime JSON files).
 */
final class MfaTicketService implements MfaTicketIssuerInterface, ResettableCacheInterface
{
    private const int DEFAULT_TTL_SECONDS = 180;
    private const int MAX_IN_MEMORY_ENTRIES = 4096;

    /** @var array<string, int> In-memory consumed ticket ledger for current PHP worker / unit tests. */
    private static array $consumedTickets = [];

    public function __construct(
        private readonly ?SsoAuthStateRepositoryInterface $stateRepository = null
    ) {
    }

    public static function clearInMemoryLedger(): void
    {
        self::$consumedTickets = [];
    }

    /** {@inheritdoc} */
    public static function resetMemoryState(): void
    {
        self::clearInMemoryLedger();
    }

    /** {@inheritdoc} */
    public function generateMfaTicket(int $userId, int $tierId = 0): string
    {
        $resolvedTierId = $tierId > 0 ? $tierId : (new TierPrefixResolver())->resolveTier()->tierId();
        $payload = base64_encode((string) json_encode([
            'uid' => $userId,
            'tid' => $resolvedTierId,
            'exp' => time() + self::DEFAULT_TTL_SECONDS,
            'rnd' => bin2hex(random_bytes(8)),
        ]));
        $sig = hash_hmac('sha256', $payload, $this->resolveSigningKey());

        return $payload . '.' . $sig;
    }

    /** {@inheritdoc} */
    public function consumeMfaTicket(string $ticket): void
    {
        if (trim($ticket) === '') {
            return;
        }

        $now = time();
        $this->recordInMemoryConsumed(hash('sha256', $ticket), $now + self::DEFAULT_TTL_SECONDS, $now);

        if ($this->stateRepository !== null) {
            $tierId = $this->extractTicketTierId($ticket) ?? (new TierPrefixResolver())->resolveTier()->tierId();
            $this->stateRepository->recordConsumedToken(
                rawToken: $ticket,
                stateType: SsoAuthStateRepositoryInterface::TYPE_MFA_TICKET,
                tierId: $tierId,
                ttlSeconds: self::DEFAULT_TTL_SECONDS
            );
        }
    }

    /** {@inheritdoc} */
    public function validateMfaTicket(string $ticket, int $expectedTierId = 0): ?int
    {
        $data = $this->isTicketConsumed($ticket) ? null : $this->verifyAndDecodePayload($ticket);
        if (!$this->isValidTicketPayload($data, $expectedTierId, time())) {
            return null;
        }

        /** @var array<string, mixed> $data */
        return (int) $data['uid'];
    }

    /**
     * Atomically verifies signature, expiration, and tier binding and consumes the ticket in one step.
     *
     * Prevents TOCTOU races between separate validate and consume calls by requiring atomic single-use
     * insertion in the backing SQL state repository.
     */
    public function validateAndConsumeMfaTicket(string $ticket, int $expectedTierId = 0): ?int
    {
        $now = time();
        $data = trim($ticket) !== '' ? $this->verifyAndDecodePayload($ticket) : null;
        if (!$this->isValidTicketPayload($data, $expectedTierId, $now)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        $consumed = $this->tryConsumeValidatedTicket($ticket, (int) $data['tid'], (int) $data['exp'], $now);

        return $consumed ? (int) $data['uid'] : null;
    }

    private function tryConsumeValidatedTicket(string $ticket, int $tierId, int $expiresAt, int $now): bool
    {
        $ticketHash = hash('sha256', $ticket);
        $this->pruneInMemoryLedger($now);
        if (isset(self::$consumedTickets[$ticketHash]) && self::$consumedTickets[$ticketHash] >= $now) {
            return false;
        }

        $recorded = $this->stateRepository === null || $this->stateRepository->recordConsumedToken(
            rawToken: $ticket,
            stateType: SsoAuthStateRepositoryInterface::TYPE_MFA_TICKET,
            tierId: $tierId,
            ttlSeconds: max(30, $expiresAt - $now)
        );
        $this->recordInMemoryConsumed($ticketHash, $expiresAt, $now);

        return $recorded;
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function isValidTicketPayload(?array $data, int $expectedTierId, int $now): bool
    {
        return $data !== null
            && isset($data['uid'], $data['exp'])
            && is_numeric($data['uid'])
            && is_numeric($data['exp'])
            && (int) $data['uid'] > 0
            && $now <= (int) $data['exp']
            && $this->matchesExpectedTier($data, $expectedTierId);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function matchesExpectedTier(array $data, int $expectedTierId): bool
    {
        $ticketTierId = isset($data['tid']) && is_numeric($data['tid']) ? (int) $data['tid'] : 0;
        if ($ticketTierId <= 0) {
            return false;
        }

        $activeTierId = $expectedTierId > 0
            ? $expectedTierId
            : (new TierPrefixResolver())->resolveTier()->tierId();

        return $ticketTierId === $activeTierId;
    }

    private function recordInMemoryConsumed(string $ticketHash, int $expiresAt, int $now): void
    {
        $this->pruneInMemoryLedger($now);
        if (count(self::$consumedTickets) >= self::MAX_IN_MEMORY_ENTRIES) {
            asort(self::$consumedTickets, SORT_NUMERIC);
            self::$consumedTickets = array_slice(
                self::$consumedTickets,
                -intdiv(self::MAX_IN_MEMORY_ENTRIES, 2),
                null,
                true
            );
        }
        self::$consumedTickets[$ticketHash] = $expiresAt;
    }

    private function pruneInMemoryLedger(int $now): void
    {
        foreach (self::$consumedTickets as $hash => $exp) {
            if ($exp < $now) {
                unset(self::$consumedTickets[$hash]);
            }
        }
    }

    private function isTicketConsumed(string $ticket): bool
    {
        if (trim($ticket) === '') {
            return true;
        }

        $ticketHash = hash('sha256', $ticket);
        if (isset(self::$consumedTickets[$ticketHash]) && self::$consumedTickets[$ticketHash] >= time()) {
            return true;
        }

        return $this->stateRepository !== null
            && $this->stateRepository->isTokenConsumed($ticket, SsoAuthStateRepositoryInterface::TYPE_MFA_TICKET);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function verifyAndDecodePayload(string $ticket): ?array
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 2 || strlen($parts[1]) !== 64 || !ctype_xdigit($parts[1])) {
            return null;
        }

        [$payload, $sig] = $parts;
        $decodedPayload = base64_decode($payload, true);
        $expectedSig = hash_hmac('sha256', $payload, $this->resolveSigningKey());
        if ($decodedPayload === false || $decodedPayload === '' || !hash_equals($expectedSig, $sig)) {
            return null;
        }

        $data = JsonArrayHelper::decode($decodedPayload);

        return $data !== [] ? $data : null;
    }

    private function extractTicketTierId(string $ticket): ?int
    {
        $data = $this->verifyAndDecodePayload($ticket);
        return isset($data['tid']) && (int) $data['tid'] > 0 ? (int) $data['tid'] : null;
    }

    private function resolveSigningKey(): string
    {
        return AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: 'ammonly-mfa-ticket-signing-v1',
            dedicatedEnvKeys: ['MFA_SIGNING_KEY'],
            explicitKey: null,
            missingErrorMessage:
                'MFA ticket signing key is not configured and config/settings/security.php is missing.'
        );
    }
}
