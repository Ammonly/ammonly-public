<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiPlane;

/**
 * One-time credential envelope returned strictly during API account creation or secret rotation.
 *
 * Raw tokens and secrets are NEVER stored in the database or retrievable afterward (strict token hygiene).
 */
final readonly class ProvisionedApiAccountResult
{
    public function __construct(
        public int $accountId,
        public int $tierId,
        public ApiPlane $apiPlane,
        public string $keyPrefix,
        public string $rawApiKey,
        public ?string $rawClientSecret = null,
        public int $configVersionNo = 1,
    ) {
    }

    /**
     * Serializes one-time display envelope (raw credentials shown strictly once upon creation/rotation).
     *
     * @return array<string, mixed>
     */
    public function toOneTimeDisplayArray(): array
    {
        return [
            'account_id'        => $this->accountId,
            'tier_id'           => $this->tierId,
            'api_plane'         => $this->apiPlane->value,
            'key_prefix'        => $this->keyPrefix,
            'api_key'           => $this->rawApiKey,
            'raw_api_key'       => $this->rawApiKey,
            'client_secret'     => $this->rawClientSecret,
            'raw_client_secret' => $this->rawClientSecret,
            'config_version_no' => $this->configVersionNo,
        ];
    }
}
