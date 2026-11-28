<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Business Email Template Aggregate Model.
 *
 * Encapsulates CRM and sales email templates configured in User profile.
 *
 * @package App\Modules\Mail\Domain\Model
 */
final readonly class UserMailTemplate
{
    /**
     * UserMailTemplate constructor.
     *
     * @param int                  $id                 Primary ID.
     * @param string               $code               Template identifier.
     * @param string               $name               Display title.
     * @param string               $category           Category (sales, support, billing, general).
     * @param string               $subject            Default subject.
     * @param string               $bodyHtml           HTML template content.
     * @param string|null          $bodyText           Plaintext fallback content.
     * @param string               $languageCode       Language locale (pl, en).
     * @param array<string, string> $availableVariables Available CRM placeholder tokens.
     * @param bool                 $isActive           Active flag.
     * @param int                  $owner              Owner user ID.
     */
    public function __construct(
        public int $id,
        public string $code,
        public string $name,
        public string $category,
        public string $subject,
        public string $bodyHtml,
        public ?string $bodyText = null,
        public string $languageCode = 'pl',
        public array $availableVariables = [],
        public bool $isActive = true,
        public int $owner = 1
    ) {
    }

    /**
     * Instantiates UserMailTemplate from database row.
     *
     * @param array<string, mixed> $row Database row.
     * @return self Populated instance.
     */
    public static function fromRow(array $row): self
    {
        $rawVars = $row['available_variables'] ?? null;
        $variables = [];
        if (is_string($rawVars) && $rawVars !== '') {
            $decoded = json_decode($rawVars, true);
            if (is_array($decoded)) {
                /** @var array<string, string> $decoded */
                $variables = $decoded;
            }
        } elseif (is_array($rawVars)) {
            /** @var array<string, string> $rawVars */
            $variables = $rawVars;
        }

        return new self(
            id: (int)($row['id'] ?? 0),
            code: (string)($row['code'] ?? ''),
            name: (string)($row['name'] ?? ''),
            category: (string)($row['category'] ?? 'general'),
            subject: (string)($row['subject'] ?? ''),
            bodyHtml: (string)($row['body_html'] ?? ''),
            bodyText: isset($row['body_text']) && (string)$row['body_text'] !== ''
                ? (string)$row['body_text']
                : null,
            languageCode: (string)($row['language_code'] ?? 'pl'),
            availableVariables: $variables,
            isActive: ($row['status'] ?? 'active') === 'active'
                && ((int)($row['special_access'] ?? 1) === 1),
            owner: (int)($row['owner'] ?? 1)
        );
    }
}
