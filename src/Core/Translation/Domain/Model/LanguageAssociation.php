<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Value Object representing a cross-language record association (Joomla 6 #__associations pattern).
 *
 * @package App\Core\Translation\Domain\Model
 */
final readonly class LanguageAssociation
{
    public string $context;
    public int $entityId;
    public string $languageCode;
    public string $associationKey;

    public function __construct(
        string $context,
        int $entityId,
        string $languageCode,
        string $associationKey
    ) {
        $normalizedContext = trim($context);
        if ($normalizedContext === '' || preg_match('/^[a-z0-9_]+$/', $normalizedContext) !== 1) {
            throw new InvalidArgumentException('Invalid association context identifier.');
        }
        if ($entityId <= 0) {
            throw new InvalidArgumentException('Entity ID must be a positive integer.');
        }

        $normalizedLang = strtolower(trim($languageCode));
        $isValidLang = $normalizedLang === '*'
            || preg_match('/^[a-z]{2,5}(-[a-z0-9]{2,8})?$/', $normalizedLang) === 1;
        if ($normalizedLang === '' || !$isValidLang) {
            throw new InvalidArgumentException('Invalid language code for association.');
        }

        $normalizedKey = trim($associationKey);
        if ($normalizedKey === '' || strlen($normalizedKey) > 64) {
            throw new InvalidArgumentException('Association key must be between 1 and 64 characters.');
        }

        $this->context = $normalizedContext;
        $this->entityId = $entityId;
        $this->languageCode = $normalizedLang;
        $this->associationKey = $normalizedKey;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            (string) ($row['context'] ?? ''),
            (int) ($row['entity_id'] ?? 0),
            (string) ($row['language_code'] ?? ''),
            (string) ($row['association_key'] ?? '')
        );
    }

    /**
     * @return array{context: string, entity_id: int, language_code: string, association_key: string}
     */
    public function toArray(): array
    {
        return [
            'context'         => $this->context,
            'entity_id'       => $this->entityId,
            'language_code'   => $this->languageCode,
            'association_key' => $this->associationKey,
        ];
    }
}
