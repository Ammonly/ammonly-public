<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Email Template Aggregate Model.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailTemplate
{
    /**
     * MailTemplate constructor.
     *
     * @param int                       $id           Primary ID.
     * @param string                    $code         Unique template machine code.
     * @param string                    $name         Display title.
     * @param string                    $subject      Email subject with placeholder tags.
     * @param string                    $bodyHtml     HTML body template content.
     * @param string|null               $bodyText     Optional plain text fallback.
     * @param array<mixed>|null         $blocksJson   Modular email block tree configuration.
     * @param string|null               $cssStyles    Optional custom stylesheet for email inliner.
     * @param int|null                  $smtpId       Optional dedicated SMTP server ID.
     * @param string                    $languageCode Language locale code (e.g. 'en', 'pl').
     * @param string                    $dispatchMode Dispatch mode (automatic, manual).
     * @param string|null               $description  Optional description notes.
     * @param bool                      $isActive     Active flag.
     */
    public function __construct(
        public int $id,
        public string $code,
        public string $name,
        public string $subject,
        public string $bodyHtml,
        public ?string $bodyText = null,
        public ?array $blocksJson = null,
        public ?string $cssStyles = null,
        public ?int $smtpId = null,
        public string $languageCode = 'en',
        public string $dispatchMode = 'automatic',
        public ?string $description = null,
        public bool $isActive = true
    ) {
    }

    /**
     * Instantiates MailTemplate from database row.
     *
     * @param array<string, mixed> $row Database associative record.
     * @return self Populated MailTemplate instance.
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int)($row['id'] ?? 0),
            code: (string)($row['code'] ?? ''),
            name: (string)($row['name'] ?? ''),
            subject: (string)($row['subject'] ?? ''),
            bodyHtml: (string)($row['body_html'] ?? ''),
            bodyText: self::nullableString($row['body_text'] ?? null),
            blocksJson: self::parseBlocksJson($row['blocks_json'] ?? null),
            cssStyles: self::nullableString($row['css_styles'] ?? null),
            smtpId: isset($row['smtp_id']) && (int)$row['smtp_id'] > 0 ? (int)$row['smtp_id'] : null,
            languageCode: (string)($row['language_code'] ?? 'en'),
            dispatchMode: (string)($row['dispatch_mode'] ?? 'automatic'),
            description: self::nullableString($row['description'] ?? null),
            isActive: self::resolveIsActive($row)
        );
    }

    /**
     * Parses blocks json into an array structure if valid.
     *
     * @param mixed $blocksJson Raw input.
     * @return array<mixed>|null Decoded block structure or null.
     */
    private static function parseBlocksJson(mixed $blocksJson): ?array
    {
        if (is_array($blocksJson)) {
            return $blocksJson;
        }
        if (is_string($blocksJson) && trim($blocksJson) !== '') {
            $decoded = json_decode($blocksJson, true);
            return is_array($decoded) ? $decoded : null;
        }
        return null;
    }

    /**
     * Resolves nullable non-empty string.
     *
     * @param mixed $val Input value.
     * @return string|null Resolved string or null.
     */
    private static function nullableString(mixed $val): ?string
    {
        if ($val !== null && (string)$val !== '') {
            return (string)$val;
        }
        return null;
    }

    /**
     * Resolves active status for template row.
     *
     * @param array<string, mixed> $row Database record.
     * @return bool Whether template is active.
     */
    private static function resolveIsActive(array $row): bool
    {
        $statusActive = ($row['status'] ?? 'active') === 'active';
        $accessGranted = ((int)($row['special_access'] ?? 1) === 1);
        return $statusActive && $accessGranted;
    }

    /**
     * Serializes aggregate to array.
     *
     * @return array<string, mixed> Serialized dictionary.
     */
    public function toArray(): array
    {
        return [
            'id'            => $this->id,
            'code'          => $this->code,
            'name'          => $this->name,
            'subject'       => $this->subject,
            'body_html'     => $this->bodyHtml,
            'body_text'     => $this->bodyText,
            'blocks_json'   => $this->blocksJson,
            'css_styles'    => $this->cssStyles,
            'smtp_id'       => $this->smtpId,
            'language_code' => $this->languageCode,
            'dispatch_mode' => $this->dispatchMode,
            'description'   => $this->description,
            'is_active'     => $this->isActive,
        ];
    }
}
