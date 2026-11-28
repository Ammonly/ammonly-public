<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Mail\Infrastructure\Repository\SqlSystemMailTemplateRepository;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use InvalidArgumentException;
use PDO;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** Transactional System Email Sender backed by `#22 mail_templates`, `#21 mail_smtp`, and `#17 languages`. */
final readonly class SystemMailSenderService implements SystemMailSenderServiceInterface
{
    private const string SYSTEM_EMAIL = 'noreply@localhost.invalid';
    private const string DEFAULT_FROM_NAME = 'Ammonly System';
    private const string WHERE_ACTIVE_EMAIL = '`email` = :email AND `status` = "active"';
    private const array ALLOWED_SMTP_PORTS = [25, 465, 587, 1025, 2525];

    private EncryptionServiceInterface $encryption;
    private SqlSystemMailTemplateRepository $mailTemplateRepo;

    public function __construct(
        private PDO $pdo,
        ?EncryptionServiceInterface $encryption = null,
        private ?TransportInterface $transport = null,
        private ?string $tablePrefix = null,
        private bool $allowPrivateHosts = false,
        ?SqlSystemMailTemplateRepository $mailTemplateRepo = null,
    ) {
        $this->encryption = $encryption ?? new AesGcmEncryptionService();
        $this->mailTemplateRepo = $mailTemplateRepo
            ?? new SqlSystemMailTemplateRepository($this->pdo, $this->tablePrefix);
    }

    /** {@inheritdoc} */
    public function sendTemplateEmail(
        string $recipientEmail,
        string $recipientName,
        string $templateCode,
        array $variables,
        string $locale = 'pl',
        array $headers = []
    ): bool {
        $defaultLocale = RuntimeSettingResolver::getString('default_locale', $this->pdo, $this->tablePrefix, 'pl');
        $cleanLocale = $this->mailTemplateRepo->normalizeLocale($locale, $defaultLocale);
        $includeFallbackTiers = $this->tablePrefix === null;
        $template = $this->mailTemplateRepo->resolveTemplateWithDefaults(
            $templateCode,
            $cleanLocale,
            $includeFallbackTiers
        );

        $subject = $this->replaceVariables($template['subject'], $variables, false);
        $bodyHtml = $this->replaceVariables($template['body_html'], $variables, true);
        $bodyText = $template['body_text'] !== null && $template['body_text'] !== ''
            ? $this->replaceVariables($template['body_text'], $variables, false)
            : strip_tags($bodyHtml);

        return $this->sendRawEmail($recipientEmail, $recipientName, $subject, $bodyHtml, $bodyText, $headers);
    }

    /** {@inheritdoc} */
    public function sendRawEmail(
        string $recipientEmail,
        string $recipientName,
        string $subject,
        string $htmlBody,
        ?string $textBody = null,
        array $headers = []
    ): bool {
        if (filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException(sprintf('Invalid recipient email address: "%s".', $recipientEmail));
        }

        EmailHeaderSanitizer::assertSafeHeader($recipientEmail, 'recipient_email');
        EmailHeaderSanitizer::assertSafeHeader($recipientName, 'recipient_name');

        $cleanSubject = EmailHeaderSanitizer::sanitizeHeader($subject);
        $config = $this->loadSystemMailboxConfig();
        if ($this->transport === null && trim((string) ($config['host'] ?? '')) === '') {
            error_log('[SystemMailSenderService] System SMTP host is unconfigured; skipping dispatch.');
            return false;
        }

        $transport = $this->transport ?? $this->createSmtpTransport($config);
        $fromEmail = (string) ($config['from_email'] ?? self::SYSTEM_EMAIL);
        $fromName = (string) ($config['from_name'] ?? self::DEFAULT_FROM_NAME);

        $email = (new Email())
            ->from(new Address($fromEmail, $fromName))
            ->to(new Address($recipientEmail, $recipientName))
            ->subject($cleanSubject)
            ->html($htmlBody);
        if ($textBody !== null && $textBody !== '') {
            $email->text($textBody);
        }
        $this->attachSafeHeaders($email, $headers);
        try {
            $transport->send($email);
            return true;
        } catch (Exception $e) {
            error_log('SystemMailSenderService: Mail send failed: ' . $e->getMessage());
            return false;
        }
    }

    /** @param array<string, string> $headers */
    private function attachSafeHeaders(Email $email, array $headers): void
    {
        foreach ($headers as $name => $value) {
            $cleanName = EmailHeaderSanitizer::assertSafeHeader((string) $name, 'header_name');
            if ($cleanName === '' || preg_match('/^[A-Za-z0-9-]+$/', $cleanName) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid custom email header name: "%s".', $cleanName));
            }
            $cleanValue = EmailHeaderSanitizer::assertSafeHeader((string) $value, $cleanName);
            if ($cleanValue !== '') {
                $email->getHeaders()->addTextHeader($cleanName, $cleanValue);
            }
        }
    }

    /** @param array<string, scalar> $variables */
    private function replaceVariables(string $template, array $variables, bool $escapeHtml = false): string
    {
        if (isset($variables['tier_url'], $variables['reset_token']) && !isset($variables['reset_url'])) {
            $variables['reset_url'] = rtrim((string) $variables['tier_url'], '/')
                . '/reset-password?token=' . (string) $variables['reset_token'];
        }

        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/',
            static function (array $matches) use ($variables, $escapeHtml): string {
                $key = $matches[1];
                if (!array_key_exists($key, $variables)) {
                    return $matches[0];
                }
                $raw = (string) $variables[$key];

                return $escapeHtml ? htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $raw;
            },
            $template
        );
    }

    /** @return array<string, mixed> */
    private function loadSystemMailboxConfig(): array
    {
        $configuredEmail = trim((string) (
            $_ENV['SYSTEM_SMTP_FROM'] ?? $_SERVER['SYSTEM_SMTP_FROM'] ?? (getenv('SYSTEM_SMTP_FROM') ?: '')
        ));
        $targetEmail = $configuredEmail !== '' ? $configuredEmail : self::SYSTEM_EMAIL;
        $prefix = $this->tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();

        $resolved = ($configuredEmail !== '' ? $this->probeMailboxConfig($prefix, $configuredEmail) : null)
            ?? $this->probeSmtpServerTable($prefix)
            ?? $this->probeMailboxConfig($prefix, $targetEmail);
        if ($resolved !== null) {
            return $resolved;
        }

        return [
            'host'       => (string) ($_ENV['SYSTEM_SMTP_HOST'] ?? ''),
            'port'       => (int) ($_ENV['SYSTEM_SMTP_PORT'] ?? 465),
            'encryption' => (string) ($_ENV['SYSTEM_SMTP_ENCRYPTION'] ?? 'ssl'),
            'username'   => (string) ($_ENV['SYSTEM_SMTP_USER'] ?? $targetEmail),
            'password'   => (string) (
                $_ENV['SYSTEM_SMTP_PASSWORD']
                ?? $_SERVER['SYSTEM_SMTP_PASSWORD']
                ?? (getenv('SYSTEM_SMTP_PASSWORD') ?: '')
            ),
            'from_email' => $targetEmail,
            'from_name'  => self::DEFAULT_FROM_NAME,
        ];
    }

    /** @return array<string, mixed>|null */
    private function probeSmtpServerTable(string $prefix): ?array
    {
        $table = SqlIdentifierValidator::quote($prefix . 'mod_mail_smtp_records');
        $sql = 'SELECT `id`, `host`, `port`, `security`, `username`, `password`, `from_email`, `from_name` '
            . "FROM {$table} WHERE `status` = 'active' AND `special_access` = 1 "
            . 'ORDER BY `is_default` DESC, `id` ASC LIMIT 1';
        try {
            $stmt = $this->pdo->prepare($sql);
            $row = false;
            if ($stmt !== false) {
                $stmt->execute([]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!is_array($row) || !isset($row['host']) || trim((string) $row['host']) === '') {
                return null;
            }
            $username = (string) ($row['username'] ?? '');

            return [
                'host'       => trim((string) $row['host']),
                'port'       => (int) ($row['port'] ?? 465),
                'encryption' => (string) ($row['security'] ?? 'ssl'),
                'username'   => $username,
                'password'   => $this->decryptSecret((string) ($row['password'] ?? '')),
                'from_email' => (string) (($row['from_email'] ?? '') !== '' ? $row['from_email'] : $username),
                'from_name'  => (string) (
                    ($row['from_name'] ?? '') !== '' ? $row['from_name'] : self::DEFAULT_FROM_NAME
                ),
            ];
        } catch (Exception $e) {
            error_log('[SystemMailSenderService] probeSmtpServerTable notice: ' . $e->getMessage());
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function probeMailboxConfig(string $prefix, string $targetEmail): ?array
    {
        $cols = '`id`, `email`, `from_name`, `username`, `password`, `smtp_host`, `smtp_port`, '
            . '`smtp_encryption`, `smtp_username`, `smtp_password`, `smtp_from_email`, `smtp_from_name`';
        $tbl = $prefix . 'mod_user_mailboxes_records';
        $result = null;

        try {
            $quotedTbl = SqlIdentifierValidator::quote($tbl);
            $sql = "SELECT {$cols} FROM {$quotedTbl} WHERE " . self::WHERE_ACTIVE_EMAIL . ' LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            $row = false;
            if ($stmt !== false) {
                $stmt->execute([':email' => $targetEmail]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (is_array($row)) {
                $rawPwd = (string) ($row['smtp_password'] ?? $row['password'] ?? '');
                $result = [
                    'host'       => (string) ($row['smtp_host'] ?? ''),
                    'port'       => (int) ($row['smtp_port'] ?? 465),
                    'encryption' => (string) ($row['smtp_encryption'] ?? 'ssl'),
                    'username'   => (string) ($row['smtp_username'] ?? $targetEmail),
                    'password'   => $this->decryptSecret($rawPwd),
                    'from_email' => (string) ($row['smtp_from_email'] ?? $row['email'] ?? $targetEmail),
                    'from_name'  => (string) ($row['smtp_from_name'] ?? $row['from_name'] ?? self::DEFAULT_FROM_NAME),
                ];
            }
        } catch (Exception $e) {
            error_log('[SystemMailSenderService] probeMailboxConfig notice: ' . $e->getMessage());
        }

        return $result;
    }

    private function decryptSecret(string $raw): string
    {
        if ($raw === '' || !$this->encryption->isEncrypted($raw)) {
            return $raw;
        }
        try {
            return $this->encryption->decrypt($raw);
        } catch (Exception $e) {
            error_log('[SystemMailSenderService] Secret decryption failed: ' . $e->getMessage());
            return '';
        }
    }

    /** @param array<string, mixed> $config */
    private function createSmtpTransport(array $config): TransportInterface
    {
        $host = (string) $config['host'];
        $port = (int) $config['port'];
        [$pinnedHost, $cleanHost] = $this->resolveSafeSmtpEndpoint($host, $port);
        $transport = new EsmtpTransport($pinnedHost, $port, strtolower((string) $config['encryption']) === 'ssl');
        $stream = $transport->getStream();
        if ($stream instanceof \Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream) {
            $stream->setStreamOptions([
                'ssl' => ['peer_name' => $cleanHost, 'SNI_enabled' => true, 'verify_peer' => true],
            ]);
        }
        $username = (string) $config['username'];
        if ($username !== '') {
            $transport->setUsername($username);
            $transport->setPassword((string) $config['password']);
        }

        return $transport;
    }

    /** @return array{0: string, 1: string} */
    private function resolveSafeSmtpEndpoint(string $host, int $port): array
    {
        $isPortAllowed = in_array($port, self::ALLOWED_SMTP_PORTS, true)
            || ($this->allowPrivateHosts && $port >= 1 && $port <= 65535);
        if (!$isPortAllowed) {
            throw new InvalidArgumentException(sprintf('Disallowed system SMTP server TCP port: %d.', $port));
        }

        $cleanHost = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        if ($cleanHost === '' || SsrfGuard::isCloudMetadataTarget($cleanHost)) {
            throw new InvalidArgumentException('SSRF protection blocked restricted system SMTP server host.');
        }

        try {
            $pinnedIp = SsrfGuard::resolveAndValidateHost($cleanHost, $this->allowPrivateHosts);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('SSRF protection blocked unresolvable or private system SMTP host.');
        }

        return [str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp, $cleanHost];
    }
}
