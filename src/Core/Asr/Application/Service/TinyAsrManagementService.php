<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Asr\Application\DTO\TinyAsrConfigUpdateDto;
use App\Core\Asr\Application\DTO\TinyAsrPackChunkUploadDto;
use App\Core\Asr\Application\DTO\TinyAsrPackInstallDto;
use App\Core\Asr\Application\DTO\TinyAsrSystemSyncPackDto;
use App\Core\Asr\Domain\Catalog\TinyAsrPackCatalog;
use App\Core\Asr\Domain\Exception\TinyAsrException;
use App\Core\Asr\Domain\Repository\TinyAsrIntegrationRepositoryInterface;
use App\Core\Asr\Domain\Service\TinyAsrConfigParser;
use App\Core\Tier\Domain\Model\AppTier;

    /**
     * Application orchestrator for 1-Click TinyASR pack setup, S2S sync, and runtime serving.
     */
    final readonly class TinyAsrManagementService
{
    private const string STATUS_CONFIGURED = 'configured';
    private const string STATUS_REQUIRES_CFG = 'requires_configuration';
    private const string DEFAULT_TIERS = 'panel,workspace,cms';

    public function __construct(
        private TinyAsrIntegrationRepositoryInterface $repository,
        private TinyAsrPackStorageService $storage,
        private TinyAsrTierDistributionService $distributor,
    ) {
    }

    public function findIntegrationById(AppTier $tier, int $id): ?array
    {
        return $this->repository->findById($tier, $id);
    }

    public function findDefaultDriverRecord(AppTier $tier): ?array
    {
        return $this->repository->findDriverRecord($tier, false);
    }

    /** @return array<string, mixed> */
    public function getStatus(AppTier $tier, int $id): array
    {
        $record = $this->requireRecord($tier, $id);
        $cfg = TinyAsrConfigParser::parse($record['config_parameters'] ?? null);
        $installed = $this->storage->listInstalledPacks();
        $coreReady = in_array(TinyAsrPackCatalog::VAD_FILE, $installed, true)
            && in_array(TinyAsrPackCatalog::PARAGRAPH_FILE, $installed, true);

        $languages = array_map(
            static function (array $lang) use ($coreReady, $installed, $cfg): array {
                $packInstalled = $coreReady && in_array($lang['packFile'], $installed, true);

                return $lang + [
                    'installed' => $packInstalled,
                    'enabled'   => $packInstalled && in_array($lang['code'], $cfg['enabled_languages'], true),
                ];
            },
            TinyAsrPackCatalog::allSupportedLanguages()
        );
        $packs = array_values(array_map(
            static fn(string $file, array $meta): array => $meta + ['installed' => in_array($file, $installed, true)],
            array_keys(TinyAsrPackCatalog::allPacks()),
            array_values(TinyAsrPackCatalog::allPacks())
        ));

        return [
            'integration_id'    => (int) $record['id'],
            'status'            => (string) ($record['status'] ?? 'inactive'),
            'setup_status'      => (string) ($record['setup_status'] ?? self::STATUS_REQUIRES_CFG),
            'target_tiers'      => (string) ($record['target_tiers'] ?? self::DEFAULT_TIERS),
            'api_url'           => (string) ($record['api_url'] ?? ''),
            'core_ready'        => $coreReady,
            'packs_ready'       => $cfg['packs_ready'] && $coreReady,
            'default_language'  => $cfg['default_language'],
            'enabled_languages' => $cfg['enabled_languages'],
            'installed_packs'   => $installed,
            'cms_guest_forms'   => $cfg['cms_guest_forms'],
            'surfaces'          => $cfg['surfaces'],
            'languages'         => $languages,
            'packs'             => $packs,
        ];
    }

    /** @return array<string, mixed> */
    public function installLanguages(AppTier $tier, int $id, TinyAsrPackInstallDto $dto): array
    {
        $record = $this->requireRecord($tier, $id);
        $baseUrl = (string) ($record['api_url'] ?? '');
        [$targetLangs, $requiredFiles] = $this->resolveRequestedLanguagesAndFiles($dto);

        $downloaded = array_map(
            fn(string $file): array => $this->storage->downloadAndVerifyPack($baseUrl, $file),
            $requiredFiles
        );
        $distribution = $this->applyMergedLanguagesAndSync(
            $tier, $id, $record, $targetLangs, $dto->autoActivate, $dto->syncTiers
        );

        return $this->getStatus($tier, $id) + ['downloaded' => $downloaded, 'distribution' => $distribution];
    }

    /** @return array<string, mixed> */
    public function uploadPackChunk(AppTier $tier, int $id, TinyAsrPackChunkUploadDto $dto): array
    {
        $record = $this->requireRecord($tier, $id);
        $res = $this->storage->appendChunkAndFinalizeIfComplete(
            $dto->fileName, $dto->chunkIndex, $dto->totalChunks, $dto->chunkBase64
        );
        if (!$res['completed']) {
            return ['completed' => false, 'file' => $res['file'], 'chunk_index' => $dto->chunkIndex];
        }

        $packMeta = TinyAsrPackCatalog::findPack($res['file']);
        $newLangs = $packMeta !== null ? $packMeta['languages'] : [];
        $this->applyMergedLanguagesAndSync($tier, $id, $record, $newLangs, $dto->autoActivate, $dto->syncTiers);

        return ['completed' => true] + $this->getStatus($tier, $id);
    }

    /** @return array<string, mixed> */
    public function updateConfiguration(AppTier $tier, int $id, TinyAsrConfigUpdateDto $dto): array
    {
        $record = $this->requireRecord($tier, $id);
        $cfg = TinyAsrConfigParser::parse($record['config_parameters'] ?? null);
        $validLangs = $this->filterLanguagesWithInstalledPacks($dto->enabledLanguages);
        $packsReady = $this->areRequiredPacksInstalled($validLangs);

        if ($dto->status === 'active' && !$packsReady) {
            throw new TinyAsrException(
                'Download and enable at least one TinyASR language pack (plus core VAD) before activating.',
                'TINYASR_NOT_READY',
                422
            );
        }

        $defLang = TinyAsrPackCatalog::normalizeLanguageCode($dto->defaultLanguage);
        $cfg['enabled_languages'] = $validLangs;
        $cfg['default_language'] = in_array($defLang, $validLangs, true) ? $defLang : ($validLangs[0] ?? 'en');
        $cfg['installed_packs'] = $this->storage->listInstalledPacks();
        $cfg['packs_ready'] = $packsReady;
        $cfg['cms_guest_forms'] = $dto->cmsGuestForms;
        $cfg['surfaces'] = [
            'form_inputs' => $dto->formInputs, 'textareas_and_notes' => $dto->textareasAndNotes,
            'rich_editors_and_mail' => $dto->richEditorsAndMail, 'chat_and_inquiries' => $dto->chatAndInquiries,
        ];

        $nextSetup = $packsReady ? self::STATUS_CONFIGURED : self::STATUS_REQUIRES_CFG;
        $nextStatus = $packsReady ? $dto->status : 'inactive';
        $targetTiers = trim($dto->targetTiers) !== ''
            ? trim($dto->targetTiers)
            : (string) ($record['target_tiers'] ?? self::DEFAULT_TIERS);

        $this->repository->updateConfiguration($tier, $id, $cfg, $nextStatus, $nextSetup, $targetTiers);
        TinyAsrConfigParser::bumpCacheGeneration();
        $distribution = $this->distributeIfControlPlane($tier, $id, $validLangs, $dto->syncTiers);

        return $this->getStatus($tier, $id) + ['distribution' => $distribution];
    }

    /** @return array<string, mixed> */
    public function deletePack(AppTier $tier, int $id, string $fileName): array
    {
        $record = $this->requireRecord($tier, $id);
        $this->storage->deletePack($fileName);

        $cfg = TinyAsrConfigParser::parse($record['config_parameters'] ?? null);
        $validLangs = $this->filterLanguagesWithInstalledPacks($cfg['enabled_languages']);
        $packsReady = $this->areRequiredPacksInstalled($validLangs);
        $cfg['enabled_languages'] = $validLangs;
        $cfg['installed_packs'] = $this->storage->listInstalledPacks();
        $cfg['packs_ready'] = $packsReady;

        $nextSetup = $packsReady ? self::STATUS_CONFIGURED : self::STATUS_REQUIRES_CFG;
        $nextStatus = $packsReady ? (string) ($record['status'] ?? 'inactive') : 'inactive';
        $this->repository->updateConfiguration($tier, $id, $cfg, $nextStatus, $nextSetup);
        TinyAsrConfigParser::bumpCacheGeneration();
        $this->distributeIfControlPlane($tier, $id, $validLangs, true);

        return $this->getStatus($tier, $id);
    }

    /** @return array<string, mixed> */
    public function handleSystemSync(AppTier $localTier, TinyAsrSystemSyncPackDto $dto): array
    {
        return match ($dto->operation) {
            'probe' => [
                'present' => $dto->fileName !== '' && $this->storage->verifyInstalledPackSha256($dto->fileName),
                'file'    => $dto->fileName,
            ],
            'chunk' => $this->storage->appendChunkAndFinalizeIfComplete(
                $dto->fileName, $dto->chunkIndex, $dto->totalChunks, $dto->chunkBase64
            ),
            'delete' => ['deleted' => $dto->fileName !== '' && $this->storage->deletePack($dto->fileName)],
            default  => $this->applySyncedIntegrationRecord($localTier, $dto->integrationRecord),
        };
    }

    public function resolveRuntimePackForDownload(
        AppTier $localTier,
        string $fileName,
        bool $isBackofficeUser,
        bool $isCmsCustomer,
    ): string {
        $meta = TinyAsrPackCatalog::findPack($fileName);
        if ($meta === null) {
            throw new TinyAsrException('Requested ASR pack does not exist.', 'TINYASR_UNKNOWN_PACK', 404);
        }

        $requireActive = !($localTier->isControlPlane() && $isBackofficeUser);
        $record = $this->repository->findDriverRecord($localTier, $requireActive);
        if ($record === null) {
            throw new TinyAsrException('TinyASR integration is not active on this tier.', 'TINYASR_INACTIVE', 404);
        }
        $cfg = TinyAsrConfigParser::parse($record['config_parameters'] ?? null);
        $this->assertRuntimePackAccess($localTier, $meta, $cfg, $isBackofficeUser, $isCmsCustomer, $requireActive);

        $path = $this->storage->resolveVerifiedPackPath($meta['file']);
        if ($path === null) {
            throw new TinyAsrException('Pack binary is missing on this tier.', 'TINYASR_PACK_MISSING', 404);
        }
        return $path;
    }

    /**
     * @param array<string, mixed> $record
     * @param list<string>         $addedLangs
     * @return array<string, array{synced: bool, files: int}>
     */
    private function applyMergedLanguagesAndSync(
        AppTier $tier,
        int $id,
        array $record,
        array $addedLangs,
        bool $autoActivate,
        bool $syncTiers,
    ): array {
        $cfg = TinyAsrConfigParser::parse($record['config_parameters'] ?? null);
        $mergedLangs = $this->filterLanguagesWithInstalledPacks([...$cfg['enabled_languages'], ...$addedLangs]);
        $cfg['enabled_languages'] = $mergedLangs;
        $cfg['installed_packs'] = $this->storage->listInstalledPacks();
        $cfg['packs_ready'] = $this->areRequiredPacksInstalled($mergedLangs);
        if ($mergedLangs !== [] && !in_array($cfg['default_language'], $mergedLangs, true)) {
            $cfg['default_language'] = $mergedLangs[0];
        }

        $nextSetup = $cfg['packs_ready'] ? self::STATUS_CONFIGURED : self::STATUS_REQUIRES_CFG;
        $nextStatus = ($autoActivate && $cfg['packs_ready']) ? 'active' : (string) ($record['status'] ?? 'inactive');
        $this->repository->updateConfiguration($tier, $id, $cfg, $nextStatus, $nextSetup);
        TinyAsrConfigParser::bumpCacheGeneration();

        return $this->distributeIfControlPlane($tier, $id, $mergedLangs, $syncTiers);
    }

    /**
     * @param list<string> $languages
     * @return array<string, array{synced: bool, files: int}>
     */
    private function distributeIfControlPlane(AppTier $tier, int $id, array $languages, bool $enabled): array
    {
        if (!$enabled || !$tier->isControlPlane()) {
            return [];
        }
        $updated = $this->requireRecord($tier, $id);

        return $this->distributor->distributeFromPanel($updated, $this->activePackFiles($languages));
    }

    /**
     * @param array<string, mixed> $recordPayload
     * @return array{synced: bool, tier: string}
     */
    private function applySyncedIntegrationRecord(AppTier $localTier, array $recordPayload): array
    {
        if ($recordPayload !== []) {
            $this->repository->upsertSyncedTierRecord($localTier, $recordPayload);
            TinyAsrConfigParser::bumpCacheGeneration();
        }

        return ['synced' => true, 'tier' => $localTier->value];
    }

    /**
     * @param array{file: string, isCore: bool}                             $meta
     * @param array{cms_guest_forms: bool, enabled_languages: list<string>} $cfg
     */
    private function assertRuntimePackAccess(
        AppTier $localTier,
        array $meta,
        array $cfg,
        bool $isBackofficeUser,
        bool $isCmsCustomer,
        bool $requireActive,
    ): void {
        $isAllowedActor = $localTier->hasCapability('cms')
            ? ($isBackofficeUser || $isCmsCustomer || $cfg['cms_guest_forms'])
            : $isBackofficeUser;
        if (!$isAllowedActor) {
            throw new TinyAsrException('Authentication required for voice packs.', 'TINYASR_AUTH_REQUIRED', 401);
        }
        $activeFiles = $this->activePackFiles($cfg['enabled_languages']);
        if (!$meta['isCore'] && $requireActive && !in_array($meta['file'], $activeFiles, true)) {
            throw new TinyAsrException('Requested language pack is not enabled.', 'TINYASR_PACK_DISABLED', 403);
        }
    }

    private function requireRecord(AppTier $tier, int $id): array
    {
        return $this->repository->findById($tier, $id)
            ?? throw new TinyAsrException('TinyASR integration record not found.', 'TINYASR_NOT_FOUND', 404);
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function resolveRequestedLanguagesAndFiles(TinyAsrPackInstallDto $dto): array
    {
        $files = TinyAsrPackCatalog::corePackFiles();
        $langs = [];

        if (trim($dto->packFile) !== '') {
            $meta = TinyAsrPackCatalog::findPack($dto->packFile);
            if ($meta === null) {
                throw new TinyAsrException('Unknown TinyASR pack file.', 'TINYASR_UNKNOWN_PACK', 422);
            }
            $files[] = $meta['file'];
            array_push($langs, ...$meta['languages']);
        }
        foreach ($dto->languages as $rawLang) {
            $code = TinyAsrPackCatalog::normalizeLanguageCode((string) $rawLang);
            $packFile = TinyAsrPackCatalog::resolvePackFileForLanguage($code);
            if ($code === '' || $packFile === null) {
                throw new TinyAsrException(
                    sprintf('Unsupported TinyASR language code "%s".', (string) $rawLang),
                    'TINYASR_UNSUPPORTED_LANGUAGE',
                    422
                );
            }
            $langs[] = $code;
            $files[] = $packFile;
        }
        if (count($files) <= count(TinyAsrPackCatalog::corePackFiles()) && trim($dto->packFile) === '') {
            throw new TinyAsrException(
                'Specify at least one language code or pack file to install.',
                'TINYASR_EMPTY_INSTALL_REQUEST',
                422
            );
        }

        return [array_values(array_unique($langs)), array_values(array_unique($files))];
    }

    /**
     * @param list<mixed> $languages
     * @return list<string>
     */
    private function filterLanguagesWithInstalledPacks(array $languages): array
    {
        $valid = [];
        foreach ($languages as $rawCode) {
            $code = TinyAsrPackCatalog::normalizeLanguageCode((string) $rawCode);
            $packFile = TinyAsrPackCatalog::resolvePackFileForLanguage($code);
            if ($code !== '' && $packFile !== null && $this->storage->isPackInstalled($packFile)) {
                $valid[] = $code;
            }
        }

        return array_values(array_unique($valid));
    }

    /** @param list<string> $languages */
    private function areRequiredPacksInstalled(array $languages): bool
    {
        return $languages !== [] && array_all(
            $this->activePackFiles($languages),
            fn(string $file): bool => $this->storage->isPackInstalled($file)
        );
    }

    /**
     * @param list<string> $languages
     * @return list<string>
     */
    private function activePackFiles(array $languages): array
    {
        $mapped = array_filter(array_map(
            static fn(string $code): ?string => TinyAsrPackCatalog::resolvePackFileForLanguage($code),
            $languages
        ));

        return array_values(array_unique([...TinyAsrPackCatalog::corePackFiles(), ...$mapped]));
    }
}
