<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');


/**
 * Generates and persists modern vector SVG avatars for system users.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class UserDefaultAvatarGenerator
{
    /** @var int Total number of preset character avatars in public/assets/images/avatars/ */
    private const int AVATAR_PRESETS_COUNT = 12;

    /** @var list<string> User module machine names subject to automatic avatar generation */
    private const array USER_MODULES = [
        'user',
        'users',
        'system_users',
    ];

    /**
     * @param string $publicPath Root public filesystem directory.
     */
    public function __construct(
        private string $publicPath = ''
    ) {
    }

    /**
     * Retrieves configured public filesystem root directory.
     *
     * @return string
     */
    public function getPublicPath(): string
    {
        return $this->publicPath;
    }

    /**
     * Resolves a distinct, professional vector character avatar for a user.
     *
     * @param string      $username User login or email.
     * @param string|null $fullName Optional full name for seed refinement.
     * @return string Relative avatar URL (e.g. /assets/images/avatars/avatar-1.svg).
     */
    public function generateForUser(string $username, ?string $fullName = null): string
    {
        $canonical = strtolower(trim($username));
        $presetIndex = match ($canonical) {
            'admin', 'administrator' => 1,
            'agent'                  => 2,
            'user'                   => 3,
            default                  => (abs(crc32($canonical . (string) $fullName)) % self::AVATAR_PRESETS_COUNT) + 1,
        };

        return sprintf('/assets/images/avatars/avatar-%d.svg', $presetIndex);
    }

    /**
     * Ensures that user record has a graphical avatar_url assigned during creation or update.
     *
     * @param string               $moduleName Active module name.
     * @param array<string, mixed> $data       Record payload (by reference).
     * @param array<string, mixed> $snapshot   Optional previous record snapshot.
     */
    public function ensureUserAvatar(string $moduleName, array &$data, array $snapshot = []): void
    {
        if (!in_array(strtolower($moduleName), self::USER_MODULES, true)) {
            return;
        }

        $currentAvatar = (string) ($data['avatar_url'] ?? $snapshot['avatar_url'] ?? '');
        if (trim($currentAvatar) !== '' && !str_contains($currentAvatar, '/storage/avatars/avatar_')) {
            return;
        }

        $username = (string) ($data['username'] ?? $snapshot['username'] ?? $data['email'] ?? 'User');
        $firstName = (string) ($data['first_name'] ?? $snapshot['first_name'] ?? '');
        $lastName = (string) ($data['last_name'] ?? $snapshot['last_name'] ?? '');
        $fullName = trim($firstName . ' ' . $lastName);

        $data['avatar_url'] = $this->generateForUser($username, $fullName !== '' ? $fullName : null);
    }

    /**
     * Extracts 1-2 uppercase characters from name or username for charts and badge fallbacks.
     *
     * @param string      $username User handle.
     * @param string|null $fullName Full name.
     * @return string 1-2 characters uppercase initials.
     */
    public function extractInitials(string $username, ?string $fullName = null): string
    {
        if ($fullName !== null && trim($fullName) !== '') {
            $parts = preg_split('/\s+/u', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($parts !== []) {
                return $this->extractInitialsFromParts($parts);
            }
        }

        $clean = trim($username);
        return $clean === '' ? 'US' : mb_strtoupper(mb_substr($clean, 0, 2, 'UTF-8'), 'UTF-8');
    }

    /**
     * @param list<string> $parts
     */
    private function extractInitialsFromParts(array $parts): string
    {
        if (count($parts) >= 2) {
            return mb_strtoupper(
                mb_substr($parts[0], 0, 1, 'UTF-8') . mb_substr($parts[1], 0, 1, 'UTF-8'),
                'UTF-8'
            );
        }

        return mb_strtoupper(mb_substr($parts[0], 0, 2, 'UTF-8'), 'UTF-8');
    }
}
