<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Shared Emails UiType Transformer (UIType 7009: shared_emails).
 *
 * Normalizes external person email sharing entries (`first_name`, `last_name`, `email`)
 * for cross-tier private record visibility and CBAC evaluation.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class SharedEmailsTransformer implements UiTypeTransformerInterface
{
    private const int MAX_EMAIL_LENGTH = 190;
    private const int MAX_NAME_LENGTH = 128;

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'shared_emails' || $uitypeName === '7009';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        $source = ($rawValue === null && $field->defaultValue !== null) ? $field->defaultValue : $rawValue;
        $entries = self::parseEntries($source);
        if ($entries === []) {
            return '';
        }

        $encoded = json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded !== false ? $encoded : '';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): ?string
    {
        $isEmpty = $field->fieldKey === ''
            || $inputValue === null
            || $inputValue === ''
            || $inputValue === '[]'
            || $inputValue === [];
        if ($isEmpty) {
            return null;
        }

        return $this->toDatabase($inputValue);
    }

    /**
     * Parses, sanitizes, and deduplicates shared email person entries by normalized lowercase email.
     *
     * @param mixed $raw Raw JSON string, array of entry maps, or comma/semicolon-separated strings.
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    public static function parseEntries(mixed $raw): array
    {
        $candidates = self::extractRawCandidates($raw);
        $byEmail = [];
        foreach ($candidates as $item) {
            $normalized = self::normalizeSingleCandidate($item);
            if ($normalized !== null && !isset($byEmail[$normalized['email']])) {
                $byEmail[$normalized['email']] = $normalized;
            }
        }

        return array_values($byEmail);
    }

    /**
     * Alias of `parseEntries()` returning normalized `{first_name, last_name, email}` maps.
     *
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    public static function normalizeEntries(mixed $raw): array
    {
        return self::parseEntries($raw);
    }

    /**
     * Encodes normalized shared email entries into a database JSON string (or null when empty).
     */
    public function toDatabase(mixed $inputValue): ?string
    {
        $entries = self::parseEntries($inputValue);
        if ($entries === []) {
            return null;
        }
        $encoded = json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded !== false ? $encoded : null;
    }

    /**
     * Extracts normalized lowercase emails from any raw shared_with representation.
     *
     * @param mixed $raw
     * @return list<string>
     */
    public static function extractEmails(mixed $raw): array
    {
        $emails = [];
        foreach (self::parseEntries($raw) as $entry) {
            $emails[] = $entry['email'];
        }

        return $emails;
    }

    /**
     * @param mixed $raw
     * @return list<mixed>
     */
    private static function extractRawCandidates(mixed $raw): array
    {
        if (is_array($raw)) {
            return isset($raw['email']) ? [$raw] : array_values($raw);
        }
        $trimmed = is_string($raw) ? trim($raw) : '';
        if ($trimmed === '' || $trimmed === '[]' || $trimmed === '{}') {
            return [];
        }

        $candidates = null;
        if (str_starts_with($trimmed, '[') || str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $candidates = isset($decoded['email']) ? [$decoded] : array_values($decoded);
            }
        }

        return $candidates ?? (preg_split('/[,;\r\n]+/', $trimmed) ?: []);
    }

    /**
     * @param mixed $item
     * @return array{first_name: string, last_name: string, email: string}|null
     */
    private static function normalizeSingleCandidate(mixed $item): ?array
    {
        if (is_array($item)) {
            $email = self::cleanEmail((string) ($item['email'] ?? ''));

            return $email !== ''
                ? [
                    'first_name' => self::cleanName((string) ($item['first_name'] ?? $item['firstName'] ?? '')),
                    'last_name'  => self::cleanName((string) ($item['last_name'] ?? $item['lastName'] ?? '')),
                    'email'      => $email,
                ]
                : null;
        }

        return is_scalar($item) ? self::parseStringToken((string) $item) : null;
    }

    /**
     * Parses scalar token such as `"Jane Doe <jane@example.com>"` or `"jane@example.com"`.
     *
     * @return array{first_name: string, last_name: string, email: string}|null
     */
    private static function parseStringToken(string $token): ?array
    {
        $trimmed = trim($token);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^(.*?)<([^>]+)>$/', $trimmed, $matches) === 1) {
            $email = self::cleanEmail($matches[2]);
            [$firstName, $lastName] = self::splitFullName($matches[1]);

            return $email !== ''
                ? ['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email]
                : null;
        }

        $email = self::cleanEmail($trimmed);

        return $email !== ''
            ? ['first_name' => '', 'last_name' => '', 'email' => $email]
            : null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function splitFullName(string $rawName): array
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', strip_tags(trim($rawName, " \t\n\r\0\x0B\"'"))));
        if ($clean === '') {
            return ['', ''];
        }

        $parts = explode(' ', $clean, 2);

        return [
            self::cleanName($parts[0]),
            self::cleanName($parts[1] ?? ''),
        ];
    }

    private static function cleanEmail(string $rawEmail): string
    {
        $normalized = strtolower(trim(strip_tags($rawEmail)));
        if ($normalized === '' || strlen($normalized) > self::MAX_EMAIL_LENGTH) {
            return '';
        }

        return filter_var($normalized, FILTER_VALIDATE_EMAIL) !== false ? $normalized : '';
    }

    private static function cleanName(string $rawName): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', strip_tags($rawName)));

        return mb_substr($clean, 0, self::MAX_NAME_LENGTH, 'UTF-8');
    }
}
