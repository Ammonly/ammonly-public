<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Analytics\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Analytics\Domain\Contract\GoogleTagSettingsProviderInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Tier-isolated SQL settings provider reading Google Tag / Tag Manager origins from `{prefix}core_settings_records`
 * across ANY tier (`panel`, `helpdesk`, `crm`, `shop`, or custom extension `Tier 5..N`).
 */
final class SqlTierGoogleTagSettingsProvider implements GoogleTagSettingsProviderInterface
{
    private string $prefix;
    private string $tierSlug;

    /** @var array<string, string>|null */
    private ?array $cache = null;

    /**
     * @param array<string, string> $overrides
     */
    public function __construct(
        private readonly ?PDO $pdo = null,
        ?AppTier $tier = null,
        ?string $tablePrefix = null,
        private readonly array $overrides = [],
    ) {
        $resolvedPrefix = $tablePrefix !== null && trim($tablePrefix) !== ''
            ? trim($tablePrefix)
            : ($tier?->prefix() ?? (new TierPrefixResolver(pdo: $pdo))->resolvePrefix());
        $this->prefix = rtrim($resolvedPrefix, '_') . '_';
        $resolvedTier = $tier ?? AppTier::tryFromPrefix($this->prefix);
        $this->tierSlug = $resolvedTier !== null ? $resolvedTier->value : rtrim($this->prefix, '_');
    }

    public function googleTagScriptBaseUrl(): string
    {
        return $this->readFirstNonEmpty(
            [
                $this->tierSlug . '.google_tag_script_base_url',
                'google_tag_script_base_url',
                'shop.google_tag_script_base_url',
            ],
            'AMMONLY_GOOGLE_TAG_SCRIPT_BASE_URL'
        );
    }

    public function googleTagConnectOrigins(): string
    {
        return $this->readFirstNonEmpty(
            [
                $this->tierSlug . '.google_tag_connect_origins',
                'google_tag_connect_origins',
                'shop.google_tag_connect_origins',
            ],
            'AMMONLY_GOOGLE_TAG_CONNECT_ORIGINS'
        );
    }

    /**
     * @param list<string> $keys
     */
    private function readFirstNonEmpty(array $keys, string $envKey): string
    {
        $settings = $this->loadSettings();
        foreach ($keys as $key) {
            $val = trim((string) ($settings[$key] ?? ''));
            if ($val !== '') {
                return $val;
            }
        }
        $envVal = $_SERVER[$envKey] ?? ($_ENV[$envKey] ?? getenv($envKey));

        return is_string($envVal) ? trim($envVal) : '';
    }

    /**
     * @return array<string, string>
     */
    private function loadSettings(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $table = $this->prefix . 'core_settings_records';
        $cols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];
        if ($this->pdo === null || !isset($cols['setting_key'], $cols['setting_value'])) {
            return $this->cache = $this->overrides;
        }

        $safeTable = SqlIdentifierValidator::quote($table);
        $whereAccess = isset($cols['special_access']) ? '`special_access` = 1 AND ' : '';
        $sql = "SELECT `setting_key`, `setting_value` FROM {$safeTable} WHERE {$whereAccess}"
            . "`setting_key` IN (:k1, 'google_tag_script_base_url', 'shop.google_tag_script_base_url', "
            . ":k2, 'google_tag_connect_origins', 'shop.google_tag_connect_origins')";

        $dbMap = [];
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':k1' => $this->tierSlug . '.google_tag_script_base_url',
                ':k2' => $this->tierSlug . '.google_tag_connect_origins',
            ]);
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                $key = (string) ($row['setting_key'] ?? '');
                if ($key !== '') {
                    $dbMap[$key] = trim((string) ($row['setting_value'] ?? ''));
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlTierGoogleTagSettingsProvider] loadSettings error: ' . $e->getMessage());
        }

        return $this->cache = array_merge($dbMap, $this->overrides);
    }
}
