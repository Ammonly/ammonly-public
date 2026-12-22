<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Security\Password\PasswordTimingEqualizer;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Service\HelpdeskSessionRevokerInterface;
use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;
use Transliterator;

/**
 * Helpdesk User Provisioning Service.
 *
 * Coordinates CRM Contact link to Helpdesk User accounts strictly via REST API:
 * 1. Enforces global email address uniqueness before persisting contact helpdesk grant.
 * 2. Automates account creation, company affiliation, role allowlist assignment, and suspension + session revocation.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class HelpdeskUserProvisioningService
{
    private const array ALLOWED_PORTAL_ROLES = ['customer', 'company_manager'];
    private const string HTTP_ERROR_PREFIX = 'HTTP ';

    private const array LATIN_TRANSLITERATION_MAP = [
        "\u{0105}" => 'a', "\u{0107}" => 'c', "\u{0119}" => 'e', "\u{0142}" => 'l',
        "\u{0144}" => 'n', "\u{00f3}" => 'o', "\u{015b}" => 's', "\u{017a}" => 'z',
        "\u{017c}" => 'z', "\u{0104}" => 'a', "\u{0106}" => 'c', "\u{0118}" => 'e',
        "\u{0141}" => 'l', "\u{0143}" => 'n', "\u{00d3}" => 'o', "\u{015a}" => 's',
        "\u{0179}" => 'z', "\u{017b}" => 'z',
        "\u{00e4}" => 'ae', "\u{00f6}" => 'oe', "\u{00fc}" => 'ue', "\u{00df}" => 'ss',
        "\u{00c4}" => 'ae', "\u{00d6}" => 'oe', "\u{00dc}" => 'ue',
    ];

    public function __construct(
        private TierRestApiClientInterface $helpdeskApiClient,
        private SyncIdentityMapRepositoryInterface $identityMap,
        private ?SyncEligibilityGuard $eligibilityGuard = null,
        private ?HelpdeskSessionRevokerInterface $sessionRevoker = null,
    ) {
    }

    /**
     * Verifies that the email address is not already claimed by another user in Helpdesk.
     *
     * @param string   $email                  Email address to test.
     * @param int|null $expectedHelpdeskUserId Expected current user ID when updating.
     * @throws ValidationException If email is already registered or Helpdesk lookup fails.
     */
    public function validateEmailUniqueness(string $email, ?int $expectedHelpdeskUserId = null): void
    {
        $email = trim(strtolower($email));
        if ($email === '') {
            return;
        }

        $res = $this->helpdeskApiClient->get('/api/v1/engine/users', ['email' => $email]);
        if (!$res->isSuccess()) {
            throw new ValidationException([
                'email' => sprintf(
                    'Unable to verify Helpdesk email uniqueness: %s',
                    $res->errorMessage ?? (self::HTTP_ERROR_PREFIX . $res->statusCode)
                ),
            ]);
        }

        $records = $res->data['records'] ?? $res->data['data'] ?? [];
        if (!is_array($records)) {
            return;
        }

        foreach ($records as $row) {
            $existingId = (int) ($row['id'] ?? 0);
            $existingEmail = strtolower((string) ($row['email'] ?? ''));
            $isMismatch = $expectedHelpdeskUserId === null || $existingId !== $expectedHelpdeskUserId;
            if ($existingEmail === $email && $isMismatch) {
                throw new ValidationException([
                    'email' => sprintf('Email address "%s" is already registered in the Helpdesk Portal.', $email),
                ]);
            }
        }
    }

    /**
     * Provisions or synchronizes Helpdesk User account linked to CRM contact via REST API.
     *
     * @param array<string, mixed> $contactData
     * @param int|null             $crmCompanyId
     * @return int|null Assigned Helpdesk User ID.
     */
    public function syncContactAccount(array $contactData, ?int $crmCompanyId = null): ?int
    {
        $hasAccess = !empty($contactData['has_helpdesk_access']);
        $existingUserId = isset($contactData['helpdesk_user_id']) && is_numeric($contactData['helpdesk_user_id'])
            ? (int) $contactData['helpdesk_user_id']
            : null;
        $email = trim((string) ($contactData['email'] ?? ''));

        if (!$hasAccess) {
            if ($existingUserId !== null && $existingUserId > 0) {
                $this->suspendHelpdeskUser($existingUserId);
            }

            return $existingUserId;
        }

        $portalRole = $this->resolvePortalRole($contactData);
        $this->validateEmailUniqueness($email, $existingUserId);

        if (
            $crmCompanyId !== null
            && $crmCompanyId > 0
            && $this->eligibilityGuard !== null
            && !$this->eligibilityGuard->isCompanyHelpdeskEnabled($crmCompanyId)
        ) {
            throw new ValidationException([
                'has_helpdesk_access' => 'Cannot grant Helpdesk access: Company portal access is disabled.',
            ]);
        }

        $targetCompanyId = ($crmCompanyId !== null && $crmCompanyId > 0)
            ? $this->identityMap->resolveTargetId('crm', 'companies', $crmCompanyId, 'helpdesk', 'companies')
            : null;

        $userData = [
            'username'   => $this->buildUsername($contactData, $email),
            'first_name' => (string) ($contactData['first_name'] ?? ''),
            'last_name'  => (string) ($contactData['last_name'] ?? ''),
            'email'      => $email,
            'phone'      => (string) ($contactData['phone'] ?? ''),
            'company_id' => $targetCompanyId,
            'contact_id' => (int) ($contactData['id'] ?? 0),
            'role'       => $portalRole,
            'status'     => 'active',
        ];

        if ($existingUserId !== null && $existingUserId > 0) {
            $res = $this->helpdeskApiClient->put('/api/v1/engine/users/' . $existingUserId, $userData);
            if (!$res->isSuccess()) {
                throw new ValidationException([
                    'user' => sprintf(
                        'Failed to update Helpdesk user: %s',
                        $res->errorMessage ?? (self::HTTP_ERROR_PREFIX . $res->statusCode)
                    ),
                ]);
            }

            return $existingUserId;
        }

        return $this->createHelpdeskUser($contactData, $userData);
    }

    private function suspendHelpdeskUser(int $existingUserId): void
    {
        $res = $this->helpdeskApiClient->put('/api/v1/engine/users/' . $existingUserId, [
            'status'          => 'inactive',
            'special_access'  => 0,
            'revoke_sessions' => true,
        ]);
        if (!$res->isSuccess()) {
            throw new ValidationException([
                'user' => sprintf(
                    'Failed to suspend Helpdesk user: %s',
                    $res->errorMessage ?? (self::HTTP_ERROR_PREFIX . $res->statusCode)
                ),
            ]);
        }

        $this->sessionRevoker?->revokeHelpdeskUserSessions($existingUserId);
    }

    /** @param array<string, mixed> $contactData */
    private function resolvePortalRole(array $contactData): string
    {
        $rawRole = trim(strtolower((string) ($contactData['helpdesk_role'] ?? '')));
        if ($rawRole === '') {
            return 'customer';
        }
        if (!in_array($rawRole, self::ALLOWED_PORTAL_ROLES, true)) {
            throw new ValidationException([
                'helpdesk_role' => sprintf('Disallowed Helpdesk portal role "%s".', $rawRole),
            ]);
        }

        return $rawRole;
    }

    /**
     * Provisions new Helpdesk user via REST API and records identity mapping.
     *
     * @param array<string, mixed> $contactData
     * @param array<string, mixed> $userData
     * @return int|null
     */
    private function createHelpdeskUser(array $contactData, array $userData): ?int
    {
        $userData['password_hash'] = PasswordTimingEqualizer::hashRandomUnusable();
        $userData['activation_token'] = bin2hex(random_bytes(24));
        $userData['activation_token_expires_at'] = date('Y-m-d H:i:s', time() + 172800);
        $res = $this->helpdeskApiClient->post('/api/v1/engine/users', $userData);

        if (!$res->isSuccess()) {
            throw new ValidationException([
                'user' => sprintf('Failed to provision Helpdesk user: %s', $res->errorMessage ?? 'API error'),
            ]);
        }

        $targetUserId = $res->extractRecordId();
        if ($targetUserId !== null && !empty($contactData['id'])) {
            $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                profileId: null,
                sourceTier: 'crm',
                sourceModule: 'contacts',
                sourceRecordId: (int) $contactData['id'],
                targetTier: 'helpdesk',
                targetModule: 'users',
                targetRecordId: $targetUserId
            ));
        }

        return $targetUserId;
    }

    /** @param array<string, mixed> $contactData */
    private function buildUsername(array $contactData, string $email): string
    {
        $fn = $this->transliterateToAscii(trim((string) ($contactData['first_name'] ?? '')));
        $ln = $this->transliterateToAscii(trim((string) ($contactData['last_name'] ?? '')));
        if ($fn !== '' && $ln !== '') {
            $fromName = $this->sanitizeUsernameSlug(mb_substr($fn, 0, 1, 'UTF-8') . $ln);
            if ($fromName !== '') {
                return substr($fromName, 0, 64);
            }
        }

        if ($email !== '') {
            $localPart = explode('@', $email)[0];
            $fromEmail = $this->sanitizeUsernameSlug($this->transliterateToAscii($localPart));
            if ($fromEmail !== '') {
                return substr($fromEmail, 0, 64);
            }
        }

        return 'customer_' . bin2hex(random_bytes(4));
    }

    private function transliterateToAscii(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $mapped = strtr($value, self::LATIN_TRANSLITERATION_MAP);
        if (class_exists(Transliterator::class)) {
            $transliterator = Transliterator::create('Any-Latin; Latin-ASCII');
            if ($transliterator !== null) {
                $converted = $transliterator->transliterate($mapped);
                if (is_string($converted)) {
                    $mapped = $converted;
                }
            }
        }

        return mb_strtolower($mapped, 'UTF-8');
    }

    private function sanitizeUsernameSlug(string $value): string
    {
        $clean = (string) preg_replace('/[^a-z0-9_.-]/', '', $value);

        return trim($clean, '.-');
    }
}
