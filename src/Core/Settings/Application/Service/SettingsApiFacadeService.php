<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Settings\Domain\Repository\SettingsCatalogRepositoryInterface;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Settings\Domain\Service\SettingsSecretMasker;
use App\Core\Settings\Infrastructure\Repository\SqlSettingsCatalogRepository;
use App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;

/**
 * Application facade orchestrating secret-masked flat settings reads and tier-scoped catalog operations
 * so `SettingsApiController` remains 100% decoupled from persistence and repository contracts.
 *
 * @package App\Core\Settings\Application\Service
 */
final readonly class SettingsApiFacadeService
{
    private const array HIDDEN_SECURITY_KEYS = ['system_api_token', 'system_api_token_hash'];

    private SettingsCatalogApplicationService $catalogService;

    public function __construct(
        private SettingsRepositoryInterface $repository,
        ?string $tablePrefix = null,
        ?SettingsCatalogRepositoryInterface $catalogRepository = null,
        ?SettingsCatalogApplicationService $catalogService = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->catalogService = $catalogService ?? new SettingsCatalogApplicationService(
            $resolvedPrefix,
            $this->repository,
            $catalogRepository
        );
    }

    public static function fromSource(
        object $source,
        ?string $tablePrefix = null,
        ?object $catalogRepository = null,
        ?SettingsCatalogApplicationService $catalogService = null,
    ): self {
        if ($source instanceof self) {
            return $source;
        }
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $settingsRepo = match (true) {
            $source instanceof SettingsRepositoryInterface => $source,
            $source instanceof PDO => new SqlSettingsRepository($source, $resolvedPrefix),
            default => throw new InvalidArgumentException(
                'Expected SettingsApiFacadeService, SettingsRepositoryInterface, or PDO.'
            ),
        };
        $catalogRepo = match (true) {
            $catalogRepository instanceof SettingsCatalogRepositoryInterface => $catalogRepository,
            $catalogRepository instanceof PDO => new SqlSettingsCatalogRepository($catalogRepository),
            $catalogRepository === null && $source instanceof PDO => new SqlSettingsCatalogRepository($source),
            default => null,
        };

        return new self($settingsRepo, $resolvedPrefix, $catalogRepo, $catalogService);
    }

    /**
     * @return array{
     *     data: array<string, string>,
     *     meta: array<string, array{is_secret: bool, has_value: bool}>
     * }
     */
    public function listMaskedSettings(): array
    {
        $rawAll = $this->repository->all();
        $maskedData = [];
        $meta = [];
        foreach ($rawAll as $settingKey => $rawValue) {
            $strKey = (string) $settingKey;
            if ($this->isHiddenSecurityKey($strKey)) {
                continue;
            }
            $isSecret = SettingsSecretMasker::isSecret($strKey);
            $maskedData[$strKey] = $isSecret ? SettingsSecretMasker::MASK_PLACEHOLDER : $rawValue;
            $meta[$strKey] = [
                'is_secret' => $isSecret,
                'has_value' => $rawValue !== '',
            ];
        }

        return ['data' => $maskedData, 'meta' => $meta];
    }

    /**
     * @return array{key: string, value: string, is_secret: bool, has_value: bool}|null
     */
    public function findMaskedSetting(string $key): ?array
    {
        if ($this->isHiddenSecurityKey($key)) {
            return null;
        }
        $rawValue = $this->getRawSetting($key);
        if ($rawValue === null) {
            return null;
        }
        $isSecret = SettingsSecretMasker::isSecret($key);

        return [
            'key'       => $key,
            'value'     => $isSecret ? SettingsSecretMasker::MASK_PLACEHOLDER : $rawValue,
            'is_secret' => $isSecret,
            'has_value' => $rawValue !== '',
        ];
    }

    public function getRawSetting(string $key): ?string
    {
        $all = $this->repository->all();

        return $all[$key] ?? null;
    }

    /** @return array<string, mixed> */
    public function buildTierCatalog(?string $rawTier, bool $canEdit, PermissionContext $ctx): array
    {
        $safeTier = CrossTierBoundaryGuard::assertAndResolveLevel($rawTier, $ctx);
        [$tierCode, $targetPrefix] = $this->catalogService->resolveTargetTier($safeTier);
        $payload = $this->catalogService->buildCatalog($tierCode, $targetPrefix, $canEdit, $ctx);
        $payload['success'] = (bool) ($payload['status'] ?? true);

        return $payload;
    }

    /** @return array{http_status: int, body: array<string, mixed>} */
    public function updateTierSetting(
        string $key,
        string $normalizedValue,
        ?string $rawTier,
        PermissionContext $ctx,
    ): array {
        $safeTier = CrossTierBoundaryGuard::assertAndResolveLevel($rawTier, $ctx);
        [$tierCode, $targetPrefix] = $this->catalogService->resolveTargetTier($safeTier);
        $res = $this->catalogService->updateSetting($key, $normalizedValue, $tierCode, $targetPrefix, $ctx);
        $res['body']['success'] = (bool) ($res['body']['status'] ?? ($res['http_status'] < 400));

        return $res;
    }

    private function isHiddenSecurityKey(string $key): bool
    {
        return in_array(strtolower(trim($key)), self::HIDDEN_SECURITY_KEYS, true);
    }
}
