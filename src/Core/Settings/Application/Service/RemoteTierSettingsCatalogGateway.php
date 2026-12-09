<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Domain\Exception\RemoteInstanceApiException;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClientInterface;
use App\Core\Settings\Domain\Repository\SettingsCatalogRepositoryInterface;
use App\Core\Settings\Domain\Service\SettingsSecretMasker;
use App\Core\Settings\Domain\Service\SettingValueValidator;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Infrastructure\Repository\SqlClusterTierRegistryRepository;
use Closure;
use Exception;
use PDO;

/**
 * Resolves distributed cluster tier topology and proxies Panel cross-tier settings catalog reads/updates
 * with mandatory actor-attributed `X-Actor-Token` forwarding and secret masking.
 */
final readonly class RemoteTierSettingsCatalogGateway
{
    public function __construct(
        private string $baseTablePrefix,
        private ?SettingsCatalogRepositoryInterface $catalogRepository = null,
        private ?PDO $userPdo = null,
        private ?RemoteInstanceApiClientInterface $remoteApiClient = null,
        private ?Closure $crossTierResolver = null,
    ) {
    }

    public function resolveRemoteTierInstance(string $tierCode, string $targetPrefix): ?UserInstance
    {
        if ($targetPrefix === $this->baseTablePrefix) {
            return null;
        }
        if ($this->crossTierResolver !== null) {
            $instance = ($this->crossTierResolver)($tierCode);

            return $instance instanceof UserInstance ? $instance : null;
        }
        $instance = $this->isLocalTopologyTier($tierCode)
            ? null
            : SystemLevelResolver::resolveCrossTierInstance($tierCode);

        return $instance instanceof UserInstance ? $instance : null;
    }

    /** @return array<string, mixed> */
    public function fetchRemoteCatalog(
        UserInstance $instance,
        string $tierCode,
        bool $canEdit,
        ?PermissionContext $actorContext = null,
    ): array {
        $client = $this->resolveScopedRemoteClient($actorContext);
        $remote = $client->get($instance, '/settings/catalog');
        $rawItems = is_array($remote['items'] ?? null) ? $remote['items'] : [];
        $items = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $itemKey = (string) ($item['key'] ?? $item['setting_key'] ?? '');
            if (in_array(strtolower(trim($itemKey)), ['system_api_token', 'system_api_token_hash'], true)) {
                continue;
            }
            $rawVal = (string) ($item['value'] ?? '');
            $isSecret = SettingsSecretMasker::isSecret($itemKey, $item);
            $item['is_secret'] = $isSecret;
            $item['has_value'] = array_key_exists('has_value', $item)
                ? (bool) $item['has_value']
                : ($rawVal !== '' && !SettingsSecretMasker::isMaskPlaceholder($rawVal));
            if ($isSecret) {
                $item['value'] = SettingsSecretMasker::MASK_PLACEHOLDER;
            }
            $isProtected = !empty($item['is_readonly']) || SettingValueValidator::isProtectedSecurityKey($itemKey);
            $item['is_readonly'] = $isProtected;
            $item['can_edit'] = $canEdit && !$isProtected;
            $items[] = $item;
        }
        [$remote['status'], $remote['success'], $remote['tier'], $remote['can_edit'], $remote['items']]
            = [true, true, $tierCode, $canEdit, $items];

        return $remote;
    }

    /** @return array{http_status: int, body: array<string, mixed>}|null Null signals mask-placeholder no-op. */
    public function updateRemoteSetting(
        UserInstance $instance,
        string $key,
        string $rawValue,
        string $tierCode,
        ?PermissionContext $actorContext = null,
    ): ?array {
        $isSecret = SettingsSecretMasker::isSecret($key);
        if ($isSecret && SettingsSecretMasker::isMaskPlaceholder($rawValue)) {
            return null;
        }
        $client = $this->resolveScopedRemoteClient($actorContext);
        try {
            $res = $client->put($instance, '/settings/' . rawurlencode($key), ['value' => $rawValue]);
            $res['tier'] = $tierCode;
            $res['is_secret'] = $isSecret || (bool) ($res['is_secret'] ?? false);
            if ($res['is_secret']) {
                [$res['value'], $res['has_value']] = [SettingsSecretMasker::MASK_PLACEHOLDER, $rawValue !== ''];
            }
            $result = ['http_status' => 200, 'body' => $res];
        } catch (ValidationException $e) {
            $errors = $e->getErrors();
            $first = reset($errors);
            $msg = is_string($first) && $first !== '' ? $first : $e->getMessage();
            $result = [
                'http_status' => 422,
                'body' => ['status' => false, 'success' => false, 'message' => $msg, 'errors' => $errors],
            ];
        } catch (RemoteInstanceApiException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
            $notFoundMsg = sprintf("Setting '%s' not found.", $key);
            $result = [
                'http_status' => 404,
                'body'        => ['status' => false, 'success' => false, 'message' => $notFoundMsg],
            ];
        }

        return $result;
    }

    private function resolveScopedRemoteClient(?PermissionContext $actorContext): RemoteInstanceApiClientInterface
    {
        $base = $this->remoteApiClient ?? new RemoteInstanceApiClient();

        return $base instanceof RemoteInstanceApiClient ? $base->withActorContext($actorContext) : $base;
    }

    private function isLocalTopologyTier(string $tierCode): bool
    {
        if ($this->catalogRepository === null && $this->userPdo === null) {
            return false;
        }
        $targetTier = AppTier::tryFromProfile($tierCode);
        $dbDecision = $this->resolveClusterTopologyFromDb($targetTier, $tierCode);
        if ($dbDecision !== null) {
            return $dbDecision;
        }
        $peer = $targetTier !== null ? (new ClusterPeerKeyStore())->getPeer($targetTier) : null;

        return !is_array($peer) || trim((string) ($peer['api_base_url'] ?? '')) === '';
    }

    private function resolveClusterTopologyFromDb(?AppTier $targetTier, string $tierCode): ?bool
    {
        if ($this->userPdo === null) {
            return null;
        }
        try {
            $rows = (new SqlClusterTierRegistryRepository($this->userPdo))->fetchTierRows($targetTier);
            foreach ($rows as $row) {
                $code = strtolower(trim((string) ($row['code'] ?? $row['name'] ?? '')));
                if ($code === $tierCode || $targetTier !== null) {
                    return strtolower(trim((string) ($row['topology_mode'] ?? 'local'))) === 'local';
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }
}
