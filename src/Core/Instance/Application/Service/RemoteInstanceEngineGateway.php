<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClientInterface;
use InvalidArgumentException;

/**
 * Remote Instance Engine Gateway.
 *
 * Dispatches module metadata, grid lists, and CRUD operations to active remote SaaS instances via REST API.
 *
 * @package App\Core\Instance\Application\Service
 */
final readonly class RemoteInstanceEngineGateway implements RemoteInstanceEngineGatewayInterface
{
    private const string RECORD_ENDPOINT_PATTERN = '/engine/%s/%d';
    private const string MODULE_NAME_PATTERN = '/^[a-z0-9_]{1,64}$/';

    /**
     * RemoteInstanceEngineGateway constructor.
     *
     * @param RemoteInstanceApiClientInterface $apiClient HTTP API client for remote communication.
     */
    public function __construct(
        private RemoteInstanceApiClientInterface $apiClient
    ) {
    }

    public function withActorContext(?PermissionContext $actorContext): self
    {
        if ($this->apiClient instanceof \App\Core\Engine\Infrastructure\Client\ClusterTierEngineApiClientAdapter) {
            return new self($this->apiClient->withActorContext($actorContext));
        }

        return $this->apiClient instanceof RemoteInstanceApiClient
            ? new self($this->apiClient->withActorContext($actorContext))
            : $this;
    }

    /**
     * {@inheritdoc}
     */
    public function fetchSchema(UserInstance $instance, string $moduleName): array
    {
        $encoded = $this->encodeValidatedModule($moduleName);
        return $this->apiClient->get($instance, sprintf('/engine/%s/schema', $encoded));
    }

    /**
     * {@inheritdoc}
     */
    public function fetchFields(UserInstance $instance, string|int $moduleNameOrId): array
    {
        $encoded = $this->resolveEncodedModuleTarget($moduleNameOrId);

        return $this->apiClient->get($instance, sprintf('/engine/%s/fields', $encoded));
    }

    private function resolveEncodedModuleTarget(string|int $moduleNameOrId): string
    {
        if (is_int($moduleNameOrId)) {
            return $this->encodePositiveId($moduleNameOrId);
        }

        return preg_match('/^[1-9]\d{0,18}$/', $moduleNameOrId) === 1
            ? rawurlencode($moduleNameOrId)
            : $this->encodeValidatedModule($moduleNameOrId);
    }

    /**
     * {@inheritdoc}
     */
    public function fetchList(
        UserInstance $instance,
        string $moduleName,
        GridRequest $request,
        ?int $filterId = null
    ): array {
        $queryParams = [
            'page'  => $request->page,
            'limit' => $request->limit,
            'sort'  => $request->sortColumn,
            'order' => $request->sortDirection,
        ];

        if ($request->recordStatus !== null) {
            $queryParams['record_status'] = $request->recordStatus;
        }

        if ($filterId !== null && $filterId > 0) {
            $queryParams['filter_id'] = $filterId;
        }

        if ($request->filters !== []) {
            foreach ($request->filters as $fKey => $fVal) {
                $queryParams['filter[' . $fKey . ']'] = $fVal;
            }
            $queryParams['filters'] = json_encode($request->filters);
        }

        $encoded = $this->encodeValidatedModule($moduleName);
        return $this->apiClient->get($instance, sprintf('/engine/%s/list', $encoded), $queryParams);
    }

    /**
     * {@inheritdoc}
     */
    public function fetchRecord(UserInstance $instance, string $moduleName, int $id): array
    {
        $encoded = $this->encodeValidatedModule($moduleName);
        return $this->apiClient->get($instance, sprintf(self::RECORD_ENDPOINT_PATTERN, $encoded, $id));
    }

    /**
     * {@inheritdoc}
     */
    public function createRecord(UserInstance $instance, string $moduleName, array $payload): array
    {
        $encoded = $this->encodeValidatedModule($moduleName);
        return $this->apiClient->post($instance, sprintf('/engine/%s', $encoded), $payload);
    }

    /**
     * {@inheritdoc}
     */
    public function updateRecord(
        UserInstance $instance,
        string $moduleName,
        int $id,
        array $payload
    ): array {
        $encoded = $this->encodeValidatedModule($moduleName);
        return $this->apiClient->put($instance, sprintf(self::RECORD_ENDPOINT_PATTERN, $encoded, $id), $payload);
    }

    /**
     * {@inheritdoc}
     */
    public function deleteRecord(UserInstance $instance, string $moduleName, int $id): array
    {
        $encoded = $this->encodeValidatedModule($moduleName);
        return $this->apiClient->delete($instance, sprintf(self::RECORD_ENDPOINT_PATTERN, $encoded, $id));
    }

    /**
     * {@inheritdoc}
     */
    public function fetchTimeline(UserInstance $instance, string $moduleName, int $id): array
    {
        $encoded = $this->encodeValidatedModule($moduleName);
        return $this->apiClient->get($instance, sprintf('/engine/%s/%d/timeline', $encoded, $id));
    }

    /**
     * {@inheritdoc}
     */
    public function fetchNavigation(
        UserInstance $instance,
        string $moduleName,
        int $id,
        GridRequest $request,
        ?int $filterId = null
    ): array {
        $queryParams = [
            'page'  => $request->page,
            'limit' => $request->limit,
            'sort'  => $request->sortColumn,
            'order' => $request->sortDirection,
        ];

        if ($request->recordStatus !== null) {
            $queryParams['record_status'] = $request->recordStatus;
        }

        if ($filterId !== null && $filterId > 0) {
            $queryParams['filter_id'] = $filterId;
        }

        $encoded = $this->encodeValidatedModule($moduleName);
        return $this->apiClient->get(
            $instance,
            sprintf('/engine/%s/%d/navigation', $encoded, $id),
            $queryParams
        );
    }

    /**
     * {@inheritdoc}
     */
    public function updateStatus(UserInstance $instance, string $moduleName, int $id, int $status): array
    {
        $encoded = $this->encodeValidatedModule($moduleName);
        return $this->apiClient->put(
            $instance,
            sprintf('/engine/%s/%d/status', $encoded, $id),
            ['status' => $status]
        );
    }

    /**
     * {@inheritdoc}
     */
    public function fetchRemoteUsers(UserInstance $instance): array
    {
        try {
            $endpoint = $instance->useInterTierSignatureAuth ? '/engine/users/list' : '/users';
            $res = $this->apiClient->get($instance, $endpoint, ['limit' => 100]);
            $users = $res['data']['users']
                ?? $res['data']['records']
                ?? $res['users']
                ?? $res['records']
                ?? $res['data']
                ?? [];
            $unwrap = static fn(mixed $v): mixed => is_array($v) && array_key_exists('raw', $v) ? $v['raw'] : $v;
            $list = [];

            if (is_array($users)) {
                foreach ($users as $u) {
                    if (is_array($u) && isset($u['id'])) {
                        $uid = (int) $unwrap($u['id']);
                        $fallback = 'User #' . $uid;
                        $rawName = $unwrap($u['full_name'] ?? null)
                            ?? $unwrap($u['name'] ?? null)
                            ?? $unwrap($u['username'] ?? null)
                            ?? $fallback;
                        $displayName = (string) $rawName;
                        $list[] = [
                            'id'    => $uid,
                            'label' => $displayName,
                            'name'  => $displayName,
                        ];
                    }
                }
            }

            return $list;
        } catch (\Exception $e) {
            error_log('Failed to fetch remote users: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function fetchInventoryItems(UserInstance $instance, string $moduleName, int $recordId): array
    {
        $encoded = $this->encodeValidatedModule($moduleName);
        return $this->apiClient->get($instance, sprintf('/inventory/%s/%d/items', $encoded, $recordId));
    }

    /**
     * {@inheritdoc}
     */
    public function saveInventoryItems(
        UserInstance $instance,
        string $moduleName,
        int $recordId,
        array $items
    ): array {
        $encoded = $this->encodeValidatedModule($moduleName);
        return $this->apiClient->post(
            $instance,
            sprintf('/inventory/%s/%d/save-items', $encoded, $recordId),
            ['items' => $items]
        );
    }

    /**
     * {@inheritdoc}
     */
    public function calculateInventoryItems(
        UserInstance $instance,
        string $moduleName,
        int $recordId,
        array $payload
    ): array {
        $encoded = $this->encodeValidatedModule($moduleName);
        return $this->apiClient->post(
            $instance,
            sprintf('/inventory/%s/%d/calculate', $encoded, $recordId),
            $payload
        );
    }

    private function encodeValidatedModule(string $moduleName): string
    {
        if (preg_match(self::MODULE_NAME_PATTERN, $moduleName) !== 1) {
            throw new InvalidArgumentException('Invalid remote module identifier.');
        }

        return rawurlencode($moduleName);
    }

    private function encodePositiveId(int $id): string
    {
        if ($id <= 0) {
            throw new InvalidArgumentException('Remote module ID must be a positive integer.');
        }

        return rawurlencode((string) $id);
    }
}

