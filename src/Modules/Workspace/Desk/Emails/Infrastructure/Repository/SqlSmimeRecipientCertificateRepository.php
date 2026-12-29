<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\EmailSpoofAndBidiGuard;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\SmimeCryptoService;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\SmimeRecipientCertificateRepositoryInterface;
use Exception;
use PDO;
use PDOStatement;

/**
 * Per-Tier S/MIME Recipient Public X.509 Certificate SQL Repository (`{prefix}mod_mail_smime_certs_records`).
 *
 * Automatically harvests verified incoming S/MIME signer certificates (`smime.p7s`) and stores
 * user-imported recipient PEM certificates scoped to `owner` for outbound `smime.p7m` encryption.
 */
final readonly class SqlSmimeRecipientCertificateRepository implements SmimeRecipientCertificateRepositoryInterface
{
    private ?PDO $pdo;

    public function __construct(
        ?PDO $pdo = null,
        private ?string $tablePrefix = null,
    ) {
        $this->pdo = $pdo ?? FallbackPdoResolver::resolveDefaultConnection();
    }

    /**
     * Validates and stores an X.509 public certificate PEM for `$ownerUserId`.
     */
    public function storeCertificate(
        int $ownerUserId,
        string $rawPem,
        ?string $emailOverride = null,
        bool $allowOverwrite = true,
        bool $requireCertEmailMatch = false,
    ): bool {
        if ($this->pdo === null || $ownerUserId <= 0 || trim($rawPem) === '' || !function_exists('openssl_x509_read')) {
            return false;
        }
        $cleanPem = '';
        $certRes = @openssl_x509_read($rawPem);
        if ($certRes === false || @openssl_x509_export($certRes, $cleanPem) !== true || trim($cleanPem) === '') {
            return false;
        }
        $fingerprint = (string) (@openssl_x509_fingerprint($certRes, 'sha256') ?: hash('sha256', $cleanPem));
        [$certEmail, $cn, $authorizedEmails] = $this->extractCertificateSubject($cleanPem);
        $rawTargetEmail = ($emailOverride !== null && trim($emailOverride) !== '') ? $emailOverride : $certEmail;
        $email = $this->normalizeEmail($rawTargetEmail);
        $emailAllowed = $email !== '' && (!$requireCertEmailMatch || in_array($email, $authorizedEmails, true));

        return $emailAllowed
            && $this->upsertCertificateRow($ownerUserId, $email, $fingerprint, $cn, $cleanPem, $allowOverwrite);
    }

    /** @return array{0: string, 1: ?string, 2: list<string>} */
    private function extractCertificateSubject(string $cleanPem): array
    {
        $parsed = @openssl_x509_parse($cleanPem);
        $parsedArr = is_array($parsed) ? $parsed : [];
        $subject = is_array($parsedArr['subject'] ?? null) ? $parsedArr['subject'] : [];
        $authorized = SmimeCryptoService::extractAuthorizedEmailsFromParsedCert($parsedArr);
        $email = $authorized[0] ?? (is_string($subject['emailAddress'] ?? null) ? $subject['emailAddress'] : '');
        $cn = is_string($subject['CN'] ?? null) ? mb_substr(trim($subject['CN']), 0, 190) : null;

        return [$email, $cn, $authorized];
    }

    /**
     * Resolves stored public X.509 certificates (`email => cert_pem`) for a list of recipients.
     *
     * @param list<string> $rawRecipients
     * @return array<string, string>
     */
    public function findCertificatesForRecipients(int $ownerUserId, array $rawRecipients): array
    {
        $emails = [];
        foreach ($rawRecipients as $raw) {
            $norm = $this->normalizeEmail($raw);
            if ($norm !== '') {
                $emails[$norm] = true;
            }
        }
        if ($this->pdo === null || $ownerUserId <= 0 || $emails === []) {
            return [];
        }

        $placeholders = [];
        $params = [':owner' => $ownerUserId];
        foreach (array_keys($emails) as $idx => $addr) {
            $ph = ':e' . $idx;
            $placeholders[] = $ph;
            $params[$ph] = $addr;
        }

        $map = [];
        try {
            $table = SqlIdentifierValidator::quote($this->resolveTableName());
            $sql = "SELECT `email`, `cert_pem` FROM {$table} "
                . 'WHERE `owner` = :owner AND `special_access` = 1 AND `email` IN ('
                . implode(', ', $placeholders) . ')';
            $stmt = $this->pdo->prepare($sql);
            if ($stmt instanceof PDOStatement && $stmt->execute($params)) {
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $e = strtolower(trim((string) ($row['email'] ?? '')));
                    $pem = trim((string) ($row['cert_pem'] ?? ''));
                    if ($e !== '' && $pem !== '') {
                        $map[$e] = $pem;
                    }
                }
            }
        } catch (Exception $e) {
            error_log('[SqlSmimeRecipientCertificateRepository] Lookup failed: ' . $e->getMessage());
        }

        return $map;
    }

    private function upsertCertificateRow(
        int $ownerUserId,
        string $email,
        string $fingerprint,
        ?string $cn,
        string $cleanPem,
        bool $allowOverwrite = true,
    ): bool {
        if ($this->pdo === null) {
            return false;
        }
        $saved = false;
        try {
            $table = SqlIdentifierValidator::quote($this->resolveTableName());
            $chk = $this->pdo->prepare(
                "SELECT `id`, `fingerprint`, `special_access` FROM {$table} "
                . 'WHERE `owner` = :owner AND `email` = :email LIMIT 1'
            );
            $hasExisting = $chk instanceof PDOStatement
                && $chk->execute([':owner' => $ownerUserId, ':email' => $email]);
            $existingRow = $hasExisting ? $chk->fetch(PDO::FETCH_ASSOC) : false;
            $existingId = is_array($existingRow) ? (int) ($existingRow['id'] ?? 0) : 0;

            if ($existingId > 0) {
                $existingFp = is_array($existingRow) ? trim((string) ($existingRow['fingerprint'] ?? '')) : '';
                $existingActive = is_array($existingRow) && (int) ($existingRow['special_access'] ?? 0) === 1;
                $overwriteBlocked = !$allowOverwrite
                    && $existingActive
                    && $existingFp !== ''
                    && !hash_equals($existingFp, $fingerprint);
                if ($overwriteBlocked) {
                    return false;
                }
                $upd = $this->pdo->prepare(
                    "UPDATE {$table} SET `fingerprint` = :fp, `subject_cn` = :cn, `cert_pem` = :pem, "
                    . '`special_access` = 1 WHERE `id` = :id AND `owner` = :owner'
                );
                $saved = $upd instanceof PDOStatement && $upd->execute([
                    ':fp' => $fingerprint, ':cn' => $cn, ':pem' => $cleanPem,
                    ':id' => $existingId, ':owner' => $ownerUserId,
                ]);
            } else {
                $ins = $this->pdo->prepare(
                    "INSERT INTO {$table} (`email`, `fingerprint`, `subject_cn`, `cert_pem`, "
                    . '`owner`, `created_by`, `special_access`) '
                    . 'VALUES (:email, :fp, :cn, :pem, :owner, :created_by, 1)'
                );
                $saved = $ins instanceof PDOStatement && $ins->execute([
                    ':email' => $email, ':fp' => $fingerprint, ':cn' => $cn,
                    ':pem' => $cleanPem, ':owner' => $ownerUserId, ':created_by' => $ownerUserId,
                ]);
            }
        } catch (Exception $e) {
            error_log('[SqlSmimeRecipientCertificateRepository] Store failed: ' . $e->getMessage());
        }

        return $saved;
    }

    private function resolveTableName(): string
    {
        $prefix = $this->tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();

        return $prefix . 'mod_mail_smime_certs_records';
    }

    private function normalizeEmail(string $raw): string
    {
        $trimmed = trim($raw);
        if (preg_match('/<([^>]+)>/', $trimmed, $m) === 1) {
            $trimmed = trim($m[1]);
        }
        $normalized = (new EmailSpoofAndBidiGuard())->normalizeAddressForTransport($trimmed);
        $candidate = $normalized !== '' ? $normalized : $trimmed;
        $lower = strtolower(trim($candidate));

        return filter_var($lower, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false ? $lower : '';
    }
}
