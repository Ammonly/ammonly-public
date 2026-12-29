<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Modules\Workspace\Desk\Emails\Application\Contract\MailSenderServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailQueueItem;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSmtp;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Exception;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\EmailSpoofAndBidiGuard;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlMailRepository;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService;

/**
 * Universal Mail Delivery & Queue Dispatching Service.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service
 */
final readonly class MailSenderService implements MailSenderServiceInterface
{
    private EncryptionServiceInterface $encryption;
    private string $attachmentStorageRoot;

    public function __construct(
        private MailRepositoryInterface $repository,
        private MailTemplateRenderer $renderer,
        ?EncryptionServiceInterface $encryption = null,
        private ?TransportInterface $transport = null,
        private bool $allowLoopbackEphemeralPorts = false,
        private bool $allowPrivateHosts = false,
        private ?MailProtocolDriverRegistryInterface $driverRegistry = null,
        ?string $attachmentStorageRoot = null,
        private float $probeTimeoutSeconds = 4.0,
    ) {
        $this->encryption = $encryption ?? new AesGcmEncryptionService();
        $this->attachmentStorageRoot = $attachmentStorageRoot
            ?? (dirname(__DIR__, 7) . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'mail_attachments');
    }

    /** @param array<string, scalar> $params */
    public function enqueueFromTemplate(
        string $templateCode,
        string $recipientEmail,
        ?string $recipientName = null,
        array $params = [],
        string $priority = 'normal',
        string $languageCode = 'en'
    ): int {
        $normalizedEmail = (new EmailSpoofAndBidiGuard())
            ->normalizeAddressForTransport($recipientEmail);
        if (filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
            throw new InvalidArgumentException(
                sprintf('Invalid recipient email address format: "%s".', $recipientEmail)
            );
        }
        $recipientEmail = $normalizedEmail;

        EmailHeaderSanitizer::assertSafeHeader($recipientEmail, 'recipient_email');
        if ($recipientName !== null) {
            EmailHeaderSanitizer::assertSafeHeader($recipientName, 'recipient_name');
        }

        $template = $this->repository->findTemplateByCode($templateCode, $languageCode);
        $smtp = $template?->smtpId !== null
            ? $this->repository->findSmtpById($template->smtpId)
            : $this->repository->findDefaultSmtp();

        $smtpId = $smtp->id ?? 1;
        $rawSubject = $this->renderer->render($template->subject ?? 'Notification', $params);
        $subject = EmailHeaderSanitizer::sanitizeHeader($rawSubject);
        $bodyHtml = $this->renderer->render($template->bodyHtml ?? '', $params);
        $bodyText = $template?->bodyText !== null
            ? $this->renderer->render($template->bodyText, $params)
            : $this->renderer->htmlToPlainText($bodyHtml);

        $queueItem = new MailQueueItem(
            id: 0,
            templateId: $template?->id,
            smtpId: $smtpId,
            recipientEmail: $recipientEmail,
            recipientName: $recipientName,
            subject: $subject,
            bodyHtml: $bodyHtml,
            bodyText: $bodyText,
            priority: $priority,
            dispatchMode: $template->dispatchMode ?? 'automatic'
        );

        return $this->repository->enqueue($queueItem);
    }

    /** Directly delivers an email item via SMTP transport. */
    public function sendQueueItem(MailQueueItem $item, MailSmtp $smtp): bool
    {
        $normRecipient = (new \App\Modules\Workspace\Desk\Emails\Application\Service\Security\EmailSpoofAndBidiGuard())
            ->normalizeAddressForTransport($item->recipientEmail);
        if (filter_var($normRecipient, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
            throw new InvalidArgumentException(
                sprintf('Invalid recipient email address format: "%s".', $item->recipientEmail)
            );
        }
        $normalizedItem = $normRecipient !== $item->recipientEmail
            ? new MailQueueItem(
                id: $item->id, templateId: $item->templateId, smtpId: $item->smtpId, recipientEmail: $normRecipient,
                recipientName: $item->recipientName, ccEmails: $item->ccEmails, bccEmails: $item->bccEmails,
                subject: $item->subject, bodyHtml: $item->bodyHtml, bodyText: $item->bodyText,
                attachments: $item->attachments, status: $item->status, priority: $item->priority,
                dispatchMode: $item->dispatchMode, headers: $item->headers
            )
            : $item;
        $this->resolveTransport($smtp)->send($this->buildEmailMessage($normalizedItem, $smtp));
        return true;
    }

    private function resolveTransport(MailSmtp $smtp): TransportInterface
    {
        if ($this->transport !== null) {
            return $this->transport;
        }
        [$pinnedHost, $cleanHost] = $this->resolveSafeMailEndpoint($smtp->host, $smtp->port);
        $security = strtolower(trim($smtp->security));
        $useImplicitTls = $security === 'ssl'
            || ($smtp->port === 465 && $security !== 'none' && $security !== 'tls' && $security !== 'starttls');
        $transport = new EsmtpTransport(host: $pinnedHost, port: $smtp->port, tls: $useImplicitTls);
        $stream = $transport->getStream();
        if ($stream instanceof \Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream) {
            $stream->setStreamOptions([
                'ssl' => ['peer_name' => $cleanHost, 'SNI_enabled' => true, 'verify_peer' => true],
            ]);
        }
        if ($security === 'none') {
            $transport->setAutoTls(false);
        } elseif (!$useImplicitTls) {
            $transport->setRequireTls(true);
        }
        if ($smtp->username !== '') {
            $transport->setUsername($smtp->username);
            $prefix = $this->repository instanceof SqlMailRepository
                ? $this->repository->getTablePrefix()
                : (new \App\Core\Tier\Application\Service\TierPrefixResolver())->resolvePrefix();
            try {
                $plainPass = MailboxSecretCipher::decryptSmtp(
                    $this->encryption,
                    $smtp->password,
                    $prefix,
                    max(1, $smtp->id)
                );
            } catch (EncryptionException) {
                $plainPass = '';
            }
            $transport->setPassword($plainPass);
        }
        return $transport;
    }

    private function buildEmailMessage(MailQueueItem $item, MailSmtp $smtp): Email
    {
        $email = (new Email())
            ->from(new Address($smtp->fromEmail, $smtp->fromName))
            ->to(new Address($item->recipientEmail, $item->recipientName ?? ''))
            ->subject($item->subject)
            ->html($item->bodyHtml);

        if ($item->bodyText !== null && $item->bodyText !== '') {
            $email->text($item->bodyText);
        }

        if ($smtp->replyToEmail !== null && $smtp->replyToEmail !== '') {
            $email->replyTo(new Address($smtp->replyToEmail));
        }
        foreach ($item->headers as $hName => $hVal) {
            if ($hName !== '' && $hVal !== '') {
                EmailHeaderSanitizer::assertSafeHeader($hName, 'header_name');
                EmailHeaderSanitizer::assertSafeHeader($hVal, $hName);
                $email->getHeaders()->addTextHeader($hName, $hVal);
            }
        }
        $this->attachEmailFiles($email, $item->attachments);

        return $email;
    }

    /**
     * @param list<string> $attachments
     */
    private function attachEmailFiles(Email $email, array $attachments): void
    {
        $hasCalendar = false;
        foreach ($attachments as $attPath) {
            $safePath = $this->resolveSafeAttachmentPath($attPath);
            if ($safePath === null) {
                error_log('[MailSenderService] Rejected unsafe mail queue attachment path.');
                continue;
            }
            $isIcs = str_ends_with(strtolower($safePath), '.ics');
            $method = str_contains(strtolower($safePath), 'reply') ? 'REPLY' : 'REQUEST';
            $mimeType = $isIcs ? sprintf('text/calendar; charset=UTF-8; method=%s', $method) : null;
            if ($isIcs) {
                $hasCalendar = true;
            }
            $email->attachFromPath($safePath, basename($safePath), $mimeType);
        }

        if ($hasCalendar) {
            $email->getHeaders()->addTextHeader('Content-Class', 'urn:content-classes:calendarmessage');
        }
    }

    private function resolveSafeAttachmentPath(string $rawPath): ?string
    {
        $trimmed = trim($rawPath);
        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            return null;
        }
        $realRoot = realpath($this->attachmentStorageRoot);
        if ($realRoot === false || !is_dir($realRoot)) {
            return null;
        }
        $normalizedRoot = rtrim(str_replace('\\', '/', $realRoot), '/') . '/';
        $normalizedInput = str_replace('\\', '/', $trimmed);
        $relative = str_starts_with($normalizedInput, $normalizedRoot)
            ? substr($normalizedInput, strlen($normalizedRoot))
            : $trimmed;

        $resolved = SafeStoragePathResolver::resolve($realRoot, $relative);
        return ($resolved !== null && is_readable($resolved)) ? $resolved : null;
    }

    /** @return array{success: bool, message: string} */
    public function testConnection(MailSmtp $smtp, string $testRecipient): array
    {
        try {
            $this->resolveSafeMailEndpoint($smtp->host, $smtp->port);
            $item = new MailQueueItem(
                id: 0, templateId: null, smtpId: $smtp->id, recipientEmail: $testRecipient,
                recipientName: 'Test Recipient', subject: 'SMTP Connection Test - ' . $smtp->name,
                bodyHtml: '<p>This is a verification test message sent from Ammonly App Admin.</p>',
                bodyText: 'This is a verification test message sent from Ammonly App Admin.'
            );
            $this->sendQueueItem($item, $smtp);
            return [
                'success' => true,
                'message' => "Successfully connected and transmitted test message to {$testRecipient}.",
            ];
        } catch (Exception $e) {
            error_log('[MailSenderService] testConnection failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'SMTP Connection failed.'];
        }
    }

    /** {@inheritdoc} */
    public function testMailServerConnection(MailServer $server): array
    {
        [$validationError, $smtpPinned, $imapPinned] = $this->validateMailServerEndpoints($server);
        if ($validationError !== null) {
            return ['success' => false, 'message' => $validationError];
        }

        $failure = $this->probeTcpEndpoint('SMTP', $smtpPinned, $server->smtpPort)
            ?? $this->probeTcpEndpoint('IMAP', $imapPinned, $server->imapPort);
        if ($failure !== null) {
            return ['success' => false, 'message' => $failure];
        }

        return [
            'success' => true,
            'message' => sprintf('Successfully verified connectivity to %s (IMAP & SMTP).', $server->name),
        ];
    }

    /** @return array{0: ?string, 1: string, 2: string} */
    private function validateMailServerEndpoints(MailServer $server): array
    {
        try {
            [$smtpPinned] = $this->resolveSafeMailEndpoint($server->smtpHost, $server->smtpPort);
            [$imapPinned] = $this->resolveSafeMailEndpoint($server->imapHost, $server->imapPort);
            return [null, $smtpPinned, $imapPinned];
        } catch (InvalidArgumentException $e) {
            return [$e->getMessage(), '', ''];
        } catch (Exception $e) {
            error_log('[MailSenderService] testMailServerConnection validation failed: ' . $e->getMessage());
            return ['Mail server endpoint validation failed.', '', ''];
        }
    }

    private function probeTcpEndpoint(string $protocol, string $pinnedHost, int $port): ?string
    {
        $errno = 0;
        $errstr = '';
        set_error_handler(static fn(): bool => true);
        try {
            $socket = fsockopen($pinnedHost, $port, $errno, $errstr, $this->probeTimeoutSeconds);
        } finally {
            restore_error_handler();
        }
        if ($socket === false) {
            error_log(sprintf(
                '[MailSenderService] %s probe failed (%s:%d): [%d] %s',
                $protocol, $pinnedHost, $port, (int) $errno, (string) $errstr
            ));
            return sprintf('Cannot connect to %s endpoint.', $protocol);
        }
        fclose($socket);

        return null;
    }

    /** @return array{0: string, 1: string} */
    private function resolveSafeMailEndpoint(string $host, int $port): array
    {
        $cleanHost = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        $allowedPorts = [25, 110, 143, 465, 587, 993, 995, 1025, 2525];
        $isLoopbackEphemeral = $this->allowLoopbackEphemeralPorts
            && ($cleanHost === '127.0.0.1' || $cleanHost === 'localhost')
            && $port >= 1024 && $port <= 65535;
        if (!$isLoopbackEphemeral && !in_array($port, $allowedPorts, true)) {
            throw new \InvalidArgumentException(sprintf('Disallowed mail server TCP port: %d.', $port));
        }

        if (
            $cleanHost === ''
            || preg_match('/^(ssl|tls):\/\//i', $cleanHost) === 1 && ($cleanHost = substr($cleanHost, 6)) === ''
            || \App\Core\Security\Http\SsrfGuard::isCloudMetadataTarget($cleanHost)
        ) {
            throw new \InvalidArgumentException('SSRF protection blocked restricted mail server host.');
        }

        $allowPrivate = $this->allowPrivateHosts || $isLoopbackEphemeral;
        try {
            $pinnedIp = \App\Core\Security\Http\SsrfGuard::resolveAndValidateHost($cleanHost, $allowPrivate);
        } catch (InvalidArgumentException) {
            throw new \InvalidArgumentException('SSRF protection blocked unresolvable or restricted mail server host.');
        }

        return [str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp, $cleanHost];
    }

    /** {@inheritdoc} */
    public function testMailboxConnection(UserMailbox $mailbox, MailServer $server): array
    {
        $serverResult = $this->testMailServerConnection($server);
        if (!$serverResult['success'] || $this->driverRegistry === null) {
            return $serverResult;
        }

        try {
            $prefix = (new \App\Core\Tier\Application\Service\TierPrefixResolver(
                \App\Core\Tier\Domain\Model\AppTier::from('workspace')
            ))->resolvePrefix();
            $secret = $mailbox->isOAuth2()
                ? (new WebmailOAuth2TokenService($this->encryption))
                    ->resolveAccessToken($mailbox, $server)
                : \App\Modules\Workspace\Desk\Emails\Application\Service\Security\MailboxSecretCipher::decrypt(
                    $this->encryption,
                    $mailbox->password,
                    $prefix,
                    $mailbox->id
                );
            $activeMailbox = $mailbox->withDecryptedPassword($secret);
            $driver = $this->driverRegistry->getDriver($mailbox->protocolType);
            try {
                $driver->connect($activeMailbox, $server);
            } finally {
                $driver->disconnect();
            }

            return [
                'success' => true,
                'message' => sprintf('Successfully verified mailbox %s on %s.', $mailbox->email, $server->name),
            ];
        } catch (Exception $e) {
            error_log('[MailSenderService] testMailboxConnection failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Mailbox authentication failed.'];
        }
    }
}
