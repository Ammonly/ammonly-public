<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Connection\WebmailConnectionManager;
use App\Modules\Workspace\Desk\Emails\Application\Service\Connection\WebmailConnectionManagerInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Folder\WebmailFolderCacheManager;
use App\Modules\Workspace\Desk\Emails\Application\Service\Folder\WebmailFolderMutationService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Folder\WebmailFolderOrganizer;
use App\Modules\Workspace\Desk\Emails\Application\Service\Folder\WebmailFolderQuotaService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Folder\WebmailFolderTreeBuilder;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Service\SpecialFolderPathResolver;
use PDO;
use Exception;
use Yiisoft\Cache\CacheInterface;

/**
 * Webmail Multi-Account Folder Hierarchy and Mapping Service.
 *
 * Builds Outlook-style multi-mailbox tree structures and resolves unread counters.
 * Delegates specialized tasks to cache manager, tree builder, organizer, mutations, and quota services.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service
 */
final readonly class WebmailFolderService
{
    private WebmailFolderCacheManager $cacheManager;
    private WebmailFolderTreeBuilder $treeBuilder;
    private WebmailFolderOrganizer $organizer;
    private WebmailCircuitBreakerService $circuitBreaker;
    private WebmailConnectionManagerInterface $connectionManager;
    private WebmailFolderMutationService $mutationService;
    private WebmailFolderQuotaService $quotaService;

    public function __construct(
        private PDO $pdo,
        private MailRepositoryInterface $mailRepo,
        private WebmailAuthService $authService,
        private EncryptionServiceInterface $encryption,
        private MailProtocolDriverRegistryInterface $driverRegistry,
        private ?CacheInterface $cache = null,
        ?WebmailFolderCacheManager $cacheManager = null,
        ?WebmailFolderTreeBuilder $treeBuilder = null,
        ?WebmailFolderOrganizer $organizer = null,
        ?WebmailCircuitBreakerService $circuitBreaker = null,
        ?WebmailConnectionManagerInterface $connManager = null,
        ?WebmailFolderMutationService $mutationService = null,
        ?WebmailFolderQuotaService $quotaService = null,
    ) {
        $this->cacheManager = $cacheManager ?? new WebmailFolderCacheManager($this->pdo, $this->cache);
        $this->treeBuilder = $treeBuilder ?? new WebmailFolderTreeBuilder();
        $this->organizer = $organizer ?? new WebmailFolderOrganizer();
        $this->circuitBreaker = $circuitBreaker ?? new WebmailCircuitBreakerService($this->cache);
        $this->connectionManager = $connManager ?? new WebmailConnectionManager(
            $this->mailRepo,
            $this->encryption,
            $this->driverRegistry
        );
        $this->mutationService = $mutationService ?? new WebmailFolderMutationService(
            $this->authService,
            $this->connectionManager,
            $this->cacheManager,
            $this->organizer,
            $this->treeBuilder,
            fn(int $mId, int $uId): array => $this->getMailboxFolders($mId, $uId)
        );
        $this->quotaService = $quotaService ?? new WebmailFolderQuotaService(
            $this->mailRepo,
            $this->authService,
            $this->encryption,
            $this->driverRegistry
        );
    }

    /**
     * Constructs aggregated multi-account folder trees for user.
     *
     * @return array<array{mailbox: UserMailbox, folders: array<MailFolderDto>, error: ?string}>
     */
    public function buildMultiAccountFolderTree(int $userId, bool $preferCache = false): array
    {
        $mailboxes = $this->authService->getUserMailboxes($userId);
        $tree = [];

        foreach ($mailboxes as $mailbox) {
            $tree[] = $this->buildSingleAccountFolderTree($mailbox, $preferCache);
        }

        return $tree;
    }

    /**
     * Builds folder hierarchy tree for a single mailbox account.
     *
     * @return array{mailbox: UserMailbox, folders: array<MailFolderDto>, error: ?string}
     */
    public function buildSingleAccountFolderTree(UserMailbox $mailbox, bool $preferCache = false): array
    {
        $cached = $this->cacheManager->getCachedAccountFolders($mailbox->id);

        if ($cached !== null && $cached !== []) {
            if ($preferCache || !$this->circuitBreaker->isAvailable($mailbox->id)) {
                return [
                    'mailbox' => $mailbox,
                    'folders' => $cached,
                    'error'   => $this->circuitBreaker->getLastError($mailbox->id),
                ];
            }
        } elseif (!$this->circuitBreaker->isAvailable($mailbox->id)) {
            return [
                'mailbox' => $mailbox,
                'folders' => [],
                'error'   => $this->circuitBreaker->getLastError($mailbox->id) ?? 'Mailbox server is offline.',
            ];
        }

        $folders = [];
        $error = null;

        try {
            $folders = $this->loadLiveFolders($mailbox);
        } catch (Exception $e) {
            $error = $e->getMessage();
            $this->circuitBreaker->recordFailure($mailbox->id, $error);
            if ($cached !== null && $cached !== []) {
                $folders = $cached;
            }
        }

        return [
            'mailbox' => $mailbox,
            'folders' => $folders,
            'error'   => $error,
        ];
    }

    /**
     * @return array<MailFolderDto>
     * @throws \Exception
     */
    private function loadLiveFolders(UserMailbox $mailbox): array
    {
        $driver = $this->connectDriver($mailbox);
        $rawFolders = $driver->listFolders();
        $driver->disconnect();

        $mapped = $this->treeBuilder->applySpecialUseMappings($rawFolders, $mailbox);
        $result = $this->treeBuilder->buildFolderHierarchy($mapped, $mailbox->folderOrder);
        $this->cacheManager->saveCachedAccountFolders($mailbox->id, $result);
        $detectedMappings = (new SpecialFolderPathResolver())->extractUnsetMappings($mailbox, $result);
        if ($detectedMappings !== null) {
            $this->cacheManager->updateSpecialFoldersMapping($mailbox->id, $detectedMappings);
        }
        $this->circuitBreaker->recordSuccess($mailbox->id);

        return $result;
    }

    /**
     * Saves folder tree hierarchy into database row and cache backend.
     *
     * @param array<MailFolderDto> $folders
     */
    public function saveCachedAccountFolders(int $mailboxId, array $folders): void
    {
        $this->cacheManager->saveCachedAccountFolders($mailboxId, $folders);
    }

    /**
     * Retrieves cached folder hierarchy from memory cache or database.
     *
     * @return array<MailFolderDto>|null
     */
    public function getCachedAccountFolders(int $mailboxId): ?array
    {
        return $this->cacheManager->getCachedAccountFolders($mailboxId);
    }

    /**
     * Updates configurable special folders mapping for a specific mailbox.
     *
     * @param array<string, ?string> $mapping
     */
    public function updateSpecialFoldersMapping(int $mailboxId, array $mapping): void
    {
        $this->cacheManager->updateSpecialFoldersMapping($mailboxId, $mapping);
    }

    /**
     * Retrieves folder list for a single specific mailbox.
     *
     * @return array<MailFolderDto>
     */
    public function getMailboxFolders(int $mailboxId, int $userId, bool $preferCache = false): array
    {
        $target = $this->findUserMailbox($userId, $mailboxId);
        if ($target === null) {
            return [];
        }

        $cachedResult = $this->resolveCachedFoldersIfPreferred($mailboxId, $preferCache);
        if ($cachedResult !== null) {
            return $cachedResult;
        }

        return $this->fetchLiveMailboxFolders($target, $mailboxId);
    }

    /**
     * @return array<MailFolderDto>|null
     */
    private function resolveCachedFoldersIfPreferred(int $mailboxId, bool $preferCache): ?array
    {
        if (!$preferCache) {
            return null;
        }

        $cached = $this->cacheManager->getCachedAccountFolders($mailboxId);
        if ($cached !== null && $cached !== []) {
            return $cached;
        }

        return !$this->circuitBreaker->isAvailable($mailboxId) ? [] : null;
    }

    private function findUserMailbox(int $userId, int $mailboxId): ?UserMailbox
    {
        return array_find(
            $this->authService->getUserMailboxes($userId),
            static fn(UserMailbox $mbox): bool => $mbox->id === $mailboxId
        );
    }

    /**
     * @return array<MailFolderDto>
     */
    private function fetchLiveMailboxFolders(UserMailbox $target, int $mailboxId): array
    {
        try {
            return $this->loadLiveFolders($target);
        } catch (Exception $e) {
            $this->circuitBreaker->recordFailure($mailboxId, $e->getMessage());
            return $this->cacheManager->getCachedAccountFolders($mailboxId) ?? [];
        }
    }

    /**
     * Constructs recursive folder hierarchy and sorts sibling nodes by custom order.
     *
     * @param array<MailFolderDto> $flatFolders
     * @param array<string>|null   $orderConfig
     * @return array<MailFolderDto>
     */
    public function buildFolderHierarchy(array $flatFolders, ?array $orderConfig = null): array
    {
        return $this->treeBuilder->buildFolderHierarchy($flatFolders, $orderConfig);
    }

    /**
     * Reorders a folder within its sibling group in the specified direction.
     */
    public function reorderFolder(int $mailboxId, int $userId, string $folderPath, string $direction): void
    {
        $this->mutationService->reorderFolder($mailboxId, $userId, $folderPath, $direction);
    }

    /**
     * Checks if a folder is a standard system folder that cannot be deleted or nested.
     */
    public function isSystemFolder(UserMailbox $mailbox, string $folderPath): bool
    {
        return $this->organizer->isSystemFolder($mailbox, $folderPath);
    }

    /**
     * Slices and reorders siblings list by placing source before or after target.
     *
     * @param array<string> $siblings
     * @return array<string>
     */
    public function reorderSiblings(
        array $siblings,
        string $sourcePath,
        string $targetPath,
        string $position
    ): array {
        return $this->organizer->reorderSiblings($siblings, $sourcePath, $targetPath, $position);
    }

    /**
     * Moves a folder relative to another folder (before, after, or nested into).
     */
    public function moveFolderRelative(
        int $mailboxId,
        int $userId,
        string $sourcePath,
        string $targetPath,
        string $position
    ): void {
        $this->mutationService->moveFolderRelative($mailboxId, $userId, $sourcePath, $targetPath, $position);
    }

    /**
     * Creates new folder or nested subfolder in the mailbox.
     */
    public function createFolder(
        int $mailboxId,
        int $userId,
        string $folderName,
        ?string $parentFolder = null
    ): void {
        $this->mutationService->createFolder($mailboxId, $userId, $folderName, $parentFolder);
    }

    /**
     * Moves a folder under a new parent or to the root level.
     */
    public function nestFolder(
        int $mailboxId,
        int $userId,
        string $folderPath,
        ?string $newParentFolder
    ): void {
        $this->mutationService->nestFolder($mailboxId, $userId, $folderPath, $newParentFolder);
    }

    /**
     * Renames an existing mailbox folder.
     */
    public function renameFolder(int $mailboxId, int $userId, string $oldPath, string $newName): void
    {
        $this->mutationService->renameFolder($mailboxId, $userId, $oldPath, $newName);
    }

    /**
     * Deletes folder from mailbox and updates custom order.
     */
    public function deleteFolder(int $mailboxId, int $userId, string $folderPath): void
    {
        $this->mutationService->deleteFolder($mailboxId, $userId, $folderPath);
    }

    /**
     * Deletes folder after migrating all existing messages to a target folder.
     */
    public function deleteFolderWithMigration(
        int $mailboxId,
        int $userId,
        string $sourceFolder,
        string $targetFolder
    ): void {
        $this->mutationService->deleteFolderWithMigration($mailboxId, $userId, $sourceFolder, $targetFolder);
    }

    /**
     * Retrieves storage quota statistics for the mailbox.
     *
     * @return array{
     *     used_kb: int,
     *     limit_kb: int,
     *     percent: float,
     *     used_human: string,
     *     limit_human: string,
     *     supported: bool
     * }
     */
    public function getMailboxQuota(int $mailboxId, int $userId): array
    {
        return $this->quotaService->getMailboxQuota($mailboxId, $userId);
    }

    /**
     * Updates folder order array in database.
     *
     * @param array<string> $folderOrder
     */
    public function updateFolderOrder(int $mailboxId, array $folderOrder): void
    {
        $this->cacheManager->updateFolderOrder($mailboxId, $folderOrder);
    }

    private function connectDriver(UserMailbox $mailbox): MailProtocolDriverInterface
    {
        return $this->connectionManager->connectDriver($mailbox);
    }
}
