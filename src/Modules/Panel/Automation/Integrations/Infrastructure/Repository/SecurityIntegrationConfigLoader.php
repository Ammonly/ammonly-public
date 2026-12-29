<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Encryption\FieldEncryptionException;
use App\Core\Security\Encryption\FieldEncryptionService;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Loads active security integration configurations (`#80 integrations`) and trusted local
 * mail-server `authserv-id` hostnames (`#53 mail_servers`) for `EmailSecurityScanner`.
 */
final readonly class SecurityIntegrationConfigLoader
{
    public function __construct(
        private PDO|ConnectionInterface|null $db = null,
        private ?EncryptionServiceInterface $encryption = null,
    ) {
    }

    /**
     * @return array<string, array{api_key: string|null, api_url: mixed, config: array<string, mixed>}>
     */
    public function loadActiveIntegrations(): array
    {
        if ($this->db === null) {
            return [];
        }

        try {
            $tbl = $this->resolveActiveTier()->moduleTable('integrations');
            $sql = "SELECT `driver`, `api_key`, `api_url`, `config_parameters` FROM `{$tbl}` "
                . "WHERE `status` = 'active' AND `special_access` = 1";
            $rows = $this->fetchRows($sql);

            $map = [];
            foreach ($rows as $row) {
                $driver = (string) ($row['driver'] ?? '');
                if ($driver === '') {
                    continue;
                }
                $config = $this->decodeConfig($row['config_parameters'] ?? null);
                if (!empty($row['api_url']) && empty($config['api_url'])) {
                    $config['api_url'] = (string) $row['api_url'];
                }
                $map[$driver] = [
                    'api_key' => $this->resolveApiKey($row['api_key'] ?? null),
                    'api_url' => $row['api_url'] ?? null,
                    'config'  => $config,
                ];
            }

            return $map;
        } catch (Exception $e) {
            error_log('Failed to load active security integrations: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Resolves configured receiving mail server hostnames (`#53 mail_servers`) trusted to stamp
     * `Authentication-Results` headers.
     *
     * @return list<string>
     */
    public function loadTrustedMailServerHosts(): array
    {
        $tier = $this->resolveActiveTier();
        $hosts = [];
        $configured = RuntimeSettingResolver::getString(
            'mail.trusted_authserv_ids',
            $this->extractPdo(),
            $tier->prefix(),
            ''
        );
        foreach (explode(',', $configured) as $entry) {
            $clean = strtolower(trim($entry));
            if ($clean !== '') {
                $hosts[] = $clean;
            }
        }
        if ($this->db === null) {
            return array_values(array_unique($hosts));
        }

        try {
            $tbl = $tier->moduleTable('mail_servers');
            $sql = "SELECT `imap_host`, `smtp_host` FROM `{$tbl}` WHERE `special_access` = 1";
            $rows = $this->fetchRows($sql);
            foreach ($rows as $row) {
                foreach (['imap_host', 'smtp_host'] as $col) {
                    $h = strtolower(trim((string) ($row[$col] ?? '')));
                    if ($h !== '') {
                        $hosts[] = $h;
                    }
                }
            }
        } catch (Exception $e) {
            error_log('[SecurityIntegrationConfigLoader] Mail server hosts lookup failed: ' . $e->getMessage());
        }

        return array_values(array_unique($hosts));
    }

    /**
     * Loads an active OAuth 2.0 integration record (`#80 integrations`) by explicit ID or fallback `oauth2` driver.
     *
     * @return array{
     *     id: int,
     *     client_id: string,
     *     client_secret: string,
     *     token_url: string,
     *     authorize_url: string,
     *     redirect_uri: string,
     *     scopes: string
     * }|null
     */
    public function loadOAuthIntegrationById(?int $integrationId = null): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $result = null;
        try {
            $tbl = $this->resolveActiveTier()->moduleTable('integrations');
            $row = $this->fetchOAuthRow($tbl, $integrationId);
            if ($row !== null) {
                $config = $this->decodeConfig($row['config_parameters'] ?? null);
                $tokenUrl = trim((string) ($config['token_url'] ?? $row['api_url'] ?? ''));
                $clientId = trim((string) ($config['client_id'] ?? ''));
                $secret = $this->resolveApiKey($row['api_key'] ?? ($config['client_secret'] ?? null)) ?? '';
                if ($tokenUrl !== '' && $clientId !== '') {
                    $result = [
                        'id'            => (int) ($row['id'] ?? 0),
                        'client_id'     => $clientId,
                        'client_secret' => $secret,
                        'token_url'     => $tokenUrl,
                        'authorize_url' => trim((string) ($config['authorize_url'] ?? '')),
                        'redirect_uri'  => trim((string) ($config['redirect_uri'] ?? '')),
                        'scopes'        => trim((string) ($config['scopes'] ?? '')),
                    ];
                }
            }
        } catch (Exception $e) {
            error_log('[SecurityIntegrationConfigLoader] OAuth integration lookup failed: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * Loads an active Mail Server Password Change HTTP API integration (`#80 integrations`) on the Panel tier.
     *
     * @return array{
     *     id: int,
     *     api_url: string,
     *     api_key: string,
     *     config: array<string, mixed>
     * }|null
     */
    public function loadMailPasswordApiIntegrationById(?int $integrationId = null): ?array
    {
        if ($this->db === null) {
            return null;
        }
        try {
            $tbl = AppTier::from('panel')->moduleTable('integrations');
            $row = $this->fetchDriverOrIdRow($tbl, 'mail_password_api', $integrationId);
            if ($row !== null) {
                $config = $this->decodeConfig($row['config_parameters'] ?? null);
                $apiUrl = trim((string) ($row['api_url'] ?? ($config['api_url'] ?? '')));
                $apiKey = $this->resolveApiKey($row['api_key'] ?? ($config['api_key'] ?? null)) ?? '';
                if ($apiUrl !== '') {
                    return [
                        'id'      => (int) ($row['id'] ?? 0),
                        'api_url' => $apiUrl,
                        'api_key' => $apiKey,
                        'config'  => $config,
                    ];
                }
            }
        } catch (Exception $e) {
            error_log('[SecurityIntegrationConfigLoader] Mail password integration lookup failed: ' . $e->getMessage());
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function fetchDriverOrIdRow(string $table, string $driver, ?int $integrationId): ?array
    {
        if ($integrationId === null || $integrationId <= 0) {
            $rows = $this->fetchRows(
                "SELECT `id`, `api_key`, `api_url`, `config_parameters` FROM `{$table}` "
                . "WHERE `driver` = '{$driver}' AND `status` = 'active' AND `special_access` = 1 "
                . 'ORDER BY `id` ASC LIMIT 1'
            );
            return $rows[0] ?? null;
        }

        $sql = "SELECT `id`, `api_key`, `api_url`, `config_parameters` FROM `{$table}` "
            . "WHERE `id` = :id AND `driver` = :driver AND `status` = 'active' AND `special_access` = 1 LIMIT 1";
        $params = [':id' => $integrationId, ':driver' => $driver];
        $fetched = false;
        if ($this->db instanceof PDO) {
            $stmt = $this->db->prepare($sql);
            $fetched = ($stmt instanceof PDOStatement && $stmt->execute($params))
                ? $stmt->fetch(PDO::FETCH_ASSOC)
                : false;
        } elseif ($this->db instanceof ConnectionInterface) {
            $fetched = $this->db->createCommand($sql, $params)->queryOne();
        }

        return is_array($fetched) ? $fetched : null;
    }

    /** @return array<string, mixed>|null */
    private function fetchOAuthRow(string $table, ?int $integrationId): ?array
    {
        if ($integrationId === null || $integrationId <= 0) {
            $rows = $this->fetchRows(
                "SELECT `id`, `api_key`, `api_url`, `config_parameters` FROM `{$table}` "
                . "WHERE `driver` = 'oauth2' AND `status` = 'active' AND `special_access` = 1 ORDER BY `id` ASC LIMIT 1"
            );
            return $rows[0] ?? null;
        }

        $sql = "SELECT `id`, `api_key`, `api_url`, `config_parameters` FROM `{$table}` "
            . "WHERE `id` = :id AND `status` = 'active' AND `special_access` = 1 LIMIT 1";
        $row = null;
        if ($this->db instanceof PDO) {
            $stmt = $this->db->prepare($sql);
            $fetched = ($stmt instanceof PDOStatement && $stmt->execute([':id' => $integrationId]))
                ? $stmt->fetch(PDO::FETCH_ASSOC)
                : false;
            $row = is_array($fetched) ? $fetched : null;
        } elseif ($this->db instanceof ConnectionInterface) {
            $fetched = $this->db->createCommand($sql, [':id' => $integrationId])->queryOne();
            $row = is_array($fetched) ? $fetched : null;
        }

        return $row;
    }

    public function extractPdo(): ?PDO
    {
        return $this->db instanceof PDO ? $this->db : null;
    }

    private function resolveActiveTier(): AppTier
    {
        $pdo = $this->extractPdo();
        $preferred = (new TierPrefixResolver(pdo: $pdo))->resolveTier();
        if ($pdo !== null && ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite') {
            $ordered = [$preferred];
            foreach (AppTier::cases() as $tierCase) {
                if ($tierCase !== $preferred) {
                    $ordered[] = $tierCase;
                }
            }
            foreach ($ordered as $cand) {
                $stmt = $pdo->prepare(
                    "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name IN (:t1, :t2) LIMIT 1"
                );
                if ($stmt !== false && $stmt->execute([
                    ':t1' => $cand->moduleTable('integrations'),
                    ':t2' => $cand->moduleTable('mail_servers'),
                ]) && $stmt->fetchColumn() !== false) {
                    return $cand;
                }
            }
        }

        return $preferred;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchRows(string $sql): array
    {
        if ($this->db instanceof PDO) {
            $stmt = $this->db->query($sql);
            return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        }
        if ($this->db instanceof ConnectionInterface) {
            return $this->db->createCommand($sql)->queryAll();
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeConfig(mixed $raw): array
    {
        if (!empty($raw) && is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    private function resolveApiKey(mixed $rawKey): ?string
    {
        $trimmed = is_string($rawKey) ? trim($rawKey) : '';
        if ($trimmed === '') {
            return null;
        }
        if (FieldEncryptionService::isEncrypted($trimmed)) {
            return $this->decryptFieldEnvelope($trimmed);
        }

        $isEnvelope = str_starts_with($trimmed, 'enc:v1:') || str_starts_with($trimmed, 'enc:v2:');

        return $isEnvelope ? $this->decryptAesEnvelope($trimmed) : $trimmed;
    }

    private function decryptFieldEnvelope(string $trimmed): ?string
    {
        try {
            return FieldEncryptionService::decrypt($trimmed);
        } catch (FieldEncryptionException $e) {
            error_log('[SecurityIntegrationConfigLoader] Field decrypt error: ' . $e->getMessage());
            return null;
        }
    }

    private function decryptAesEnvelope(string $trimmed): ?string
    {
        try {
            $service = $this->encryption ?? AesGcmEncryptionService::fromEnvironment();
            $decrypted = $service->isEncrypted($trimmed) ? $service->decrypt($trimmed) : $trimmed;
            return $decrypted !== '' ? $decrypted : null;
        } catch (EncryptionException | InvalidArgumentException $e) {
            error_log('[SecurityIntegrationConfigLoader] AES-GCM decrypt error: ' . $e->getMessage());
            return null;
        }
    }
}
