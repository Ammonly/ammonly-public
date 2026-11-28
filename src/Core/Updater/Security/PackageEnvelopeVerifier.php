<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Contract\PackageEnvelopeVerifierInterface;
use App\Core\Updater\Dto\KeyRingEntryDto;
use App\Core\Updater\Security\Algorithm\SignatureAlgorithmRegistry;

/**
 * Pre-extraction package envelope verifier for update ZIP archives.
 *
 * Computes stream hashes of update archives and verifies detached cryptographic signatures before archive extraction.
 *
 * @package App\Core\Updater\Security
 */
final class PackageEnvelopeVerifier implements PackageEnvelopeVerifierInterface
{
    /**
     * PackageEnvelopeVerifier constructor.
     *
     * @param SignatureAlgorithmRegistry|null $registry Algorithm registry.
     * @param string|null $simulatedNow Optional ISO 8601 UTC timestamp for deterministic key window evaluation.
     */
    public function __construct(
        private readonly ?SignatureAlgorithmRegistry $registry = null,
        private readonly ?string $simulatedNow = null,
    ) {
    }

    public function verifyEnvelope(
        string $zipFilePath,
        string $signatureFilePath,
        KeyRingInterface $keyRing,
        ?string $requiredKeyId = null,
    ): bool {
        $sigContent = $this->readReadableSignature($zipFilePath, $signatureFilePath);
        $parsedEnvelope = $sigContent !== null ? $this->parseEnvelopeContent($sigContent) : null;
        if ($parsedEnvelope === null) {
            return false;
        }

        return $this->verifyEnvelopeData(
            $zipFilePath,
            $parsedEnvelope['signature'],
            $requiredKeyId ?? $parsedEnvelope['key_id'],
            $keyRing,
            $parsedEnvelope['algorithm'],
            $parsedEnvelope['sha256']
        );
    }

    public function verifyEnvelopeData(
        string $zipFilePath,
        string $signatureBase64,
        string $keyId,
        KeyRingInterface $keyRing,
        ?string $algorithm = null,
        ?string $expectedSha256 = null,
    ): bool {
        $isReadableZip = !is_link($zipFilePath) && is_file($zipFilePath) && is_readable($zipFilePath);
        $keyEntry = $isReadableZip ? $keyRing->findKey($keyId) : null;
        $resolvedAlgo = $keyEntry !== null
            ? strtolower(trim($algorithm ?? $keyEntry->algorithm))
            : '';
        $isEligibleKey = $keyEntry !== null
            && !$keyEntry->isRevoked()
            && $keyEntry->isActive()
            && $keyEntry->role === KeyRingEntryDto::ROLE_RELEASE
            && $keyEntry->isTimeValid($this->simulatedNow)
            && $resolvedAlgo === strtolower(trim($keyEntry->algorithm));

        $handler = $isEligibleKey
            ? ($this->registry ?? new SignatureAlgorithmRegistry())->find($resolvedAlgo)
            : null;
        $actualSha256 = $handler !== null ? hash_file('sha256', $zipFilePath) : false;

        if (
            $keyEntry === null
            || $handler === null
            || $actualSha256 === false
            || ($expectedSha256 !== null && !hash_equals(strtolower($expectedSha256), strtolower($actualSha256)))
        ) {
            return false;
        }

        if ($handler->verify($actualSha256, $signatureBase64, $keyEntry->publicKey)) {
            return true;
        }

        $binaryDigest = hex2bin($actualSha256);

        return $binaryDigest !== false && $handler->verify($binaryDigest, $signatureBase64, $keyEntry->publicKey);
    }

    private function readReadableSignature(string $zipFilePath, string $signatureFilePath): ?string
    {
        if (
            is_link($zipFilePath)
            || !is_file($zipFilePath)
            || !is_readable($zipFilePath)
            || is_link($signatureFilePath)
            || !is_file($signatureFilePath)
            || !is_readable($signatureFilePath)
        ) {
            return null;
        }

        $sigContent = file_get_contents($signatureFilePath);
        $trimmed = $sigContent !== false ? trim($sigContent) : '';

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Parses mandatory JSON v2 envelope structure (key_id, algorithm, sha256, signature).
     *
     * @return array{key_id: string, algorithm: string, signature: string, sha256: string}|null
     */
    private function parseEnvelopeContent(string $content): ?array
    {
        if (!str_starts_with($content, '{')) {
            return null;
        }

        /** @var array<string, mixed>|null $data */
        $data = json_decode($content, true);
        $sha256 = is_array($data) && is_string($data['sha256'] ?? null) ? trim($data['sha256']) : '';
        if (
            !is_array($data)
            || !is_string($data['signature'] ?? null)
            || trim($data['signature']) === ''
            || !is_string($data['key_id'] ?? null)
            || trim($data['key_id']) === ''
            || preg_match('/^[a-fA-F0-9]{64}$/', $sha256) !== 1
        ) {
            return null;
        }

        return [
            'key_id' => trim($data['key_id']),
            'algorithm' => strtolower(trim((string) ($data['algorithm'] ?? 'ed25519'))),
            'signature' => trim($data['signature']),
            'sha256' => $sha256,
        ];
    }
}
