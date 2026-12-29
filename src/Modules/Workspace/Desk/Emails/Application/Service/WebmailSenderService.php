<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Connection\WebmailConnectionManager;
use App\Modules\Workspace\Desk\Emails\Application\Service\Connection\WebmailConnectionManagerInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailMessageCacheManager;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailMimeMessageBuilder;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\SmimeCryptoService;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\WebmailSenderServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailSenderException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailOutgoingMessageDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSendResultDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\SmimeRecipientCertificateRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Service\SpecialFolderPathResolver;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlSmimeRecipientCertificateRepository;
use Exception;
use InvalidArgumentException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Yiisoft\Cache\CacheInterface;

/**
 * Webmail Message Sending Application Service (SMTP / XOAUTH2 / S/MIME Sign & Encrypt).
 */
final readonly class WebmailSenderService implements WebmailSenderServiceInterface
{
    private const string MODULE_NAME = 'user_mailboxes';
    private const array ALLOWED_SMTP_PORTS = [25, 465, 587, 1025, 2525];

    private WebmailConnectionManagerInterface $connectionManager;
    private WebmailMimeMessageBuilder $mimeBuilder;
    private WebmailMessageCacheManager $cacheManager;
    private SmimeCryptoService $smimeCrypto;

    public function __construct(
        private MailRepositoryInterface $mailRepo,
        private RecordCoOwnerRepositoryInterface $coOwnerRepo,
        private EncryptionServiceInterface $encryption,
        private MailProtocolDriverRegistryInterface $driverRegistry,
        ?WebmailConnectionManagerInterface $connManager = null,
        private bool $allowPrivateHosts = false,
        ?CacheInterface $cache = null,
        ?WebmailMimeMessageBuilder $mimeBuilder = null,
        ?WebmailMessageCacheManager $cacheManager = null,
        private ?WebmailOAuth2TokenService $oauthTokenService = null,
        ?SmimeCryptoService $smimeCrypto = null,
        private ?SmimeRecipientCertificateRepositoryInterface $smimeCertStore = null,
    ) {
        $this->connectionManager = $connManager ?? new WebmailConnectionManager(
            $this->mailRepo, $this->encryption, $this->driverRegistry, $this->oauthTokenService
        );
        $this->mimeBuilder = $mimeBuilder ?? new WebmailMimeMessageBuilder();
        $this->cacheManager = $cacheManager ?? new WebmailMessageCacheManager($cache);
        $this->smimeCrypto = $smimeCrypto ?? new SmimeCryptoService();
    }

    /** {@inheritdoc} */
    public function sendMessage(int $userId, MailOutgoingMessageDto $message): MailSendResultDto
    {
        $mailbox = $this->assertMailboxAccess($message->mailboxId, $userId);
        $server  = $this->mailRepo->findMailServerById($mailbox->mailServerId);

        [$smtpHost, $smtpPort, $smtpEncryption, $smtpUser, $smtpPass, $isOAuth2] = $this->resolveSmtpConfig(
            $mailbox, $server
        );
        if ($smtpHost === '') {
            return MailSendResultDto::failure('No SMTP server configured for this mailbox.');
        }

        try {
            $email = $this->buildSymfonyEmail($message, $mailbox);
            $transport = $this->createSmtpTransport(
                $smtpHost, $smtpPort, $smtpEncryption, $smtpUser, $smtpPass, $isOAuth2
            );

            $rawToSend = $this->applySmimeTransforms($email, $mailbox, $message, $userId);
            if ($rawToSend !== null) {
                $sentMessage = $transport->send(new RawMessage($rawToSend), Envelope::create($email));
                $rawForSent = $rawToSend;
            } else {
                $sentMessage = $transport->send($email);
                $rawForSent = $email->toString();
            }

            $messageId = $sentMessage?->getMessageId() ?? sprintf('<%s@ammonly>', bin2hex(random_bytes(16)));
            $sentUid   = $this->appendSentCopy($mailbox, $message, $rawForSent);
            $this->cacheManager->invalidateMailboxMessagesCache($message->mailboxId);

            $result = MailSendResultDto::success($messageId, $sentUid);
        } catch (InvalidArgumentException $e) {
            error_log('[WebmailSenderService] sendMessage blocked: ' . $e->getMessage());
            $safeReason = $this->isSafeEndpointPolicyMessage($e->getMessage())
                ? $e->getMessage()
                : 'Invalid outgoing email configuration.';
            $result = MailSendResultDto::failure('SMTP Send Error: ' . $safeReason);
        } catch (WebmailSenderException $e) {
            error_log('[WebmailSenderService] sendMessage S/MIME error: ' . $e->getMessage());
            $result = MailSendResultDto::failure($e->getMessage());
        } catch (Exception $e) {
            error_log('[WebmailSenderService] sendMessage failed: ' . $e->getMessage());
            $result = MailSendResultDto::failure('SMTP Send Error: Failed to deliver email message.');
        }

        return $result;
    }

    private function applySmimeTransforms(
        Email $email,
        UserMailbox $mailbox,
        MailOutgoingMessageDto $message,
        int $userId,
    ): ?string {
        $shouldSign = $message->smimeSign || $mailbox->smimeSignDefault;
        if (!$shouldSign && !$message->smimeEncrypt) {
            return null;
        }
        $this->ensureEnvelopeHeaders($email, $mailbox->email);
        $payload = $email->toString();
        $transformed = false;

        if (
            $shouldSign
            && $mailbox->smimeCertPem !== null && trim($mailbox->smimeCertPem) !== ''
            && $mailbox->smimePrivateKeyEncrypted !== null && trim($mailbox->smimePrivateKeyEncrypted) !== ''
        ) {
            $prefix = (new TierPrefixResolver())->resolvePrefix();
            $priv = MailboxSecretCipher::decrypt(
                $this->encryption, $mailbox->smimePrivateKeyEncrypted, $prefix, $mailbox->id
            );
            $pass = $mailbox->smimePassphraseEncrypted !== null && $mailbox->smimePassphraseEncrypted !== ''
                ? MailboxSecretCipher::decrypt(
                    $this->encryption, $mailbox->smimePassphraseEncrypted, $prefix, $mailbox->id
                )
                : '';
            $payload = $this->smimeCrypto->signMimePayload($payload, $mailbox->smimeCertPem, $priv, $pass);
            $transformed = true;
        }

        if ($message->smimeEncrypt) {
            $certs = $this->resolveRecipientSmimeCerts($userId, $mailbox, $message);
            $payload = $this->smimeCrypto->encryptMimePayload($payload, $certs);
            $transformed = true;
        }

        return $transformed ? $payload : null;
    }

    private function ensureEnvelopeHeaders(Email $email, string $senderEmail): void
    {
        if ($email->getHeaders()->get('Message-ID') === null) {
            $domain = substr(strrchr($senderEmail, '@') ?: '@ammonly', 1) ?: 'ammonly';
            $email->getHeaders()->addIdHeader('Message-ID', bin2hex(random_bytes(16)) . '@' . $domain);
        }
        if ($email->getDate() === null) {
            $email->date(new \DateTimeImmutable());
        }
    }

    /** @return list<string> */
    private function resolveRecipientSmimeCerts(
        int $userId,
        UserMailbox $mailbox,
        MailOutgoingMessageDto $message,
    ): array {
        $all = array_values(array_unique(array_merge($message->to, $message->cc, $message->bcc)));
        if ($all === []) {
            throw new WebmailSenderException('At least one recipient is required for S/MIME encryption.');
        }
        $store = $this->smimeCertStore ?? new SqlSmimeRecipientCertificateRepository();
        $found = $store->findCertificatesForRecipients($userId, $all);
        if (count($found) < count($all)) {
            throw new WebmailSenderException('Missing public S/MIME X.509 certificate for one or more recipients.');
        }
        $pems = array_values($found);
        if ($mailbox->smimeCertPem !== null && trim($mailbox->smimeCertPem) !== '') {
            $pems[] = $mailbox->smimeCertPem;
        }

        return $pems;
    }

    private function isSafeEndpointPolicyMessage(string $message): bool
    {
        return str_starts_with($message, 'SSRF protection blocked')
            || str_starts_with($message, 'Disallowed SMTP server TCP port:');
    }

    /** @return array{0: string, 1: int, 2: string, 3: string, 4: string, 5: bool} */
    private function resolveSmtpConfig(UserMailbox $mailbox, ?MailServer $server): array
    {
        $smtpHost = $mailbox->smtpHost ?? ($server !== null ? $server->smtpHost : '');
        $smtpPort = $mailbox->smtpPort ?? ($server !== null ? $server->smtpPort : 465);
        $fallbackEncryption = $server !== null ? $server->smtpEncryption : 'ssl';
        $smtpEncryption = $mailbox->smtpEncryption !== '' ? $mailbox->smtpEncryption : $fallbackEncryption;
        if ($server !== null && $server->requireTls && strtolower(trim($smtpEncryption)) === 'none') {
            throw new InvalidArgumentException('Mail server requires TLS encryption for SMTP connections.');
        }

        $smtpUser = $mailbox->smtpUsername ?? $mailbox->username;
        $isOAuth2 = $mailbox->isOAuth2() || strtolower(trim($mailbox->smtpAuthMethod)) === 'xoauth2';
        if ($isOAuth2) {
            $tokenSvc = $this->oauthTokenService ?? new WebmailOAuth2TokenService($this->encryption);
            $smtpPass = $tokenSvc->resolveAccessToken($mailbox, $server);
            return [$smtpHost, $smtpPort, $smtpEncryption, $smtpUser, $smtpPass, true];
        }

        $rawSmtpPass = $mailbox->smtpPassword ?? $mailbox->password;
        $prefix = (new TierPrefixResolver())->resolvePrefix();
        try {
            $smtpPass = $rawSmtpPass !== ''
                ? MailboxSecretCipher::decrypt($this->encryption, $rawSmtpPass, $prefix, $mailbox->id)
                : '';
        } catch (EncryptionException) {
            $smtpPass = '';
        }

        return [$smtpHost, $smtpPort, $smtpEncryption, $smtpUser, $smtpPass, false];
    }

    private function buildSymfonyEmail(MailOutgoingMessageDto $message, ?UserMailbox $mailbox = null): Email
    {
        return $this->mimeBuilder->buildEmail($message, $mailbox?->smtpReplyToEmail);
    }

    private function createSmtpTransport(
        string $host, int $port, string $encryption, string $user, string $pass, bool $isOAuth2 = false
    ): EsmtpTransport {
        [$pinnedHost, $cleanHost] = $this->resolveSafeSmtpEndpoint($host, $port);
        $sec = strtolower(trim($encryption));
        $isTls = $sec === 'ssl' || ($port === 465 && $sec !== 'none' && $sec !== 'tls' && $sec !== 'starttls');
        $transport = new EsmtpTransport($pinnedHost, $port, $isTls);
        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setStreamOptions([
                'ssl' => ['peer_name' => $cleanHost, 'SNI_enabled' => true, 'verify_peer' => true],
            ]);
        }
        if ($sec === 'none') {
            $transport->setAutoTls(false);
        } elseif (!$isTls) {
            $transport->setRequireTls(true);
        }
        if ($isOAuth2) {
            $transport->setAuthenticators([new XOAuth2Authenticator()]);
        }
        if ($user !== '' && $pass !== '') {
            $transport->setUsername($user);
            $transport->setPassword($pass);
        }

        return $transport;
    }

    /** @return array{0: string, 1: string} */
    private function resolveSafeSmtpEndpoint(string $host, int $port): array
    {
        $isPortAllowed = in_array($port, self::ALLOWED_SMTP_PORTS, true)
            || ($this->allowPrivateHosts && $port >= 1 && $port <= 65535);
        if (!$isPortAllowed) {
            throw new InvalidArgumentException(sprintf('Disallowed SMTP server TCP port: %d.', $port));
        }

        $cleanHost = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        if ($cleanHost === '' || SsrfGuard::isCloudMetadataTarget($cleanHost)) {
            throw new InvalidArgumentException('SSRF protection blocked restricted SMTP server host.');
        }

        try {
            $pinnedIp = SsrfGuard::resolveAndValidateHost($cleanHost, $this->allowPrivateHosts);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('SSRF protection blocked unresolvable or private SMTP server host.');
        }

        return [str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp, $cleanHost];
    }

    private function appendSentCopy(
        UserMailbox $mailbox,
        MailOutgoingMessageDto $message,
        ?string $rawPayload = null
    ): ?string {
        try {
            $driver = $this->connectDriver($mailbox);
            try {
                $sentFolder = (new SpecialFolderPathResolver())->resolveSent($mailbox);
                $payload = ($rawPayload !== null && $rawPayload !== '')
                    ? $rawPayload
                    : $this->buildSymfonyEmail($message, $mailbox)->toString();

                $sentUid = $driver->appendRawMessage($sentFolder, $payload, ['\\Seen']);
                $this->syncRepliedAndDraftState($driver, $mailbox, $message);

                return $sentUid;
            } finally {
                $driver->disconnect();
            }
        } catch (Exception $e) {
            error_log('[WebmailSenderService] Failed to append sent message: ' . $e->getMessage());
            return null;
        }
    }

    private function syncRepliedAndDraftState(
        MailProtocolDriverInterface $driver,
        UserMailbox $mailbox,
        MailOutgoingMessageDto $message
    ): void {
        if ($message->repliedMessageUid !== null && $message->repliedMessageUid !== '') {
            $fallbackInbox = $mailbox->folderInbox !== '' ? $mailbox->folderInbox : 'INBOX';
            $repliedFolder = ($message->repliedMessageFolder !== null && $message->repliedMessageFolder !== '')
                ? $message->repliedMessageFolder
                : $fallbackInbox;
            try {
                $driver->setFlags($repliedFolder, [$message->repliedMessageUid], ['\\Answered'], true);
            } catch (Exception $e) {
                error_log('[WebmailSenderService] Failed to flag replied message: ' . $e->getMessage());
            }
        }

        if ($message->existingDraftUid !== null && $message->existingDraftUid !== '') {
            $draftFolder = (new SpecialFolderPathResolver())->resolveDrafts($mailbox);
            try {
                $driver->deleteMessages($draftFolder, [$message->existingDraftUid], true);
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }
    }

    public function saveDraft(int $userId, MailOutgoingMessageDto $message): string
    {
        $mailbox = $this->assertMailboxAccess($message->mailboxId, $userId);
        $driver  = $this->connectDriver($mailbox);
        try {
            $draftUid = $driver->saveDraft($message, $message->existingDraftUid);
            $this->cacheManager->invalidateMailboxMessagesCache($message->mailboxId);
            return $draftUid;
        } finally {
            $driver->disconnect();
        }
    }

    private function assertMailboxAccess(int $mailboxId, int $userId): UserMailbox
    {
        $mailbox = $this->mailRepo->findUserMailboxById($mailboxId);
        if ($mailbox === null) {
            throw new InvalidArgumentException(sprintf('Mailbox %d not found.', $mailboxId));
        }
        $allowed = $mailbox->owner === $userId
            || $mailbox->isShared
            || $this->coOwnerRepo->isCoOwner(self::MODULE_NAME, $mailboxId, $userId);
        if (!$allowed) {
            throw new WebmailSenderException('Access denied to mailbox.');
        }

        return $mailbox;
    }

    private function connectDriver(UserMailbox $mailbox): MailProtocolDriverInterface
    {
        return $this->connectionManager->connectDriver($mailbox);
    }
}
