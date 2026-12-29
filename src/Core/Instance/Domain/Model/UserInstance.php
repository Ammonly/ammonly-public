<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Http\SafeUriParser;

/**
 * User Instance Domain Model representing a connected remote user application.
 *
 * @package App\Core\Instance\Domain\Model
 */
final readonly class UserInstance
{
    /**
     * UserInstance constructor.
     *
     * @param int $id Unique instance identifier.
     * @param string $name Display name of the instance.
     * @param string $environment Environment type (production, staging, dev).
     * @param string $apiBaseUrl Base REST API URL (e.g. https://api.example.com/user/api/v1).
     * @param string $apiBearerToken Bearer authentication token for remote REST API.
     * @param bool $isActive Active status of the instance.
     * @param string|null $description Optional description notes.
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $environment,
        public string $apiBaseUrl,
        public string $apiBearerToken,
        public bool $isActive = true,
        public ?string $description = null,
        public bool $useInterTierSignatureAuth = false,
    ) {
    }

    /**
     * Creates domain model from database row array.
     *
     * @param array<string, mixed> $row Database record row.
     * @return self New instance domain model.
     */
    public static function fromRow(array $row): self
    {
        $isActive = array_key_exists('special_access', $row)
            ? ((int) $row['special_access'] === 1)
            : (bool) ($row['is_active'] ?? true);

        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['name'] ?? ''),
            (string) ($row['environment'] ?? 'production'),
            (string) ($row['api_base_url'] ?? ''),
            (string) ($row['api_bearer_token'] ?? ''),
            $isActive,
            isset($row['description']) ? (string) $row['description'] : null
        );
    }

    /**
     * Converts model to array for JSON serialization.
     *
     * @return array<string, mixed> Key-value pair array.
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'environment' => $this->environment,
            'api_base_url' => $this->apiBaseUrl,
            'is_active' => $this->isActive,
            'description' => $this->description,
        ];
    }

    /**
     * Extracts a human-readable host or endpoint label from `apiBaseUrl` for administrative UI banners.
     */
    public function resolveHostLabel(): string
    {
        $trimmed = trim($this->apiBaseUrl);
        if ($trimmed !== '') {
            $parsed = SafeUriParser::parse($trimmed);
            $host = trim((string) ($parsed->host ?? ''));
            if ($host !== '') {
                $port = $parsed->port ?? null;

                return $port !== null ? ($host . ':' . $port) : $host;
            }
        }

        return trim($this->name) !== '' ? $this->name : ('instance-' . $this->id);
    }
}
