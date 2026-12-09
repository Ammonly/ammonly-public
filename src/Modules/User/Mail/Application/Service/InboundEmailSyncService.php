<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Repository\SqlRecordCoOwnerRepository;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Calendar\Application\Service\CalendarIcsGenerator;
use App\Modules\Calendar\Application\Service\CalendarInvitationService;
use App\Modules\Calendar\Application\Service\CalendarRsvpTokenService;
use App\Modules\Calendar\Application\Service\InboundCalendarReplyProcessor;
use App\Modules\Mail\Application\Contract\EmailScannerMatcherServiceInterface;
use App\Modules\Mail\Application\Contract\InboundEmailSyncServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Mail\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Mail\Domain\Exception\MailServerNotFoundException;
use App\Modules\Mail\Domain\Exception\WebmailAuthException;
use App\Modules\Mail\Domain\Model\UserMailbox;
use App\Modules\Mail\Domain\Model\MailSearchCriteriaDto;
use App\Modules\Mail\Domain\Repository\MailRepositoryInterface;
use App\Modules\Mail\Infrastructure\Repository\SqlMailRepository;
use PDO;
use Psr\EventDispatcher\EventDispatcherInterface;
use Exception;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\FilesystemLoader;

/**
 * Inbound Email Synchronization Service across tiers (p_, h_, c_, s_).
 *
 * Polls active inbound/shared mailboxes over IMAP, extracts metadata,
 * executes intelligent entity matching and multi-user deduplication,
 * and dispatches domain events to trigger automated workflows.
 *
 * @package App\Modules\Mail\Application\Service
 */
final readonly class InboundEmailSyncService implements InboundEmailSyncServiceInterface
{
    private EmailScannerMatcherServiceInterface $matcherService;
    private string $tablePrefix;

    /**
     * InboundEmailSyncService constructor.
     *
     * @param PDO                                      $pdo            Database connection.
     * @param MailRepositoryInterface                  $mailRepo       Mail repository for server details.
     * @param EncryptionServiceInterface               $encryption     AES encryption service.
     * @param MailProtocolDriverRegistryInterface      $driverRegistry Mail protocol driver registry.
     * @param EventDispatcherInterface                 $dispatcher     System event dispatcher.
     * @param string|null                              $tablePrefix    Database table prefix.
     * @param EmailScannerMatcherServiceInterface|null $matcherService Custom scanner matcher.
     */
    public function __construct(
        private PDO $pdo,
        private MailRepositoryInterface $mailRepo,
        private EncryptionServiceInterface $encryption,
        private MailProtocolDriverRegistryInterface $driverRegistry,
        private EventDispatcherInterface $dispatcher,
        ?string $tablePrefix = null,
        ?EmailScannerMatcherServiceInterface $matcherService = null,
        private ?\App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService $oauthTokenService = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if ($matcherService !== null) {
            $this->matcherService = $matcherService;
            return;
        }

        $projectRoot = dirname(__DIR__, 6);
        $templateDir = $projectRoot . '/resources/templates';
        $activeTier = AppTier::tryFromPrefix($this->tablePrefix) ?? AppTier::from('crm');
        $twigCacheDir = (new TierStoragePathResolver())->getTwigCachePath($projectRoot, $activeTier);
        if (!is_dir($twigCacheDir)) {
            set_error_handler(static fn(): bool => true);
            try {
                mkdir($twigCacheDir, 0770, true);
            } finally {
                restore_error_handler();
            }
        }
        $loader = is_dir($templateDir) ? new FilesystemLoader($templateDir) : new FilesystemLoader();
        $twig = new TwigEnvironment($loader, [
            'cache' => (is_dir($twigCacheDir) && is_writable($twigCacheDir)) ? $twigCacheDir : false,
        ]);
        $icsGen = new CalendarIcsGenerator();
        $tokenSvc = new CalendarRsvpTokenService();
        $invSvc = new CalendarInvitationService(
            $icsGen,
            $tokenSvc,
            $twig,
            $this->mailRepo,
            $this->pdo,
            $this->tablePrefix
        );
        $calProcessor = new InboundCalendarReplyProcessor($invSvc, $this->pdo, $this->tablePrefix);

        $this->matcherService = new EmailScannerMatcherService(
            $this->pdo,
            new SqlRecordCoOwnerRepository($this->pdo),
            $this->dispatcher,
            $this->tablePrefix,
            null,
            null,
            $calProcessor
        );
    }

    /**
     * {@inheritdoc}
     */
    public function syncInboundMailboxes(
        ?string $targetMailboxEmail = null,
        ?int $limit = null,
        bool $dryRun = false,
        ?int $days = null
    ): array {
        $effectiveLimit = $limit
            ?? RuntimeSettingResolver::getInt('mail.inbound_sync_batch_limit', $this->pdo, $this->tablePrefix, 500);
        $effectiveDays = $days
            ?? RuntimeSettingResolver::getInt('mail.inbound_sync_lookback_days', $this->pdo, $this->tablePrefix, 365);
        $mailboxes = $this->findInboundMailboxes($targetMailboxEmail);
        $importedCount = 0;
        $mergedCount = 0;
        $errors = [];

        foreach ($mailboxes as $mailbox) {
            try {
                $counts = $this->syncSingleInboundMailbox($mailbox, $effectiveLimit, $dryRun, $effectiveDays);
                $importedCount += $counts['imported'];
                $mergedCount += $counts['merged'];
            } catch (Exception $e) {
                $errors[] = sprintf(
                    'Mailbox %s: %s (in %s:%d)',
                    $mailbox->email,
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine()
                );
            }
        }

        return [
            'mailboxes_checked' => count($mailboxes),
            'emails_imported'   => $importedCount,
            'duplicates_merged' => $mergedCount,
            'errors'            => $errors,
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function findInboundMailboxes(?string $filterEmail = null): array
    {
        $table = $this->tablePrefix . 'mod_user_mailboxes_records';
        $columns = SqlMailRepository::USER_MAILBOX_COLUMNS;

        try {
            if ($filterEmail !== null && trim($filterEmail) !== '') {
                $sql = "SELECT {$columns} FROM {$table} "
                    . "WHERE `status` = 'active' AND `special_access` = 1 AND `email` = :email LIMIT 1";
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([':email' => trim($filterEmail)]);
            } else {
                $sql = "SELECT {$columns} FROM {$table} "
                    . "WHERE `status` = 'active' AND `special_access` = 1 AND `is_shared` = 1 "
                    . "ORDER BY `id` ASC";
                $stmt = $this->pdo->query($sql);
            }

            if ($stmt === false) {
                return [];
            }

            $mailboxes = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $mailboxes[] = UserMailbox::fromRow($row);
            }
            $stmt->closeCursor();

            return $mailboxes;
        } catch (Exception $e) {
            error_log('[InboundEmailSyncService] findInboundMailboxes failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Synchronizes a single inbound mailbox by fetching messages and processing ingestion.
     *
     * @param UserMailbox $mailbox Mailbox to synchronize.
     * @param int           $limit   Max messages to fetch.
     * @param bool          $dryRun  Whether simulation mode.
     * @param int           $days    Max age in days (0 for no limit).
     * @return array{imported: int, merged: int} Counts of imported and merged messages.
     */
    private function syncSingleInboundMailbox(
        UserMailbox $mailbox,
        int $limit,
        bool $dryRun,
        int $days = 3
    ): array {
        $server = $this->mailRepo->findMailServerById($mailbox->mailServerId);
        if ($server === null) {
            throw MailServerNotFoundException::forMailbox($mailbox->mailServerId, $mailbox->email);
        }

        $driver = $this->driverRegistry->getDriver($mailbox->protocolType);
        try {
            if ($mailbox->isOAuth2()) {
                $tokenSvc = $this->oauthTokenService
                    ?? new \App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService(
                        $this->encryption,
                        null,
                        null,
                        $this->pdo,
                        $this->tablePrefix
                    );
                $secret = $tokenSvc->resolveAccessToken($mailbox, $server);
            } else {
                $secret = \App\Modules\Mail\Application\Service\Security\MailboxSecretCipher::decrypt(
                    $this->encryption,
                    $mailbox->password,
                    $this->tablePrefix,
                    $mailbox->id
                );
            }
        } catch (EncryptionException $e) {
            throw new WebmailAuthException(
                'Mailbox credentials could not be decrypted. Please re-enter password in settings.',
                previous: $e
            );
        }
        $activeMailbox = $mailbox->withDecryptedPassword($secret);
        unset($secret);

        $driver->connect($activeMailbox, $server);
        unset($activeMailbox);

        $sinceDate = $days > 0 ? date('d-M-Y', strtotime("-{$days} days")) : null;
        $criteria = new MailSearchCriteriaDto(
            folder: $mailbox->folderInbox,
            isUnreadOnly: false,
            sinceDate: $sinceDate
        );
        $searchResult = $driver->fetchMessages($mailbox->folderInbox, $criteria, 1, max(1, $limit));
        $messages = $searchResult['messages'] ?? [];
        unset($searchResult, $criteria);

        $imported = 0;
        $merged = 0;
        $minTimestamp = $days > 0 ? time() - ($days * 86400) : 0;

        try {
            foreach ($messages as $msgSummary) {
                if ($minTimestamp > 0 && $msgSummary->dateTimestamp > 0 && $msgSummary->dateTimestamp < $minTimestamp) {
                    continue;
                }
                try {
                    $detail = $driver->getMessageDetail($mailbox->folderInbox, $msgSummary->uid, false);
                    $result = $this->matcherService->processIngestion($mailbox, $detail, $dryRun);
                    unset($detail);
                    if ($result['status'] === 'imported') {
                        $imported++;
                    } elseif ($result['status'] === 'duplicate_merged') {
                        $merged++;
                    }
                    unset($result);
                } catch (Exception $msgErr) {
                    error_log(sprintf(
                        '[InboundEmailSyncService] Skipping malformed message UID %s in mailbox %s: %s',
                        $msgSummary->uid,
                        $mailbox->email,
                        $msgErr->getMessage()
                    ));
                }
                \App\Core\Memory\Application\Service\RuntimeMemoryCleaner::reclaimUnusedHeap();
            }
        } finally {
            unset($messages);
            $driver->disconnect();
        }

        return ['imported' => $imported, 'merged' => $merged];
    }
}
