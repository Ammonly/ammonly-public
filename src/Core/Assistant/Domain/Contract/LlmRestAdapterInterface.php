<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Domain\Model\AiIntegrationConfig;
use App\Core\Assistant\Domain\Model\LlmCompletionRequest;
use App\Core\Assistant\Domain\Model\LlmCompletionResult;

/**
 * Port for provider-specific REST LLM completions and model discovery.
 *
 * @package App\Core\Assistant\Domain\Contract
 */
interface LlmRestAdapterInterface
{
    public function supports(string $driver): bool;

    public function complete(AiIntegrationConfig $config, LlmCompletionRequest $request): LlmCompletionResult;

    /**
     * Discovers available model identifiers exposed by the remote endpoint (e.g. `GET /v1/models`).
     *
     * @return list<string>
     */
    public function listModels(
        AiIntegrationConfig $config,
        int $connectTimeoutSeconds = 4,
        int $requestTimeoutSeconds = 10,
    ): array;
}
