<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Instance\Domain\Exception\RemoteInstanceApiException;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClientInterface;
use App\Core\Settings\Domain\Repository\SettingsCatalogRepositoryInterface;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Settings\Domain\Service\SettingConstraintCatalog;
use App\Core\Settings\Domain\Service\SettingsSecretMasker;
use App\Core\Settings\Domain\Service\SettingValueValidator;
use App\Core\Settings\Infrastructure\Provider\SqlSettingOptionsProvider;
use App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use Exception;
use PDO;

/**
 * Application service orchestrating multi-tier settings catalog hydration and validated updates.
 *
 * @package App\Core\Settings\Application\Service
 */
final readonly class SettingsCatalogApplicationService
{
    private SettingConstraintCatalog $constraintCatalog;
    private SettingValueValidator $valueValidator;

    public function __construct(
        private string                              $baseTablePrefix,
        private SettingsRepositoryInterface         $repository,
        private ?SettingsCatalogRepositoryInterface $catalogRepository = null,
        private ?PDO                                $userPdo = null,
        ?SettingConstraintCatalog                   $constraintCatalog = null,
        ?SettingValueValidator                      $valueValidator = null,
        private ?RemoteInstanceApiClientInterface   $remoteApiClient = null,
        private ?Closure                            $crossTierResolver = null,
    ) {
        $this->constraintCatalog = $constraintCatalog
            ?? new SettingConstraintCatalog(new SqlSettingOptionsProvider($this->userPdo, $this->baseTablePrefix));
        $this->valueValidator = $valueValidator ?? new SettingValueValidator($this->constraintCatalog);
    }

    /**
     * Resolves canonical tier code and SQL table prefix, allowing cross-tier management only from Panel.
     *
     * @return array{0: string, 1: string}
     */
    public function resolveTargetTier(?string $requestedTier): array
    {
        $rawTier = strtolower(trim((string) $requestedTier));
        if ($this->baseTablePrefix === AppTier::PREFIX_PANEL && $rawTier !== '') {
            $requested = AppTier::tryFrom($rawTier);
            if ($requested !== null) {
                return [$requested->value, $requested->prefix()];
            }
        }

        $ownTier = match ($this->baseTablePrefix) {
            AppTier::PREFIX_HELPDESK => AppTier::Helpdesk->value,
            AppTier::PREFIX_CRM      => AppTier::Crm->value,
            AppTier::PREFIX_SHOP     => AppTier::Shop->value,
            default                  => AppTier::Panel->value,
        };

        return [$ownTier, $this->baseTablePrefix];
    }

    /**
     * Builds the category-grouped settings catalog payload for a target tier.
     *
     * @return array<string, mixed>
     */
    public function buildCatalog(string $tierCode, string $targetPrefix, bool $canEdit): array
    {
        $remoteInstance = $this->resolveRemoteTierInstance($tierCode, $targetPrefix);
        if ($remoteInstance !== null) {
            return $this->fetchRemoteCatalog($remoteInstance, $tierCode, $canEdit);
        }

        $rows = $this->loadRawCatalogRows($targetPrefix);
        $categoriesMap = [];
        $items = [];

        foreach ($rows as $row) {
            $item = $this->hydrateCatalogItem($row, $canEdit);
            $catCode = $item['category'];
            if (!isset($categoriesMap[$catCode])) {
                $categoriesMap[$catCode] = $this->constraintCatalog->describeCategory($catCode) + ['count' => 0];
            }
            $categoriesMap[$catCode]['count']++;
            $items[] = $item;
        }

        $categories = array_values($categoriesMap);
        usort($categories, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);

        return [
            'status'     => true,
            'success'    => true,
            'tier'       => $tierCode,
            'can_edit'   => $canEdit,
            'categories' => $categories,
            'items'      => $items,
        ];
    }

    /** @return array{http_status: int, body: array<string, mixed>} */
    public function updateSetting(string $key, string $rawValue, string $tierCode, string $targetPrefix): array
    {
        $remoteInstance = $this->resolveRemoteTierInstance($tierCode, $targetPrefix);
        if ($remoteInstance !== null) {
            return $this->updateRemoteSetting($remoteInstance, $key, $rawValue, $tierCode);
        }
        $meta = $this->resolveSettingMetaForUpdate($key, $targetPrefix);
        if ($meta === null) {
            return $this->buildNotFoundTuple($key);
        }

        return $this->validateAndPersistLocalSetting($key, $rawValue, $tierCode, $targetPrefix, $meta);
    }

    /**
     * @param array{value_type: string, is_readonly: bool, is_secret: bool, current_value: string} $meta
     * @return array{http_status: int, body: array<string, mixed>}
     */
    private function validateAndPersistLocalSetting(
        string $key,
        string $rawValue,
        string $tierCode,
        string $targetPrefix,
        array $meta
    ): array {
        if ($meta['is_secret'] && !$meta['is_readonly'] && SettingsSecretMasker::isMaskPlaceholder($rawValue)) {
            return $this->buildSuccessUpdateTuple($key, '', $tierCode, true, $meta['current_value'] !== '');
        }
        $outcome = $this->valueValidator->validate($key, $rawValue, $meta['value_type'], $meta['is_readonly']);
        if (!$outcome->isValid) {
            return [
                'http_status' => 422,
                'body' => [
                    'status' => false, 'success' => false, 'error_code' => $outcome->errorCode,
                    'message' => $outcome->errorMessage, 'errors' => ['value' => $outcome->errorMessage],
                ],
            ];
        }

        return $this->persistNormalizedValue(
            $key, $outcome->normalizedValue, $tierCode, $targetPrefix, $meta['is_secret']
        );
    }

    /** @return array{http_status: int, body: array<string, mixed>} */
    private function buildNotFoundTuple(string $key): array
    {
        return [
            'http_status' => 404,
            'body' => ['status' => false, 'success' => false, 'message' => sprintf("Setting '%s' not found.", $key)],
        ];
    }

    private function resolveRemoteTierInstance(string $tierCode, string $targetPrefix): ?UserInstance
    {
        if ($targetPrefix === $this->baseTablePrefix) {
            return null;
        }
        $resolver = $this->crossTierResolver;
        $instance = $resolver !== null
            ? $resolver($tierCode)
            : SystemLevelResolver::resolveCrossTierInstance($tierCode);
        return $instance instanceof UserInstance ? $instance : null;
    }

    /** @return array<string, mixed> */
    private function fetchRemoteCatalog(UserInstance $instance, string $tierCode, bool $canEdit): array
    {
        $client = $this->remoteApiClient ?? new RemoteInstanceApiClient();
        $remote = $client->get($instance, '/settings/catalog');
        $rawItems = is_array($remote['items'] ?? null) ? $remote['items'] : [];
        $items = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $itemKey = (string) ($item['key'] ?? $item['setting_key'] ?? '');
            $rawVal = (string) ($item['value'] ?? '');
            $isSecret = SettingsSecretMasker::isSecret($itemKey, $item);
            $item['is_secret'] = $isSecret;
            $item['has_value'] = array_key_exists('has_value', $item)
                ? (bool) $item['has_value'] : ($rawVal !== '' && !SettingsSecretMasker::isMaskPlaceholder($rawVal));
            if ($isSecret) {
                $item['value'] = SettingsSecretMasker::MASK_PLACEHOLDER;
            }
            $item['can_edit'] = $canEdit && empty($item['is_readonly']);
            $items[] = $item;
        }
        $remote['status'] = true;
        $remote['success'] = true;
        $remote['tier'] = $tierCode;
        $remote['can_edit'] = $canEdit;
        $remote['items'] = $items;
        return $remote;
    }

    /** @return array{http_status: int, body: array<string, mixed>} */
    private function updateRemoteSetting(UserInstance $instance, string $key, string $rawValue, string $tierCode): array
    {
        $isSecret = SettingsSecretMasker::isSecret($key);
        if ($isSecret && SettingsSecretMasker::isMaskPlaceholder($rawValue)) {
            return $this->buildSuccessUpdateTuple($key, '', $tierCode, true, true);
        }
        $client = $this->remoteApiClient ?? new RemoteInstanceApiClient();
        try {
            $res = $client->put($instance, '/settings/' . rawurlencode($key), ['value' => $rawValue]);
            $res['tier'] = $tierCode;
            $res['is_secret'] = $isSecret || (bool) ($res['is_secret'] ?? false);
            if ($res['is_secret']) {
                $res['value'] = SettingsSecretMasker::MASK_PLACEHOLDER;
                $res['has_value'] = $rawValue !== '';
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
            $result = $this->buildNotFoundTuple($key);
        }

        return $result;
    }

    /** @return array{value_type: string, is_readonly: bool, is_secret: bool, current_value: string}|null */
    private function resolveSettingMetaForUpdate(string $key, string $targetPrefix): ?array
    {
        if ($this->catalogRepository === null) {
            $all = $this->repository->all();
            return [
                'value_type' => SettingConstraintCatalog::TYPE_STRING, 'is_readonly' => false,
                'is_secret' => SettingsSecretMasker::isSecret($key), 'current_value' => (string) ($all[$key] ?? ''),
            ];
        }

        $record = $this->catalogRepository->findRecordByKey($key, $targetPrefix);
        if ($record === null) {
            return null;
        }

        $fallbackAll = array_key_exists('setting_value', $record) ? [] : $this->repository->all();

        return [
            'value_type'    => (string) ($record['value_type'] ?? SettingConstraintCatalog::TYPE_STRING),
            'is_readonly'   => ((int) ($record['is_readonly'] ?? 0)) === 1,
            'is_secret'     => SettingsSecretMasker::isSecret($key, $record),
            'current_value' => (string) ($record['setting_value'] ?? $fallbackAll[$key] ?? ''),
        ];
    }

    /** @return array{http_status: int, body: array<string, mixed>} */
    private function persistNormalizedValue(
        string $key,
        string $normalizedValue,
        string $tierCode,
        string $targetPrefix,
        bool $isSecret = false
    ): array {
        $updated = $this->catalogRepository !== null && $targetPrefix !== $this->baseTablePrefix
            ? $this->catalogRepository->updateRecordValue($key, $normalizedValue, $targetPrefix)
            : $this->repository->set($key, $normalizedValue);

        if (!$updated) {
            return [
                'http_status' => 500,
                'body'        => ['status' => false, 'success' => false, 'message' => 'Failed to update setting.'],
            ];
        }

        if ($targetPrefix === $this->baseTablePrefix) {
            if ($this->repository instanceof SqlSettingsRepository) {
                $this->repository->clearCache();
            }
            $this->syncToUserDb($key, $normalizedValue);
        }

        return $this->buildSuccessUpdateTuple($key, $normalizedValue, $tierCode, $isSecret, $normalizedValue !== '');
    }

    /** @return array{http_status: int, body: array<string, mixed>} */
    private function buildSuccessUpdateTuple(
        string $key,
        string $normalizedValue,
        string $tierCode,
        bool $isSecret,
        bool $hasValue
    ): array {
        return [
            'http_status' => 200,
            'body'        => [
                'status' => true, 'success' => true, 'message' => 'Setting updated successfully.', 'key' => $key,
                'value' => $isSecret ? SettingsSecretMasker::MASK_PLACEHOLDER : $normalizedValue,
                'is_secret' => $isSecret, 'has_value' => $hasValue, 'tier' => $tierCode,
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function loadRawCatalogRows(string $targetPrefix): array
    {
        if ($this->catalogRepository !== null) {
            return $this->catalogRepository->listCatalog($targetPrefix);
        }

        $rows = [];
        foreach ($this->repository->all() as $key => $val) {
            $rows[] = [
                'id' => 0, 'category' => 'general', 'setting_key' => $key, 'name' => null,
                'setting_value' => $val, 'value_type' => SettingConstraintCatalog::TYPE_STRING,
                'description' => '', 'used_by' => '', 'is_system' => 0, 'is_readonly' => 0, 'updated_at' => '',
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateCatalogItem(array $row, bool $canEdit): array
    {
        $key = (string) ($row['setting_key'] ?? '');
        $val = (string) ($row['setting_value'] ?? '');
        $valType = (string) ($row['value_type'] ?? SettingConstraintCatalog::TYPE_STRING);
        $catCode = strtolower(trim((string) ($row['category'] ?? 'general'))) ?: 'general';
        $isReadonly = ((int) ($row['is_readonly'] ?? 0)) === 1;
        $isSecret = SettingsSecretMasker::isSecret($key, $row);
        $dbName = isset($row['name']) ? (string) $row['name'] : null;
        $rule = $this->constraintCatalog->resolveRule($key, $valType, $val);

        return [
            'id' => (int) ($row['id'] ?? 0), 'key' => $key,
            'label' => $this->constraintCatalog->resolveHumanLabel($key, $dbName), 'category' => $catCode,
            'value' => $isSecret ? SettingsSecretMasker::MASK_PLACEHOLDER : $val, 'is_secret' => $isSecret,
            'has_value' => $val !== '', 'value_type' => $valType,
            'description' => (string) ($row['description'] ?? ''), 'used_by' => (string) ($row['used_by'] ?? ''),
            'is_system' => ((int) ($row['is_system'] ?? 0)) === 1, 'is_readonly' => $isReadonly,
            'can_edit' => $canEdit && !$isReadonly, 'updated_at' => (string) ($row['updated_at'] ?? ''),
            'validation' => $rule->toArray(),
        ];
    }

    private function syncToUserDb(string $key, string $value): void
    {
        if ($this->userPdo === null) {
            return;
        }

        try {
            $userRepo = new SqlSettingsRepository($this->userPdo, $this->baseTablePrefix);
            $userRepo->set($key, $value);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }
}
