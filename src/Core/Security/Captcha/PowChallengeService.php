<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Captcha;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\NonceCacheInterface;
use InvalidArgumentException;

/**
 * Self-Hosted Cryptographic Proof-of-Work (PoW) CAPTCHA Service.
 *
 * Protects guest forms (contact, newsletter, registration, password reset) against automated bots
 * with zero external third-party domains, zero tracking cookies, and built-in replay protection.
 *
 * @package App\Core\Security\Captcha
 */
final class PowChallengeService
{
    public const string ALGORITHM = 'SHA-256';
    public const int DIFFICULTY_EASY = 25000;
    public const int DIFFICULTY_MODERATE = 50000;
    public const int DIFFICULTY_HARD = 100000;
    public const int MAX_CONSUMED_ENTRIES = 2048;

    /** @var array<string, int> Map of consumed challenge hash => expiration Unix timestamp. */
    private array $consumedChallenges = [];

    /**
     * @param string                   $secretKey         HMAC secret key for signing challenges.
     * @param int                      $defaultComplexity Default maximum iteration number (`maxnumber`).
     * @param int                      $defaultTtlSeconds Challenge validity window in seconds.
     * @param NonceCacheInterface|null $nonceCache        Optional distributed cache for replay protection.
     */
    public function __construct(
        private readonly string $secretKey,
        private readonly int $defaultComplexity = self::DIFFICULTY_MODERATE,
        private readonly int $defaultTtlSeconds = 300,
        private readonly ?NonceCacheInterface $nonceCache = null
    ) {
        if (trim($this->secretKey) === '') {
            throw new InvalidArgumentException('PoW secret key must not be empty.');
        }
    }

    /**
     * Generates a signed Proof-of-Work challenge payload compatible with standard Altcha / PoW clients.
     *
     * @param int|null $complexity Optional override for `maxnumber`.
     * @param int|null $ttlSeconds Optional override for expiration TTL in seconds.
     * @param int|null $now        Optional current Unix timestamp (for deterministic testing).
     * @param int|null $secretNum  Optional deterministic target number (for testing).
     * @return array{
     *     algorithm: string,
     *     challenge: string,
     *     maxnumber: int,
     *     salt: string,
     *     signature: string
     * }
     */
    public function createChallenge(
        ?int $complexity = null,
        ?int $ttlSeconds = null,
        ?int $now = null,
        ?int $secretNum = null
    ): array {
        $maxNumber = max(10, $complexity ?? $this->defaultComplexity);
        $ttl = max(10, $ttlSeconds ?? $this->defaultTtlSeconds);
        $expiresAt = ($now ?? time()) + $ttl;

        $targetNumber = $secretNum !== null
            ? max(0, min($maxNumber, $secretNum))
            : random_int(0, $maxNumber);

        // Trailing '&' acts as a strict non-digit delimiter so SHA-256(salt + number) stays 100%
        // compatible with ALTCHA clients while preventing digit-shifting between salt and number.
        $salt = bin2hex(random_bytes(12)) . '?expires=' . $expiresAt . '&maxnumber=' . $maxNumber . '&';
        $challenge = hash('sha256', $salt . $targetNumber);
        $signature = $this->computeSignature($salt, $challenge, $maxNumber);

        return [
            'algorithm' => self::ALGORITHM,
            'challenge' => $challenge,
            'maxnumber' => $maxNumber,
            'salt'      => $salt,
            'signature' => $signature,
        ];
    }

    /**
     * Verifies a client-submitted Proof-of-Work solution (base64 JSON string, raw JSON string, or decoded array)
     * and marks the challenge as consumed to prevent replay attacks.
     *
     * @param string|array<string, mixed> $solutionPayload
     * @param int|null                    $now Optional current Unix timestamp.
     * @return bool True if valid, unexpired, and not previously replayed.
     */
    public function verifySolution(string|array $solutionPayload, ?int $now = null): bool
    {
        $parsed = $this->normalizeSolutionPayload($solutionPayload);
        $currentTime = $now ?? time();
        $this->pruneConsumedChallenges($currentTime);

        if ($parsed === null || !$this->isChallengeEligible($parsed, $currentTime)) {
            return false;
        }

        if (!$this->isHashAndSignatureValid($parsed)) {
            return false;
        }

        return $this->consumeChallenge($parsed['challenge'], $parsed['expires_at'], $currentTime);
    }

    /**
     * @param array{
     *     algorithm: string,
     *     challenge: string,
     *     number: int,
     *     salt: string,
     *     signature: string,
     *     expires_at: int,
     *     max_number: int
     * } $parsed
     */
    private function isChallengeEligible(array $parsed, int $currentTime): bool
    {
        return $parsed['expires_at'] >= $currentTime
            && $parsed['number'] >= 0
            && $parsed['number'] <= $parsed['max_number']
            && !isset($this->consumedChallenges[$parsed['challenge']]);
    }

    /**
     * @param array{
     *     algorithm: string,
     *     challenge: string,
     *     number: int,
     *     salt: string,
     *     signature: string,
     *     expires_at: int,
     *     max_number: int
     * } $parsed
     */
    private function isHashAndSignatureValid(array $parsed): bool
    {
        $expectedChallenge = hash('sha256', $parsed['salt'] . $parsed['number']);
        $expectedSignature = $this->computeSignature(
            $parsed['salt'],
            $parsed['challenge'],
            $parsed['max_number']
        );

        return hash_equals($parsed['challenge'], $expectedChallenge)
            && hash_equals($parsed['signature'], $expectedSignature);
    }

    private function computeSignature(string $salt, string $challenge, int $maxNumber): string
    {
        return hash_hmac('sha256', $salt . ':' . $challenge . ':' . $maxNumber, $this->secretKey);
    }

    private function consumeChallenge(string $challenge, int $expiresAt, int $currentTime): bool
    {
        $remainingTtl = max(1, $expiresAt - $currentTime);
        if (
            $this->nonceCache !== null
            && !$this->nonceCache->recordNonce('pow_' . $challenge, $remainingTtl)
        ) {
            return false;
        }

        if (count($this->consumedChallenges) >= self::MAX_CONSUMED_ENTRIES) {
            $this->consumedChallenges = array_slice(
                $this->consumedChallenges,
                -(self::MAX_CONSUMED_ENTRIES - 1),
                null,
                true
            );
        }

        $this->consumedChallenges[$challenge] = $expiresAt;
        return true;
    }

    private function pruneConsumedChallenges(int $currentTime): void
    {
        foreach ($this->consumedChallenges as $hash => $expiresAt) {
            if ($expiresAt < $currentTime) {
                unset($this->consumedChallenges[$hash]);
            }
        }
    }

    /**
     * @param string|array<string, mixed> $payload
     * @return array{
     *     algorithm: string,
     *     challenge: string,
     *     number: int,
     *     salt: string,
     *     signature: string,
     *     expires_at: int,
     *     max_number: int
     * }|null
     */
    private function normalizeSolutionPayload(string|array $payload): ?array
    {
        $data = is_array($payload) ? $payload : $this->decodeStringPayload($payload);
        if (!is_array($data)) {
            return null;
        }

        $algo = strtoupper(trim((string) ($data['algorithm'] ?? '')));
        $challenge = strtolower(trim((string) ($data['challenge'] ?? '')));
        $salt = trim((string) ($data['salt'] ?? ''));
        $signature = strtolower(trim((string) ($data['signature'] ?? '')));
        $number = $this->parseStrictNonNegativeInt($data['number'] ?? null);
        $saltMeta = $this->parseDelimitedSaltMetadata($salt);

        if (
            $algo !== self::ALGORITHM
            || preg_match('/^[a-f0-9]{64}$/', $challenge) !== 1
            || preg_match('/^[a-f0-9]{64}$/', $signature) !== 1
            || $number === null
            || $saltMeta === null
        ) {
            return null;
        }

        return [
            'algorithm'  => $algo,
            'challenge'  => $challenge,
            'number'     => $number,
            'salt'       => $salt,
            'signature'  => $signature,
            'expires_at' => $saltMeta['expires_at'],
            'max_number' => $saltMeta['max_number'],
        ];
    }

    private function parseStrictNonNegativeInt(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw >= 0 ? $raw : null;
        }

        if (is_string($raw) && $raw !== '' && strlen($raw) <= 12 && ctype_digit($raw)) {
            return (int) $raw;
        }

        return null;
    }

    /** @return array{expires_at: int, max_number: int}|null */
    private function parseDelimitedSaltMetadata(string $salt): ?array
    {
        if (preg_match('/^[a-f0-9]{24}\?expires=(\d{1,12})&maxnumber=(\d{1,12})&$/', $salt, $m) !== 1) {
            return null;
        }

        return [
            'expires_at' => (int) $m[1],
            'max_number' => (int) $m[2],
        ];
    }

    /** @return array<string, mixed>|null */
    private function decodeStringPayload(string $raw): ?array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $jsonCandidate = $trimmed;
        if (!str_starts_with($trimmed, '{')) {
            $decodedBytes = base64_decode($trimmed, true);
            $jsonCandidate = is_string($decodedBytes) ? $decodedBytes : '';
        }

        if ($jsonCandidate === '' || !str_starts_with($jsonCandidate, '{')) {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($jsonCandidate, true);
        return is_array($decoded) ? $decoded : null;
    }
}
