<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Domain Entity representing a user's paired browser extension instance.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Domain\Model
 */
final readonly class BrowserExtensionPairing
{
    public function __construct(
        public int $id,
        public int $userId,
        public string $pairingId,
        public string $deviceLabel,
        public string $keyHint,
        public string $encryptedHmacKey,
        public ?string $lastHandshakeAt = null,
        public int $importedContactsCount = 0,
        public int $specialAccess = 1,
        public ?string $createdAt = null,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->specialAccess === 1 && $this->userId > 0 && $this->pairingId !== '';
    }

    /**
     * Builds the AEAD Additional Authenticated Data (AAD) binding user and pairing identity.
     */
    public function buildEncryptionAad(): string
    {
        return self::formatAad($this->userId, $this->pairingId);
    }

    public static function formatAad(int $userId, string $pairingId): string
    {
        return sprintf('bext:%d:%s', $userId, $pairingId);
    }

    /**
     * Projects safe non-secret metadata for profile management UI.
     *
     * @return array{
     *     id: int,
     *     pairing_id: string,
     *     device_label: string,
     *     key_hint: string,
     *     last_handshake_at: ?string,
     *     imported_contacts_count: int,
     *     created_at: ?string
     * }
     */
    public function toPublicArray(): array
    {
        return [
            'id'                      => $this->id,
            'pairing_id'              => $this->pairingId,
            'device_label'            => $this->deviceLabel,
            'key_hint'                => $this->keyHint,
            'last_handshake_at'       => $this->lastHandshakeAt,
            'imported_contacts_count' => $this->importedContactsCount,
            'created_at'              => $this->createdAt,
        ];
    }
}
