<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Renders self-documented, OPcache-friendly PHP configuration files for `config/settings/`.
 *
 * Every rendered file embeds the `AMMONLY_APP` HTTP 403 runtime guard and documents
 * each configuration variable inline so administrators can inspect or repair instances safely.
 *
 * @package App\Shared\Infrastructure\Config
 */
final class InstanceConfigTemplateRenderer
{
    private const string OPEN_RETURN_ARRAY = "return [\n";
    private const string CLOSE_ARRAY = "    ],\n";

    /**
     * Renders `config/settings/database.php` with primary SQL credentials and optional per-tier SQL accounts.
     *
     * @param array<string, mixed>               $dbConfig    Primary database connection parameters.
     * @param array<string, array<string, mixed>> $tierDbMap   Optional per-tier SQL credential overrides.
     * @param array<string, mixed>|null          $schemaAdmin Optional privileged DDL/GRANT SQL account (Panel only).
     */
    public function renderDatabaseConfig(array $dbConfig, array $tierDbMap = [], ?array $schemaAdmin = null): string
    {
        $host = var_export((string) ($dbConfig['host'] ?? '127.0.0.1'), true);
        $port = (int) ($dbConfig['port'] ?? 3306);
        $dbname = var_export((string) ($dbConfig['dbname'] ?? 'ammonly_dev'), true);
        $username = var_export((string) ($dbConfig['username'] ?? 'root'), true);
        $password = var_export((string) ($dbConfig['password'] ?? ''), true);
        $charset = var_export((string) ($dbConfig['charset'] ?? 'utf8mb4'), true);
        $prefix = var_export((string) ($dbConfig['table_prefix'] ?? AppTier::from('panel')->prefix()), true);
        $tiersBlock = $this->renderTierDbMap($tierDbMap);
        $effectiveSchemaAdmin = $schemaAdmin
            ?? (is_array($dbConfig['schema_admin'] ?? null) ? $dbConfig['schema_admin'] : []);
        $schemaAdminBlock = $this->renderSchemaAdminBlock($effectiveSchemaAdmin);

        return $this->renderHeader('Database connection settings and optional per-tier SQL accounts.')
            . self::OPEN_RETURN_ARRAY
            . "    'db' => [\n"
            . "        // MariaDB/MySQL server hostname or IP address (env override: DB_HOST).\n"
            . "        'host' => {$host},\n"
            . "        // MariaDB/MySQL TCP port number (env override: DB_PORT).\n"
            . "        'port' => {$port},\n"
            . "        // Unified single-database schema name shared across tiers (env override: DB_NAME).\n"
            . "        'dbname' => {$dbname},\n"
            . "        // Primary SQL username for the active tier on this node (env override: DB_USER).\n"
            . "        'username' => {$username},\n"
            . "        // Password for the primary SQL username (env override: DB_PASS).\n"
            . "        'password' => {$password},\n"
            . "        // Connection character set; must remain 'utf8mb4' (collation: utf8mb4_unicode_ci).\n"
            . "        'charset' => {$charset},\n"
            . "        // Default table prefix for this instance ('p_', 'h_', 'c_', or 's_'; env: TABLE_PREFIX).\n"
            . "        'table_prefix' => {$prefix},\n"
            . "        // Optional per-tier least-privilege SQL accounts ('panel', 'helpdesk', 'crm', 'shop')\n"
            . "        // used when multiple tiers share one installation directory on a single server.\n"
            . "        'tiers' => {$tiersBlock},\n"
            . "        // Dedicated Panel-only DDL/GRANT SQL account ('usr_schema_admin'); empty on non-Panel nodes.\n"
            . "        'schema_admin' => {$schemaAdminBlock},\n"
            . self::CLOSE_ARRAY
            . "];\n";
    }

    /**
     * Renders `config/settings/security.php` containing cryptographic keys and rotation history.
     *
     * @param string                $appKey          256-bit hex master cryptographic key.
     * @param list<string>          $previousKeys    Retired master keys kept for AES-256-GCM decryption.
     * @param array<string, string> $tierKeys        Optional explicit per-tier HMAC-SHA256 signing secrets.
     * @param string                $actorPrivateKey Optional Panel-only Ed25519 private seed (base64, '' on workers).
     * @param string                $actorPublicKey  Optional Panel Ed25519 public key (base64, shared across tiers).
     */
    public function renderSecurityConfig(
        string $appKey,
        array $previousKeys = [],
        array $tierKeys = [],
        string $actorPrivateKey = '',
        string $actorPublicKey = '',
    ): string {
        $exportedAppKey = var_export($appKey, true);
        $exportedPrev = $this->renderStringList($previousKeys, 8);
        $exportedTierKeys = $this->renderStringMap($tierKeys, 8);
        $exportedActorPriv = var_export($actorPrivateKey, true);
        $exportedActorPub = var_export($actorPublicKey, true);

        return $this->renderHeader('Instance cryptographic master key, key rotation ring, and tier signing secrets.')
            . self::OPEN_RETURN_ARRAY
            . "    // 256-bit (64 hex chars) master secret used via HKDF-SHA256 for AES-256-GCM field encryption,\n"
            . "    // MFA tickets, audit HMAC chains, Gatekeeper links, RSVP, cart, and order tokens (env: APP_KEY).\n"
            . "    'app_key' => {$exportedAppKey},\n\n"
            . "    // Ordered list of retired 'app_key' values accepted during decryption for zero-downtime rotation\n"
            . "    // while new writes re-encrypt under 'app_key' (env override: comma-separated APP_PREVIOUS_KEYS).\n"
            . "    'previous_keys' => {$exportedPrev},\n\n"
            . "    // Optional explicit HMAC-SHA256 inter-tier signing secrets keyed by tier ('panel', 'helpdesk',\n"
            . "    // 'crm', 'shop'). Empty uses HKDF-SHA256 subkeys (env: AMMONLY_TIER_KEY_*).\n"
            . "    'tier_keys' => {$exportedTierKeys},\n\n"
            . "    // Asymmetric Ed25519 Panel actor-token private seed (base64); empty ('') on worker tiers.\n"
            . "    'actor_private_key' => {$exportedActorPriv},\n\n"
            . "    // Asymmetric Ed25519 Panel actor-token public key (base64) verified by all tiers.\n"
            . "    'actor_public_key' => {$exportedActorPub},\n"
            . "];\n";
    }

    /**
     * Renders `config/settings/api.php` containing internal API token, base URL, and trusted domains.
     *
     * @param string                $systemApiToken 256-bit hex Bearer token for internal/inter-tier API calls.
     * @param string                $baseUrl        Optional canonical public base URL of this installation.
     * @param list<string>          $allowedDomains Trusted hostnames accepted by TrustedDomainService.
     * @param array<string, string> $tierUrls       Optional base URLs of tiers hosted on external servers.
     */
    public function renderApiConfig(
        string $systemApiToken,
        string $baseUrl = '',
        array $allowedDomains = [],
        array $tierUrls = []
    ): string {
        $exportedToken = var_export($systemApiToken, true);
        $exportedBaseUrl = var_export($baseUrl, true);
        $exportedAllowed = $this->renderStringList($allowedDomains, 12);
        $exportedTiers = $this->renderStringMap($tierUrls, 12);

        return $this->renderHeader('System REST API Bearer authentication, canonical URLs, and trusted hostnames.')
            . self::OPEN_RETURN_ARRAY
            . "    // 256-bit (64 hex chars) Bearer token authenticating internal sub-requests and cross-tier\n"
            . "    // synchronization calls processed by ApiTokenMiddleware (env override: SYSTEM_API_TOKEN).\n"
            . "    'system_api_token' => {$exportedToken},\n\n"
            . "    'domains' => [\n"
            . "        // Canonical external base URL without trailing slash (e.g. 'https://app.example.com';\n"
            . "        // env override: APP_BASE_URL). Leave '' to resolve dynamically from trusted HTTP request.\n"
            . "        'base_url' => {$exportedBaseUrl},\n"
            . "        // Trusted hostnames for reset links and Host validation (env: ALLOWED_DOMAINS).\n"
            . "        'allowed' => {$exportedAllowed},\n"
            . "        // Optional external base URLs per tier ('panel', 'helpdesk', 'crm', 'shop') when tiers run\n"
            . "        // on separate hosts/domains (env overrides: AMMONLY_PANEL_URL, AMMONLY_CRM_URL, etc.).\n"
            . "        'tiers' => {$exportedTiers},\n"
            . self::CLOSE_ARRAY
            . "];\n";
    }

    /**
     * Renders `config/settings/integrations.php` containing bootstrap external service endpoints.
     *
     * @param array<string, mixed> $maps    Map server URLs and API key.
     * @param array<string, mixed> $mail    Default IMAP/SMTP bootstrap parameters.
     * @param string               $updKey  Optional fallback public key override for signed updates.
     */
    public function renderIntegrationsConfig(array $maps = [], array $mail = [], string $updKey = ''): string
    {
        $tileUrl = var_export((string) ($maps['tile_url'] ?? ''), true);
        $geoUrl = var_export((string) ($maps['geocoding_url'] ?? ''), true);
        $mapApiUrl = var_export((string) ($maps['api_url'] ?? ''), true);
        $mapApiKey = var_export((string) ($maps['api_key'] ?? ''), true);

        $srv = is_array($mail['server'] ?? null) ? $mail['server'] : [];
        $mailHost = var_export((string) ($srv['host'] ?? ''), true);
        $imapPort = (int) ($srv['imap_port'] ?? 993);
        $imapEnc = var_export((string) ($srv['imap_encryption'] ?? 'ssl'), true);
        $smtpPort = (int) ($srv['smtp_port'] ?? 465);
        $smtpEnc = var_export((string) ($srv['smtp_encryption'] ?? 'ssl'), true);
        $mailPass = var_export((string) ($mail['default_password'] ?? ''), true);
        $exportedUpdKey = var_export($updKey, true);

        return $this->renderHeader('Bootstrap external integration endpoints (Maps, Mail IMAP/SMTP, Updater).')
            . self::OPEN_RETURN_ARRAY
            . "    'maps' => [\n"
            . "        // Raster/vector map tile URL template; '' disables map tiles with zero outbound calls.\n"
            . "        'tile_url' => {$tileUrl},\n"
            . "        // Forward and reverse geocoding service base URL; '' disables geocoding safely.\n"
            . "        'geocoding_url' => {$geoUrl},\n"
            . "        // Ammonly Maps API base URL (env override: AMMONLY_MAP_API_URL).\n"
            . "        'api_url' => {$mapApiUrl},\n"
            . "        // Private API authentication key for Ammonly Maps (env override: AMMONLY_MAP_API_KEY).\n"
            . "        'api_key' => {$mapApiKey},\n"
            . self::CLOSE_ARRAY
            . "    'mail' => [\n"
            . "        'server' => [\n"
            . "            // Default mail server hostname for initial mailbox provisioning.\n"
            . "            'host' => {$mailHost},\n"
            . "            // Default IMAP port (standard 993 for implicit SSL/TLS).\n"
            . "            'imap_port' => {$imapPort},\n"
            . "            // Default IMAP transport security ('ssl', 'tls', or '').\n"
            . "            'imap_encryption' => {$imapEnc},\n"
            . "            // Default SMTP submission port (standard 465 for SSL/TLS or 587 for STARTTLS).\n"
            . "            'smtp_port' => {$smtpPort},\n"
            . "            // Default SMTP transport security ('ssl', 'tls', or '').\n"
            . "            'smtp_encryption' => {$smtpEnc},\n"
            . "        ],\n"
            . "        // Optional bootstrap password encrypted via AES-256-GCM during initial setup.\n"
            . "        'default_password' => {$mailPass},\n"
            . "        // Optional list of initial mailbox definitions to provision during installation.\n"
            . "        'accounts' => [],\n"
            . self::CLOSE_ARRAY
            . "    'updater' => [\n"
            . "        // Optional Ed25519 public key override (env: AMMONLY_UPDATE_PUBLIC_KEY).\n"
            . "        'public_key' => {$exportedUpdKey},\n"
            . self::CLOSE_ARRAY
            . "];\n";
    }

    /**
     * Renders `config/settings/installed.php` recording installation lock and instance metadata.
     *
     * Note: Installed system version is intentionally NOT stored here; `{prefix}core_system_version`
     * in the database is the sole Single Source of Truth for system version and update history.
     *
     * @param bool         $installed      Whether installation has completed (`true` unlocks HTTP traffic).
     * @param string       $profile        Primary tier profile of this instance (`panel`, `helpdesk`, `crm`, `shop`).
     * @param list<string> $installedTiers List of tiers initialized on this installation node.
     * @param string       $installedAt    ISO-8601 installation completion timestamp.
     */
    public function renderInstalledConfig(
        bool $installed,
        string $profile,
        array $installedTiers,
        string $installedAt = ''
    ): string {
        $boolCode = $installed ? 'true' : 'false';
        $exportedProfile = var_export($profile, true);
        $exportedTiers = $this->renderStringList($installedTiers, 8);
        $exportedAt = var_export($installedAt, true);

        return $this->renderHeader('Installation lock and initialized tier metadata.')
            . self::OPEN_RETURN_ARRAY
            . "    // Master installation lock: true unlocks HTTP routing and blocks accidental bin/install re-runs.\n"
            . "    'installed' => {$boolCode},\n"
            . "    // Primary architectural tier served by this node ('panel', 'helpdesk', 'crm', or 'shop').\n"
            . "    'profile' => {$exportedProfile},\n"
            . "    // All architectural tiers initialized within this application directory.\n"
            . "    'installed_tiers' => {$exportedTiers},\n"
            . "    // ISO-8601 timestamp when the installation completed.\n"
            . "    'installed_at' => {$exportedAt},\n"
            . "];\n";
    }

    private function renderHeader(string $summary): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\n"
            . "/**\n * {$summary}\n *\n"
            . " * @license For full copyright and license information, please see the LICENSE.md file.\n */\n\n"
            . "defined('AMMONLY_APP') || (http_response_code(403) && exit('Direct script access is forbidden.'));\n\n";
    }

    /**
     * @param array<string, array<string, mixed>> $tierDbMap
     */
    private function renderTierDbMap(array $tierDbMap): string
    {
        if ($tierDbMap === []) {
            return '[]';
        }

        $lines = ["[\n"];
        foreach ($tierDbMap as $tierKey => $cfg) {
            $exportedTier = var_export((string) $tierKey, true);
            $lines[] = "            {$exportedTier} => [\n";
            foreach (['host', 'port', 'dbname', 'username', 'password', 'charset', 'table_prefix'] as $field) {
                if (!array_key_exists($field, $cfg)) {
                    continue;
                }
                $val = $field === 'port' ? (string) ((int) $cfg[$field]) : var_export((string) $cfg[$field], true);
                $lines[] = "                '{$field}' => {$val},\n";
            }
            $lines[] = "            ],\n";
        }
        $lines[] = '        ]';

        return implode('', $lines);
    }

    /**
     * @param array<string, mixed> $schemaAdmin
     */
    private function renderSchemaAdminBlock(array $schemaAdmin): string
    {
        $username = trim((string) ($schemaAdmin['username'] ?? ''));
        if ($schemaAdmin === [] || $username === '') {
            return '[]';
        }

        $lines = ["[\n"];
        foreach (['host', 'port', 'dbname', 'username', 'password', 'charset'] as $field) {
            if (!array_key_exists($field, $schemaAdmin)) {
                continue;
            }
            $val = $field === 'port'
                ? (string) ((int) $schemaAdmin[$field])
                : var_export((string) $schemaAdmin[$field], true);
            $lines[] = "            '{$field}' => {$val},\n";
        }
        $lines[] = '        ]';

        return implode('', $lines);
    }

    /**
     * @param list<string> $items
     */
    private function renderStringList(array $items, int $indent): string
    {
        if ($items === []) {
            return '[]';
        }

        $pad = str_repeat(' ', $indent);
        $closePad = str_repeat(' ', max(0, $indent - 4));
        $out = "[\n";
        foreach ($items as $item) {
            $out .= $pad . var_export((string) $item, true) . ",\n";
        }

        return $out . $closePad . ']';
    }

    /**
     * @param array<string, string> $map
     */
    private function renderStringMap(array $map, int $indent): string
    {
        if ($map === []) {
            return '[]';
        }

        $pad = str_repeat(' ', $indent);
        $closePad = str_repeat(' ', max(0, $indent - 4));
        $out = "[\n";
        foreach ($map as $key => $val) {
            $out .= $pad . var_export((string) $key, true) . ' => ' . var_export((string) $val, true) . ",\n";
        }

        return $out . $closePad . ']';
    }
}
