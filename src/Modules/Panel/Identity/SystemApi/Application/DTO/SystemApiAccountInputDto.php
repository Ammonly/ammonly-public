<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Hydrated HTTP input payload for provisioning and rotating `system_api` (`#295`) accounts.
 */
final class SystemApiAccountInputDto
{
    public string $name = '';
    public string $apiPlane = 'user';
    public ?int $boundUserId = null;
    public int $profileId = 0;
    public int $accessId = 0;
    public ?string $ownershipMode = null;
    /** @var array<int|string, mixed> */
    public array $scopes = [];
    /** @var array<int|string, mixed> */
    public array $allowedIps = [];
    public ?string $mtlsFingerprint = null;
    public int $rateLimit = 600;
    public int $maxRecordsPerHour = 10000;
    public ?string $expiresAt = null;
    public bool $generateClientSecret = false;
    public string $description = '';
    public int $specialAccess = 1;
    public bool $rotateClientSecret = false;
    public ?string $secretMode = null;

    /** @return array<string, mixed> */
    public function toBodyArray(): array
    {
        return [
            'name'                   => $this->name,
            'api_plane'              => $this->apiPlane,
            'bound_user_id'          => $this->boundUserId,
            'profile_id'             => $this->profileId,
            'access_id'              => $this->accessId,
            'ownership_mode'         => $this->ownershipMode,
            'scopes'                 => $this->scopes,
            'allowed_ips'            => $this->allowedIps,
            'mtls_fingerprint'       => $this->mtlsFingerprint,
            'rate_limit'             => $this->rateLimit,
            'max_records_per_hour'   => $this->maxRecordsPerHour,
            'expires_at'             => $this->expiresAt,
            'generate_client_secret' => $this->generateClientSecret,
            'description'            => $this->description,
            'special_access'         => $this->specialAccess,
        ];
    }
}
