<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Message;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Application\Service\Connection\WebmailConnectionManagerInterface;
use App\Modules\Mail\Application\Service\Encoding\MailCharsetConverter;
use App\Modules\Mail\Application\Service\Formatter\PlainTextAndMarkdownMailFormatter;
use App\Modules\Mail\Application\Service\MailDateFormatService;
use App\Modules\Mail\Application\Service\MimeDecoderService;
use App\Modules\Mail\Application\Service\Security\EmailSpoofAndBidiGuard;
use App\Modules\Mail\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Mail\Application\Service\Security\SmimeCryptoService;
use App\Modules\Mail\Domain\Contract\MailHtmlSanitizerInterface;
use App\Modules\Mail\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Mail\Domain\Model\MailMessageDetailDto;
use App\Modules\Mail\Domain\Model\MailMimePartDto;
use App\Modules\Mail\Domain\Model\UserMailbox;
use App\Modules\Mail\Infrastructure\Protocol\Imap\Client\ImapMimeParser;
use App\Modules\Mail\Infrastructure\Protocol\Imap\ImapProtocolDriver;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use Exception;

/**
 * Handles message detail retrieval, MIME part streaming, S/MIME verification/decryption, and HTML sanitization.
 */
final readonly class WebmailMessageDetailReader
{
    public function __construct(
        private WebmailConnectionManagerInterface $connectionManager,
        private WebmailMessageMutationService $mutationService,
        private WebmailTrustedSenderService $trustedSenderService,
        private MailHtmlSanitizerInterface $sanitizer,
        private ?MailDateFormatService $dateFormatService = null,
        private ?SqlUserRepository $userRepository = null,
        private ?WebmailMessageCacheManager $cacheManager = null,
        private ?EncryptionServiceInterface $encryption = null,
        private ?SmimeCryptoService $smimeCrypto = null,
    ) {
    }

    /** Fetches complete message payload with OWASP ASVS 5.0 HTML sanitization. */
    public function getMessageDetail(
        int $mailboxId,
        int $userId,
        string $folder,
        string $messageUid,
        bool $markAsSeen = true,
        bool $allowRemoteImages = false,
        ?string $charsetOverride = null
    ): MailMessageDetailDto {
        $mailbox = $this->mutationService->assertMailboxAccess($mailboxId, $userId);
        $cleanCharset = (new MailCharsetConverter())->normalizeOverrideCharset($charsetOverride);
        $rawDetail = $this->fetchOrLoadRawDetail(
            $mailbox, $mailboxId, $folder, $messageUid, $markAsSeen, $cleanCharset
        );

        $cleanFromEmail = $this->trustedSenderService->normalizeSenderEmail($rawDetail->summary->fromEmail);
        $spoofCheck = (new EmailSpoofAndBidiGuard())->inspectSenderHeaders(
            $rawDetail->summary->fromEmail,
            $rawDetail->replyTo
        );
        $hasAuthFailure = in_array(strtolower($rawDetail->spfStatus), ['fail', 'softfail'], true)
            || strtolower($rawDetail->dmarcStatus) === 'fail';
        $hasSpoof = $spoofCheck['isHomograph'] || $spoofCheck['hadBidiOverride'];

        if ($cleanFromEmail !== '' && ($hasAuthFailure || $hasSpoof)) {
            $eventType = $hasSpoof ? 'homograph_bidi' : 'spf_dmarc_fail';
            $reason = $spoofCheck['reasons'][0] ?? sprintf(
                'SPF/DMARC authentication failed (spf=%s, dmarc=%s).',
                $rawDetail->spfStatus,
                $rawDetail->dmarcStatus
            );
            $this->trustedSenderService->recordSenderSecurityIncident(
                $cleanFromEmail,
                $eventType,
                $reason,
                $userId,
                $mailboxId,
                $messageUid
            );
        }

        $isTrusted = $cleanFromEmail !== ''
            && !$hasAuthFailure
            && !$spoofCheck['isHomograph']
            && $this->trustedSenderService->isSenderImagesTrusted($userId, $cleanFromEmail);
        $effectiveAllowImages = $allowRemoteImages || $isTrusted;

        $sanitized = $this->sanitizer->sanitize($rawDetail->htmlBody, $effectiveAllowImages);
        if (
            trim(strip_tags($sanitized['html'])) === ''
            && stripos($sanitized['html'], '<img') === false
            && trim($rawDetail->textBody) !== ''
        ) {
            $fallbackHtml = (new PlainTextAndMarkdownMailFormatter())->formatPlainTextToHtml($rawDetail->textBody);
            $sanitized = $this->sanitizer->sanitize($fallbackHtml, $effectiveAllowImages);
        }
        $timezone = $this->resolveUserTimezone($userId);
        $dateFormat = $this->dateFormatService ?? new MailDateFormatService();
        $enrichedSummary = $dateFormat->enrichSummary($rawDetail->summary, $timezone);

        return new MailMessageDetailDto(
            summary: $enrichedSummary,
            htmlBody: $sanitized['html'],
            textBody: $rawDetail->textBody,
            attachments: $rawDetail->attachments,
            headers: $rawDetail->headers,
            replyTo: $rawDetail->replyTo,
            bcc: $rawDetail->bcc,
            spfStatus: $rawDetail->spfStatus,
            dkimStatus: $rawDetail->dkimStatus,
            dmarcStatus: $rawDetail->dmarcStatus,
            hasBlockedImages: $sanitized['hasBlockedImages']
        );
    }

    private function fetchOrLoadRawDetail(
        UserMailbox $mailbox,
        int $mailboxId,
        string $folder,
        string $messageUid,
        bool $markAsSeen,
        ?string $charsetOverride = null
    ): MailMessageDetailDto {
        $cacheKey = $charsetOverride === null
            ? $this->cacheManager?->buildMessageDetailCacheKey($mailboxId, $folder, $messageUid)
            : null;
        if (!$markAsSeen && $cacheKey !== null) {
            $cached = $this->cacheManager?->getCachedMessageDetail($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        $driver = $this->connectionManager->connectDriver($mailbox);
        try {
            $rawDetail = ($charsetOverride !== null && $driver instanceof ImapProtocolDriver)
                ? $driver->getMessageDetail($folder, $messageUid, $markAsSeen, $charsetOverride)
                : $driver->getMessageDetail($folder, $messageUid, $markAsSeen);
            $rawDetail = $this->enrichWithSmimeProcessing(
                $driver, $mailbox, $folder, $messageUid, $rawDetail, $charsetOverride
            );
            if ($this->cacheManager !== null && $charsetOverride === null) {
                if ($markAsSeen) {
                    $this->cacheManager->invalidateMailboxMessagesCache($mailboxId);
                    $this->mutationService->invalidateFolderCache($mailboxId);
                    $cacheKey = $this->cacheManager->buildMessageDetailCacheKey($mailboxId, $folder, $messageUid);
                }
                if ($cacheKey !== null) {
                    $this->cacheManager->saveCachedMessageDetail($cacheKey, $rawDetail);
                }
            } elseif ($markAsSeen) {
                $this->mutationService->invalidateFolderCache($mailboxId);
            }

            return $rawDetail;
        } finally {
            $driver->disconnect();
        }
    }

    private function enrichWithSmimeProcessing(
        MailProtocolDriverInterface $driver,
        UserMailbox $mailbox,
        string $folder,
        string $messageUid,
        MailMessageDetailDto $detail,
        ?string $charsetOverride
    ): MailMessageDetailDto {
        $ct = strtolower((string) ($detail->headers['content-type'] ?? ''));
        $isPkcs7Mime = str_contains($ct, 'pkcs7-mime') || str_contains($ct, 'x-pkcs7-mime');
        $isSigned = str_contains($ct, 'pkcs7-signature')
            || str_contains($ct, 'x-pkcs7-signature')
            || ($isPkcs7Mime && str_contains($ct, 'signed-data'));
        $rawMime = ($isPkcs7Mime || $isSigned) ? $this->tryFetchRawSource($driver, $folder, $messageUid) : null;
        if ($rawMime === null) {
            return $detail;
        }

        $crypto = $this->smimeCrypto ?? new SmimeCryptoService();
        if ($isPkcs7Mime && !$isSigned) {
            return $this->decryptSmimeDetail($crypto, $mailbox, $rawMime, $detail, $charsetOverride);
        }

        $ver = $crypto->verifySignedMessage($rawMime);
        $headers = $detail->headers;
        $smimeStatus = 'invalid';
        if ($ver['integrityValid']) {
            $smimeStatus = $ver['verified'] ? 'verified' : 'valid_untrusted';
            if ($ver['signerCertPem'] !== null && $mailbox->owner > 0) {
                (new \App\Modules\Mail\Application\Service\Security\SmimeRecipientCertificateStore())
                    ->storeCertificate($mailbox->owner, $ver['signerCertPem'], $detail->summary->fromEmail);
            }
        }
        $headers['x-ammonly-smime-status'] = $smimeStatus;
        $headers['x-ammonly-smime-label'] = $ver['label'];

        return new MailMessageDetailDto(
            $detail->summary,
            $detail->htmlBody,
            $detail->textBody,
            $detail->attachments,
            $headers,
            $detail->replyTo,
            $detail->bcc,
            $detail->spfStatus,
            $detail->dkimStatus,
            $detail->dmarcStatus,
            $detail->hasBlockedImages
        );
    }

    private function tryFetchRawSource(
        MailProtocolDriverInterface $driver,
        string $folder,
        string $messageUid
    ): ?string {
        try {
            return $driver->getRawMessageSource($folder, $messageUid);
        } catch (Exception $e) {
            error_log('[WebmailMessageDetailReader] S/MIME raw source fetch failed: ' . $e->getMessage());
            return null;
        }
    }

    private function decryptSmimeDetail(
        SmimeCryptoService $crypto,
        UserMailbox $mailbox,
        string $rawMime,
        MailMessageDetailDto $detail,
        ?string $charsetOverride
    ): MailMessageDetailDto {
        if (
            $this->encryption === null
            || $mailbox->smimeCertPem === null
            || $mailbox->smimePrivateKeyEncrypted === null
        ) {
            return $detail;
        }
        $result = $detail;
        try {
            $prefix = (new TierPrefixResolver())->resolvePrefix();
            $privKey = MailboxSecretCipher::decrypt(
                $this->encryption,
                $mailbox->smimePrivateKeyEncrypted,
                $prefix,
                $mailbox->id
            );
            $pass = $mailbox->smimePassphraseEncrypted !== null && $mailbox->smimePassphraseEncrypted !== ''
                ? MailboxSecretCipher::decrypt(
                    $this->encryption,
                    $mailbox->smimePassphraseEncrypted,
                    $prefix,
                    $mailbox->id
                )
                : '';
            $innerMime = $crypto->decryptMessage($rawMime, $mailbox->smimeCertPem, $privKey, $pass);
            if ($innerMime !== null) {
                $parsed = (new ImapMimeParser(new MimeDecoderService()))
                    ->parseMessage($innerMime, $detail->summary, $charsetOverride);
                $headers = array_merge($detail->headers, $parsed->headers, [
                    'x-ammonly-smime-status' => 'decrypted_ok',
                    'x-ammonly-smime-label'  => 'S/MIME Decrypted Message',
                ]);
                $result = new MailMessageDetailDto(
                    $detail->summary,
                    $parsed->htmlBody,
                    $parsed->textBody,
                    $parsed->attachments,
                    $headers,
                    $detail->replyTo,
                    $detail->bcc,
                    $detail->spfStatus,
                    $detail->dkimStatus,
                    $detail->dmarcStatus,
                    $parsed->hasBlockedImages
                );
            }
        } catch (Exception $e) {
            error_log('[WebmailMessageDetailReader] S/MIME decrypt failed: ' . $e->getMessage());
        }

        return $result;
    }

    /** Streams binary payload of a single MIME attachment part. */
    public function getMimePart(
        int $mailboxId,
        int $userId,
        string $folder,
        string $messageUid,
        string $partId
    ): MailMimePartDto {
        $mailbox = $this->mutationService->assertMailboxAccess($mailboxId, $userId);
        $cacheKey = $this->cacheManager?->buildMessageDetailCacheKey($mailboxId, $folder, $messageUid);
        $cachedDetail = $cacheKey !== null ? $this->cacheManager?->getCachedMessageDetail($cacheKey) : null;
        if ($cachedDetail !== null) {
            foreach ($cachedDetail->attachments as $att) {
                if ($att->partId === $partId && $att->content !== null) {
                    return new MailMimePartDto(
                        $partId,
                        $att->mimeType,
                        $att->content,
                        strlen($att->content),
                        $att->filename
                    );
                }
            }
        }

        $driver = $this->connectionManager->connectDriver($mailbox);
        try {
            return $driver->getMimePartStream($folder, $messageUid, $partId);
        } finally {
            $driver->disconnect();
        }
    }

    /** Retrieves full raw RFC 822 / EML message source string. */
    public function getRawMessageSource(
        int $mailboxId,
        int $userId,
        string $folder,
        string $messageUid
    ): string {
        $mailbox = $this->mutationService->assertMailboxAccess($mailboxId, $userId);
        $driver  = $this->connectionManager->connectDriver($mailbox);

        try {
            return $driver->getRawMessageSource($folder, $messageUid);
        } finally {
            $driver->disconnect();
        }
    }

    /** Resolves user timezone or falls back to Europe/Warsaw. */
    public function resolveUserTimezone(int $userId): string
    {
        if ($this->userRepository !== null && $userId > 0) {
            try {
                $profile = $this->userRepository->getUserProfile($userId);
                $tz = trim((string) ($profile['timezone'] ?? ''));
                if ($tz !== '') {
                    return $tz;
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        return 'Europe/Warsaw';
    }
}
