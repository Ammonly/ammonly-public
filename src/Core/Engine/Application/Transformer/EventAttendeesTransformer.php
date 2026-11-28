<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Event Attendees UiType Transformer.
 *
 * Handles UiType: event_attendees.
 * Validates attendee emails, strips control characters, caps attendee count,
 * and serializes attendees structure into standard JSON.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class EventAttendeesTransformer implements UiTypeTransformerInterface
{
    public const int MAX_ATTENDEES = 200;

    private const int MAX_NAME_LENGTH = 255;
    private const int MAX_EMAIL_LENGTH = 254;
    private const string CONTROL_CHARS_PATTERN = '/[\x00-\x1f\x7f]/';

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'event_attendees';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        $normalized = self::parseAttendees($rawValue);
        $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE);

        return $encoded !== false ? $encoded : '{"attendees":[],"permissions":{}}';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): ?string
    {
        if ($inputValue === null || $inputValue === '' || $inputValue === '{}' || $inputValue === '[]') {
            return null;
        }

        $normalized = self::parseAttendees($inputValue);
        if ($normalized['attendees'] === []) {
            return null;
        }

        $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE);

        return $encoded !== false ? $encoded : null;
    }

    /**
     * Parses and normalizes attendees structure.
     *
     * @param mixed $raw Raw input value (JSON string or array).
     * @return array{
     *     attendees: list<array{contact_id: int, name: string, email: string}>,
     *     permissions: array<string, bool>
     * }
     */
    public static function parseAttendees(mixed $raw): array
    {
        $data = self::decodePayload($raw);
        if ($data === null) {
            return [
                'attendees'   => [],
                'permissions' => [
                    'modify_event'   => false,
                    'invite_others'  => true,
                    'see_guest_list' => true,
                ],
            ];
        }

        return [
            'attendees'   => self::parseAttendeesList($data),
            'permissions' => self::parsePermissions($data),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function decodePayload(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '' && $raw !== '{}' && $raw !== '[]') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array{contact_id: int, name: string, email: string}>
     */
    private static function parseAttendeesList(array $data): array
    {
        $rawAttendees = isset($data['attendees']) && is_array($data['attendees']) ? $data['attendees'] : [];
        $list = [];

        foreach ($rawAttendees as $att) {
            if (count($list) >= self::MAX_ATTENDEES) {
                break;
            }
            if (!is_array($att)) {
                continue;
            }
            $normalized = self::normalizeAttendee($att);
            if ($normalized !== null) {
                $list[] = $normalized;
            }
        }

        return $list;
    }

    /**
     * @param array<mixed, mixed> $att
     * @return array{contact_id: int, name: string, email: string}|null
     */
    private static function normalizeAttendee(array $att): ?array
    {
        $contactId = max(0, (int) ($att['contact_id'] ?? 0));
        $rawName = isset($att['name']) && is_scalar($att['name']) ? (string) $att['name'] : '';
        $cleanName = trim((string) preg_replace(self::CONTROL_CHARS_PATTERN, '', $rawName));
        $name = mb_substr($cleanName, 0, self::MAX_NAME_LENGTH);

        $rawEmail = isset($att['email']) && is_scalar($att['email']) ? trim((string) $att['email']) : '';
        if ($rawEmail !== '' && !self::isValidEmail($rawEmail)) {
            return null;
        }

        if ($contactId === 0 && $rawEmail === '' && $name === '') {
            return null;
        }

        return [
            'contact_id' => $contactId,
            'name'       => $name,
            'email'      => $rawEmail,
        ];
    }

    private static function isValidEmail(string $email): bool
    {
        return strlen($email) <= self::MAX_EMAIL_LENGTH
            && preg_match(self::CONTROL_CHARS_PATTERN, $email) !== 1
            && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{modify_event: bool, invite_others: bool, see_guest_list: bool}
     */
    private static function parsePermissions(array $data): array
    {
        $rawPerms = isset($data['permissions']) && is_array($data['permissions']) ? $data['permissions'] : [];

        return [
            'modify_event'   => (bool) ($rawPerms['modify_event'] ?? false),
            'invite_others'  => (bool) ($rawPerms['invite_others'] ?? true),
            'see_guest_list' => (bool) ($rawPerms['see_guest_list'] ?? true),
        ];
    }
}
