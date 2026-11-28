<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Metadata describing an AI System User and its linked LLM Integration available to the current user.
 *
 * @package App\Core\Assistant\Domain\Model
 */
final readonly class AvailableAiAssistantDto
{
    public function __construct(
        public int $aiUserId,
        public string $username,
        public string $displayName,
        public ?string $avatarUrl,
        public int $integrationId,
        public string $integrationName,
        public string $driver,
        public string $modelIdentifier,
        public string $confirmationMode = 'single_confirm',
    ) {
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'ai_user_id'        => $this->aiUserId,
            'username'          => $this->username,
            'display_name'      => $this->displayName,
            'avatar_url'        => $this->avatarUrl,
            'integration_id'    => $this->integrationId,
            'integration_name'  => $this->integrationName,
            'driver'            => $this->driver,
            'model_identifier'  => $this->modelIdentifier,
            'confirmation_mode' => $this->confirmationMode,
        ];
    }
}
