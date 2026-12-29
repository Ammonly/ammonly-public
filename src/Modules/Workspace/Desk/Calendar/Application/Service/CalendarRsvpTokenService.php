<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Shared\Utils\JsonArrayHelper;
use Yiisoft\Json\Json;
use Yiisoft\Strings\StringHelper;

/**
 * Generates and validates cryptographic HMAC-SHA256 signed RSVP tokens for calendar invitations.
 *
 * Allows invitees to securely register RSVP decisions directly from email client links without
 * requiring account credentials, while strictly protecting against replay and forgery.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Application\Service
 */
final readonly class CalendarRsvpTokenService
{
    public const int DEFAULT_TTL_SECONDS = 2592000;

    public function __construct(
        private string $secretKey = '',
        private int $ttlSeconds = self::DEFAULT_TTL_SECONDS
    ) {
    }

    /**
     * Generates a signed, URL-safe RSVP token for a calendar event attendee.
     *
     * @param int    $calendarId    Event ID in database.
     * @param string $attendeeEmail Attendee email address.
     * @param int|null $customTtl   Optional custom TTL in seconds.
     * @return string URL-safe signed token string.
     */
    public function generateToken(int $calendarId, string $attendeeEmail, ?int $customTtl = null): string
    {
        $ttl = $customTtl !== null ? $customTtl : $this->ttlSeconds;
        $expiresAt = time() + $ttl;

        $payload = [
            'cid' => $calendarId,
            'eml' => strtolower(trim($attendeeEmail)),
            'exp' => $expiresAt,
        ];

        $encodedPayload = rtrim(StringHelper::base64UrlEncode(Json::encode($payload)), '=');
        $signature = hash_hmac('sha256', $encodedPayload, $this->resolveSecretKey(), true);
        $encodedSignature = rtrim(StringHelper::base64UrlEncode($signature), '=');

        return $encodedPayload . '.' . $encodedSignature;
    }

    /**
     * Validates a signed RSVP token and returns the verified payload data.
     *
     * @param string $token Signed token string.
     * @return array{calendar_id: int, attendee_email: string}|null Verified payload or null if invalid/expired.
     */
    public function verifyToken(string $token): ?array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$encodedPayload, $encodedSignature] = $parts;
        $expectedSignature = hash_hmac('sha256', $encodedPayload, $this->resolveSecretKey(), true);
        $actualSignature = StringHelper::base64UrlDecode($encodedSignature);

        if (!hash_equals($expectedSignature, $actualSignature)) {
            return null;
        }

        return $this->parseVerifiedPayload($encodedPayload);
    }

    /**
     * @return array{calendar_id: int, attendee_email: string}|null
     */
    private function parseVerifiedPayload(string $encodedPayload): ?array
    {
        $rawJson = StringHelper::base64UrlDecode($encodedPayload);
        $data = JsonArrayHelper::decode($rawJson);
        if ($data === []) {
            return null;
        }

        $cid = (int) ($data['cid'] ?? 0);
        $eml = (string) ($data['eml'] ?? '');
        $exp = (int) ($data['exp'] ?? 0);

        if ($cid <= 0 || $eml === '' || $exp < time()) {
            return null;
        }

        return [
            'calendar_id'    => $cid,
            'attendee_email' => $eml,
        ];
    }

    private function resolveSecretKey(): string
    {
        return AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: 'ammonly-calendar-rsvp-token-v1',
            dedicatedEnvKeys: ['AMMONLY_CALENDAR_RSVP_KEY'],
            explicitKey: $this->secretKey,
            missingErrorMessage:
                'Calendar RSVP token key is not configured and config/settings/security.php is missing.',
            fallbackMasterKeys: ['GATEKEEPER_SECRET']
        );
    }
}
