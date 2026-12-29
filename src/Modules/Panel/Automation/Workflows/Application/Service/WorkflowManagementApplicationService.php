<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRepositoryInterface;
use InvalidArgumentException;

/**
 * Application service coordinating workflow graph persistence, package import/spec normalization, and run history.
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\Service
 */
final readonly class WorkflowManagementApplicationService
{
    private WorkflowPackageSerializer $serializer;

    public function __construct(
        private WorkflowRepositoryInterface $workflowRepository,
        ?WorkflowPackageSerializer $serializer = null,
    ) {
        $this->serializer = $serializer ?? new WorkflowPackageSerializer();
    }

    /**
     * Adapts an existing service instance or `WorkflowRepositoryInterface` into a unified application service.
     */
    public static function fromSource(object $source, ?WorkflowPackageSerializer $serializer = null): self
    {
        if ($source instanceof self) {
            return $serializer !== null ? new self($source->workflowRepository, $serializer) : $source;
        }
        if ($source instanceof WorkflowRepositoryInterface) {
            return new self($source, $serializer);
        }

        throw new InvalidArgumentException('Unsupported workflow persistence source provided.');
    }

    public function getSerializer(): WorkflowPackageSerializer
    {
        return $this->serializer;
    }

    public function getRepository(): WorkflowRepositoryInterface
    {
        return $this->workflowRepository;
    }

    public function findWorkflowById(int $workflowId): ?Workflow
    {
        return $this->workflowRepository->findById($workflowId);
    }

    public function saveGraph(int $workflowId, string $graphJson, string $compiledJson): void
    {
        $this->workflowRepository->saveGraph($workflowId, $graphJson, $compiledJson);
    }

    /**
     * Normalizes an import request payload (accepting either raw JSON/XML `content` or structured `spec` array).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function parseImportPayload(array $payload): array
    {
        $rawContent = (string) ($payload['content'] ?? '');
        $format = (string) ($payload['format'] ?? 'auto');
        if (trim($rawContent) === '' && isset($payload['spec']) && is_array($payload['spec'])) {
            $rawContent = (string) json_encode($payload['spec'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $format = 'json';
        }

        return $this->serializer->importFromString($rawContent, $format);
    }

    /**
     * Persists a normalized workflow definition for the given actor and optional overwrite target ID.
     *
     * @param array<string, mixed> $normalizedDefinition
     */
    public function saveAuthorizedDefinition(
        array $normalizedDefinition,
        int $actorUserId,
        ?int $targetWorkflowId = null,
    ): int {
        $normalizedDefinition['actor_id'] = $actorUserId;

        return $this->workflowRepository->saveWorkflowDefinition($normalizedDefinition, $targetWorkflowId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findRecentRuns(int $workflowId, int $limit = 25): array
    {
        /** @var list<array<string, mixed>> */
        return array_values($this->workflowRepository->findRecentRuns($workflowId, $limit));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findRunById(int $workflowId, int $runId): ?array
    {
        return $this->workflowRepository->findRunById($workflowId, $runId);
    }

    public function resolveWorkflowRedirectUrl(int $workflowId): string
    {
        $pfx = (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($pfx);
        $base = ($tier !== null && !$tier->isControlPlane()) ? ('/' . $tier->folderName()) : '/panel';

        return $base . '/automation/workflows/' . $workflowId;
    }
}
