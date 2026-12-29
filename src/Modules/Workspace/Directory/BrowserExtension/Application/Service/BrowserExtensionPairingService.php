<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Directory\BrowserExtension\Application\DTO\BrowserExtensionHandshakeRequestDto;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Model\BrowserExtensionPairing;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Model\GeneratedPairingCredentials;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Repository\BrowserExtensionPairingRepositoryInterface;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Service\BrowserExtensionCryptoService;
use InvalidArgumentException;

/**
 * Application service encapsulating Browser Extension pairing persistence, BOLA ownership checks,
 * HMAC server-hello offers, handshake proof verification, and signed purge token issuance.
 */
final readonly class BrowserExtensionPairingService
{
    public const int MAX_PAIRINGS_PER_USER = BrowserExtensionPairingRepositoryInterface::MAX_PAIRINGS_PER_USER;

    private BrowserExtensionCryptoService $crypto;

    public function __construct(
        private BrowserExtensionPairingRepositoryInterface $pairingRepository,
        ?BrowserExtensionCryptoService $crypto = null,
    ) {
        $this->crypto = $crypto ?? new BrowserExtensionCryptoService();
    }

    public static function fromSource(object $source, ?BrowserExtensionCryptoService $crypto = null): self
    {
        if ($source instanceof self) {
            return $source;
        }
        if ($source instanceof BrowserExtensionPairingRepositoryInterface) {
            return new self($source, $crypto);
        }

        throw new InvalidArgumentException('Unsupported browser extension pairing source.');
    }

    /**
     * @return array{
     *     pairings: list<array<string, mixed>>,
     *     offers: list<array{pairing_id: string, server_nonce: string, issued_at: int, server_hello_mac: string}>
     * }
     */
    public function buildUserPairingStatus(
        int $userId,
        string $crmOrigin,
        BrowserExtensionSessionStateService $sessionState,
    ): array {
        $pairings = $this->pairingRepository->listActiveByUser($userId);
        $nonceTuple = $pairings !== [] ? $sessionState->issueHandshakeNonce($userId, $crmOrigin) : null;
        $publicItems = [];
        $offers = [];

        foreach ($pairings as $pairing) {
            $publicItems[] = $pairing->toPublicArray();
            if ($nonceTuple !== null) {
                $hmacKeyHex = $this->pairingRepository->decryptHmacKeyHex($pairing);
                $offers[] = [
                    'pairing_id'       => $pairing->pairingId,
                    'server_nonce'     => $nonceTuple['server_nonce'],
                    'issued_at'        => $nonceTuple['issued_at'],
                    'server_hello_mac' => $this->crypto->signServerHello(
                        $hmacKeyHex,
                        $pairing->pairingId,
                        $crmOrigin,
                        $nonceTuple['server_nonce'],
                        $nonceTuple['issued_at']
                    ),
                ];
            }
        }

        return ['pairings' => $publicItems, 'offers' => $offers];
    }

    /** @return array{0: BrowserExtensionPairing, 1: GeneratedPairingCredentials} */
    public function issueAndPersistPairing(int $userId, string $label): array
    {
        $creds = $this->crypto->generateCredentials();
        $saved = $this->pairingRepository->createPairing(
            $userId,
            $creds->pairingId,
            $label,
            $creds->keyHint,
            $creds->derivedHmacKeyHex
        );

        return [$saved, $creds];
    }

    public function hasActivePairing(int $userId, string $pairingId): bool
    {
        return $this->pairingRepository->findActiveByUserAndPairingId($userId, $pairingId) !== null;
    }

    public function findActivePairing(int $userId, string $pairingId): ?BrowserExtensionPairing
    {
        return $this->pairingRepository->findActiveByUserAndPairingId($userId, $pairingId);
    }

    public function revokePairing(int $id, int $userId): bool
    {
        return $this->pairingRepository->revokeByIdAndUser($id, $userId);
    }

    public function verifyHandshakeAndTouch(
        int $userId,
        BrowserExtensionPairing $pairing,
        string $crmOrigin,
        BrowserExtensionHandshakeRequestDto $dto,
    ): bool {
        $valid = $this->crypto->verifyClientProof(
            $this->pairingRepository->decryptHmacKeyHex($pairing),
            $pairing->pairingId,
            $crmOrigin,
            $dto->server_nonce,
            $dto->ext_nonce,
            $dto->batch_sha256,
            $dto->client_proof_mac
        );
        if (!$valid) {
            return false;
        }

        $this->pairingRepository->recordActivity($userId, $pairing->pairingId, 0);

        return true;
    }

    /**
     * @param list<string> $clientItemIds
     * @return array<string, int|list<string>|string>
     */
    public function createSignedPurgeTokenForPairing(
        BrowserExtensionPairing $pairing,
        string $crmOrigin,
        string $mode,
        array $clientItemIds,
    ): array {
        return $this->crypto->createSignedPurgeToken(
            $this->pairingRepository->decryptHmacKeyHex($pairing),
            $pairing->pairingId,
            $crmOrigin,
            $mode,
            $clientItemIds
        );
    }

    public function recordImportedCount(int $userId, BrowserExtensionPairing $pairing, int $importedCount): void
    {
        $this->pairingRepository->recordActivity($userId, $pairing->pairingId, $importedCount);
    }
}
