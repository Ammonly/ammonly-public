<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Directory\BrowserExtension\Domain\Exception\BrowserExtensionException;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Model\GeneratedPairingCredentials;

/**
 * Pure domain cryptographic service for OWASP ASVS 5.0.0 V11 browser extension key separation,
 * mutual challenge-response HMAC-SHA256 verification, and signed client-storage purge tokens.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Domain\Service
 */
final readonly class BrowserExtensionCryptoService
{
    public const string HKDF_HANDSHAKE_INFO = 'ammonly-bext-v1-handshake-hmac';
    public const string HKDF_STORAGE_INFO = 'ammonly-bext-v1-storage-aes256gcm';
    private const string KEY_PREFIX = 'AMMX';

    /**
     * Generates a fresh 192-bit CSPRNG pairing key (`AMMX-XXXXXXXX-...`) and derives its `K_mac` subkey.
     */
    public function generateCredentials(): GeneratedPairingCredentials
    {
        $pairingId = 'bext_' . bin2hex(random_bytes(12));
        $hexEntropy = strtoupper(bin2hex(random_bytes(24)));
        $groups = str_split($hexEntropy, 8);
        $rawKey = self::KEY_PREFIX . '-' . implode('-', $groups);
        $keyHint = substr($rawKey, 0, 9) . '...' . substr($rawKey, -4);
        $derivedMacHex = $this->deriveHandshakeKeyHex($rawKey, $pairingId);

        return new GeneratedPairingCredentials(
            pairingId: $pairingId,
            rawPairingKey: $rawKey,
            keyHint: $keyHint,
            derivedHmacKeyHex: $derivedMacHex,
        );
    }

    /**
     * Derives the 256-bit `K_mac` subkey (`HKDF-SHA256`, RFC 5869) from the master pairing key and `pairing_id` salt.
     */
    public function deriveHandshakeKeyHex(string $rawPairingKey, string $pairingId): string
    {
        $normalizedKey = strtoupper(trim($rawPairingKey));
        $cleanPairingId = trim($pairingId);
        if ($normalizedKey === '' || $cleanPairingId === '') {
            throw BrowserExtensionException::invalidPairingKey();
        }

        $derivedBytes = hash_hkdf('sha256', $normalizedKey, 32, self::HKDF_HANDSHAKE_INFO, $cleanPairingId);

        return bin2hex($derivedBytes);
    }

    /**
     * Computes `server_hello_mac` proving to the browser extension that the active CRM session owns `K_mac`.
     */
    public function signServerHello(
        string $derivedHmacKeyHex,
        string $pairingId,
        string $crmOrigin,
        string $serverNonce,
        int $issuedAt,
    ): string {
        $keyBytes = $this->decodeHexKey($derivedHmacKeyHex);
        $canonical = sprintf('SRV_HELLO|v1|%s|%s|%s|%d', $pairingId, $crmOrigin, $serverNonce, $issuedAt);

        return hash_hmac('sha256', $canonical, $keyBytes);
    }

    /**
     * Verifies `client_proof_mac` returned by the extension over the server nonce, extension nonce, and batch SHA-256.
     */
    public function verifyClientProof(
        string $derivedHmacKeyHex,
        string $pairingId,
        string $crmOrigin,
        string $serverNonce,
        string $extNonce,
        string $batchSha256,
        string $providedMacHex,
    ): bool {
        if (!$this->isHexDigest($batchSha256) || !$this->isHexDigest($providedMacHex) || trim($extNonce) === '') {
            return false;
        }
        $keyBytes = $this->decodeHexKey($derivedHmacKeyHex);
        $canonical = sprintf(
            'EXT_PROOF|v1|%s|%s|%s|%s|%s',
            $pairingId,
            $crmOrigin,
            $serverNonce,
            $extNonce,
            strtolower($batchSha256)
        );
        $expected = hash_hmac('sha256', $canonical, $keyBytes);

        return hash_equals($expected, strtolower($providedMacHex));
    }

    /**
     * Signs an authenticated `EXT_PURGE` command authorizing the extension to erase imported or all queued items.
     *
     * @param list<string> $clientItemIds
     * @return array{
     *     pairing_id: string,
     *     mode: string,
     *     client_item_ids: list<string>,
     *     ids_sha256: string,
     *     purge_nonce: string,
     *     issued_at: int,
     *     purge_mac: string
     * }
     */
    public function createSignedPurgeToken(
        string $derivedHmacKeyHex,
        string $pairingId,
        string $crmOrigin,
        string $mode,
        array $clientItemIds = [],
        ?int $issuedAt = null,
    ): array {
        $normalizedMode = $mode === 'all' ? 'all' : 'selected';
        $sortedIds = array_values(array_filter(
            array_map('trim', $clientItemIds),
            static fn(string $v): bool => $v !== ''
        ));
        sort($sortedIds, SORT_STRING);

        $idsCanonical = $normalizedMode === 'all' ? '*' : implode(',', $sortedIds);
        $idsSha256 = hash('sha256', $idsCanonical);
        $purgeNonce = bin2hex(random_bytes(16));
        $timestamp = $issuedAt ?? time();
        $keyBytes = $this->decodeHexKey($derivedHmacKeyHex);
        $canonical = sprintf(
            'EXT_PURGE|v1|%s|%s|%s|%s|%s|%d',
            $pairingId,
            $crmOrigin,
            $purgeNonce,
            $normalizedMode,
            $idsSha256,
            $timestamp
        );

        return [
            'pairing_id'      => $pairingId,
            'mode'            => $normalizedMode,
            'client_item_ids' => $normalizedMode === 'all' ? [] : $sortedIds,
            'ids_sha256'      => $idsSha256,
            'purge_nonce'     => $purgeNonce,
            'issued_at'       => $timestamp,
            'purge_mac'       => hash_hmac('sha256', $canonical, $keyBytes),
        ];
    }

    private function decodeHexKey(string $hex): string
    {
        if (!$this->isHexDigest($hex)) {
            throw BrowserExtensionException::invalidPairingKey();
        }
        $raw = hex2bin(strtolower($hex));
        if ($raw === false || strlen($raw) !== 32) {
            throw BrowserExtensionException::invalidPairingKey();
        }

        return $raw;
    }

    private function isHexDigest(string $value): bool
    {
        return preg_match('/^[a-fA-F\d]{64}$/', $value) === 1;
    }
}
