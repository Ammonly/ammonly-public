<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Infrastructure;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Sso\Domain\Model\SsoLinkPolicy;
use App\Core\Security\Sso\Domain\Model\SsoMfaPolicy;
use App\Core\Security\Sso\Domain\Model\SsoProtocol;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Core\Security\Sso\Domain\Repository\SsoProviderRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Time\Domain\Contract\NtpTimeSyncServiceInterface;
use App\Shared\Utils\JsonArrayHelper;
use PDO;
use PDOException;

/**
 * Multi-tier SQL repository for SSO Identity Providers with AES-256-GCM secret encryption.
 */
final readonly class SqlSsoProviderRepository implements SsoProviderRepositoryInterface
{
    private const string SELECT_COLS = '`id`, `tier_id`, `slug`, `protocol`, `display_name`, `icon_class`, '
        . '`issuer_url`, `discovery_url`, `authorization_endpoint`, `token_endpoint`, `userinfo_endpoint`, '
        . '`end_session_endpoint`, `jwks_uri`, `jwks_cache_json`, `jwks_cached_at`, `client_id`, '
        . '`client_secret_encrypted`, `saml_entity_id`, `saml_sso_url`, `saml_slo_url`, `saml_x509_cert`, '
        . '`sp_entity_id`, `sp_x509_cert`, `sp_signing_key_encrypted`, `scopes_json`, `attribute_mapping_json`, '
        . '`group_profile_mapping_json`, `allowed_domains_json`, `jit_enabled`, `link_policy`, `mfa_policy`, '
        . '`default_profile_id`, `default_access_id`, `default_structure_id`, `sort_order`, `special_access`';
    private const string SELECT_CLAUSE = 'SELECT ' . self::SELECT_COLS;
    private const string UTC_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private AppTier $tier;
    private string $table;
    private EncryptionServiceInterface $encryption;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?EncryptionServiceInterface $encryption = null,
        private ?NtpTimeSyncServiceInterface $ntpClock = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tier = AppTier::tryFromPrefix($resolvedPrefix) ?? AppTier::from('panel');
        $this->table = $this->tier->prefix() . 'mod_sso_providers';
        $this->encryption = $encryption ?? new AesGcmEncryptionService();
    }

    /** {@inheritdoc} */
    public function findActiveProviders(): array
    {
        $sql = self::SELECT_CLAUSE . " FROM `{$this->table}` "
            . 'WHERE `special_access` = 1 ORDER BY `sort_order` ASC, `id` ASC';

        try {
            $stmt = $this->pdo->query($sql);
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

            return array_map(fn(array $r): SsoProviderConfig => $this->hydrateRow($r), $rows);
        } catch (PDOException $e) {
            $msg = strtolower($e->getMessage());
            if (!str_contains($msg, 'no such table') && !str_contains($msg, "doesn't exist")) {
                error_log('[SqlSsoProviderRepository] findActiveProviders failed: ' . $e->getMessage());
            }
            return [];
        }
    }

    /** {@inheritdoc} */
    public function findAllManageable(): array
    {
        $sql = self::SELECT_CLAUSE . " FROM `{$this->table}` "
            . 'WHERE `special_access` != 3 ORDER BY `sort_order` ASC, `id` ASC';
        $stmt = $this->pdo->query($sql);
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return array_map(fn(array $r): SsoProviderConfig => $this->hydrateRow($r), $rows);
    }

    /** {@inheritdoc} */
    public function findById(int $id): ?SsoProviderConfig
    {
        $stmt = $this->pdo->prepare(
            self::SELECT_CLAUSE . " FROM `{$this->table}` WHERE `id` = :id AND `special_access` != 3 LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrateRow($row) : null;
    }

    /** {@inheritdoc} */
    public function findActiveBySlug(string $slug): ?SsoProviderConfig
    {
        $cleanSlug = strtolower(trim($slug));
        if ($cleanSlug === '') {
            return null;
        }

        $stmt = $this->pdo->prepare(
            self::SELECT_CLAUSE . " FROM `{$this->table}` "
            . 'WHERE `slug` = :slug AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':slug' => $cleanSlug]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrateRow($row) : null;
    }

    /** {@inheritdoc} */
    public function save(SsoProviderConfig $config, int $actorUserId = 1): SsoProviderConfig
    {
        $existing = $config->id > 0 ? $this->findById($config->id) : null;
        $plainSecret = ($config->clientSecret !== null && $config->clientSecret !== '')
            ? $config->clientSecret
            : $existing?->clientSecret;
        $plainSpKey = ($config->spSigningKey !== null && $config->spSigningKey !== '')
            ? $config->spSigningKey
            : $existing?->spSigningKey;

        $encSecret = ($plainSecret !== null && $plainSecret !== '') ? $this->encryption->encrypt($plainSecret) : null;
        $encSpKey = ($plainSpKey !== null && $plainSpKey !== '') ? $this->encryption->encrypt($plainSpKey) : null;
        $nowStr = gmdate(self::UTC_DATETIME_FORMAT);

        $params = $this->buildBindParams($config, $encSecret, $encSpKey, $nowStr);

        if ($existing !== null) {
            $params[':id'] = $existing->id;
            $this->executeUpdate($params);
            return $this->findById($existing->id) ?? $config;
        }

        $params[':cby'] = max(1, $actorUserId);
        $params[':own'] = max(1, $actorUserId);
        $params[':cat'] = $nowStr;
        $newId = $this->executeInsert($params);

        return $this->findById($newId) ?? $config;
    }

    /** {@inheritdoc} */
    public function markDeleted(int $id): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->table}` SET `special_access` = 3, `updated_at` = :uat WHERE `id` = :id"
        );
        $stmt->execute([':uat' => gmdate(self::UTC_DATETIME_FORMAT), ':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** {@inheritdoc} */
    public function updateJwksCache(int $providerId, string $jwksJson): void
    {
        $nowTs = $this->ntpClock !== null ? $this->ntpClock->getAdjustedTimestamp() : time();
        $nowStr = gmdate(self::UTC_DATETIME_FORMAT, $nowTs);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->table}` SET `jwks_cache_json` = :jwks, `jwks_cached_at` = :cat, `updated_at` = :uat "
            . 'WHERE `id` = :id'
        );
        $stmt->execute([
            ':jwks' => $jwksJson,
            ':cat'  => $nowStr,
            ':uat'  => $nowStr,
            ':id'   => $providerId,
        ]);
    }

    /** {@inheritdoc} */
    public function forTierId(int $tierId): SsoProviderRepositoryInterface
    {
        $targetTier = AppTier::tryFromTierId($tierId) ?? AppTier::from('panel');
        if ($targetTier === $this->tier) {
            return $this;
        }

        $targetPdo = FallbackPdoResolver::resolveTierConnection($targetTier, $this->pdo);

        return new self($targetPdo, $targetTier->prefix(), $this->encryption, $this->ntpClock);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBindParams(
        SsoProviderConfig $c,
        ?string $encSecret,
        ?string $encSpKey,
        string $nowStr
    ): array {
        return [
            ':tid'    => $this->tier->tierId(),
            ':slug'   => $c->slug,
            ':proto'  => $c->protocol->value,
            ':dname'  => $c->displayName,
            ':icon'   => $c->iconClass,
            ':iss'    => $c->issuerUrl,
            ':disc'   => $c->discoveryUrl,
            ':authz'  => $c->authorizationEndpoint,
            ':tok'    => $c->tokenEndpoint,
            ':uinfo'  => $c->userinfoEndpoint,
            ':ends'   => $c->endSessionEndpoint,
            ':jwks'   => $c->jwksUri,
            ':cid'    => $c->clientId,
            ':csec'   => $encSecret,
            ':sent'   => $c->samlEntityId,
            ':ssso'   => $c->samlSsoUrl,
            ':sslo'   => $c->samlSloUrl,
            ':scert'  => $c->samlX509Cert,
            ':spent'  => $c->spEntityId,
            ':spcert' => $c->spX509Cert,
            ':spkey'  => $encSpKey,
            ':scopes' => (string) json_encode(array_values($c->scopes)),
            ':amap'   => (string) json_encode($c->attributeMapping),
            ':gmap'   => (string) json_encode($c->groupProfileMapping),
            ':adoms'  => (string) json_encode(array_values($c->allowedDomains)),
            ':jit'    => $c->jitEnabled ? 1 : 0,
            ':lpol'   => $c->linkPolicy->value,
            ':mpol'   => $c->mfaPolicy->value,
            ':dprof'  => $c->defaultProfileId,
            ':dacc'   => $c->defaultAccessId,
            ':dstr'   => $c->defaultStructureId,
            ':sord'   => $c->sortOrder,
            ':sacc'   => $c->specialAccess,
            ':uat'    => $nowStr,
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function executeInsert(array $params): int
    {
        $sql = "INSERT INTO `{$this->table}` "
            . '(`tier_id`, `slug`, `protocol`, `display_name`, `icon_class`, `issuer_url`, `discovery_url`, '
            . '`authorization_endpoint`, `token_endpoint`, `userinfo_endpoint`, `end_session_endpoint`, `jwks_uri`, '
            . '`client_id`, `client_secret_encrypted`, `saml_entity_id`, `saml_sso_url`, `saml_slo_url`, '
            . '`saml_x509_cert`, `sp_entity_id`, `sp_x509_cert`, `sp_signing_key_encrypted`, `scopes_json`, '
            . '`attribute_mapping_json`, `group_profile_mapping_json`, `allowed_domains_json`, `jit_enabled`, '
            . '`link_policy`, `mfa_policy`, `default_profile_id`, `default_access_id`, `default_structure_id`, '
            . '`sort_order`, `special_access`, `created_at`, `updated_at`, `created_by`, `owner`) '
            . 'VALUES (:tid, :slug, :proto, :dname, :icon, :iss, :disc, :authz, :tok, :uinfo, :ends, :jwks, '
            . ':cid, :csec, :sent, :ssso, :sslo, :scert, :spent, :spcert, :spkey, :scopes, :amap, :gmap, :adoms, '
            . ':jit, :lpol, :mpol, :dprof, :dacc, :dstr, :sord, :sacc, :cat, :uat, :cby, :own)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $params
     */
    private function executeUpdate(array $params): void
    {
        $sql = "UPDATE `{$this->table}` SET "
            . '`tier_id` = :tid, `slug` = :slug, `protocol` = :proto, `display_name` = :dname, `icon_class` = :icon, '
            . '`issuer_url` = :iss, `discovery_url` = :disc, `authorization_endpoint` = :authz, '
            . '`token_endpoint` = :tok, `userinfo_endpoint` = :uinfo, `end_session_endpoint` = :ends, '
            . '`jwks_uri` = :jwks, `client_id` = :cid, `client_secret_encrypted` = :csec, `saml_entity_id` = :sent, '
            . '`saml_sso_url` = :ssso, `saml_slo_url` = :sslo, `saml_x509_cert` = :scert, `sp_entity_id` = :spent, '
            . '`sp_x509_cert` = :spcert, `sp_signing_key_encrypted` = :spkey, `scopes_json` = :scopes, '
            . '`attribute_mapping_json` = :amap, `group_profile_mapping_json` = :gmap, '
            . '`allowed_domains_json` = :adoms, `jit_enabled` = :jit, `link_policy` = :lpol, `mfa_policy` = :mpol, '
            . '`default_profile_id` = :dprof, `default_access_id` = :dacc, `default_structure_id` = :dstr, '
            . '`sort_order` = :sord, `special_access` = :sacc, `updated_at` = :uat WHERE `id` = :id';

        $this->pdo->prepare($sql)->execute($params);
    }

    /**
     * @param array<string, mixed> $r
     */
    private function hydrateRow(array $r): SsoProviderConfig
    {
        $encSecret = isset($r['client_secret_encrypted']) ? (string) $r['client_secret_encrypted'] : '';
        $encSpKey = isset($r['sp_signing_key_encrypted']) ? (string) $r['sp_signing_key_encrypted'] : '';
        $scopes = $this->decodeStringList($r['scopes_json'] ?? null, ['openid', 'profile', 'email']);
        $allowedDomains = $this->decodeStringList($r['allowed_domains_json'] ?? null, []);
        /** @var array<string, string> $attrMap */
        $attrMap = is_string($r['attribute_mapping_json'] ?? null)
            ? JsonArrayHelper::decode($r['attribute_mapping_json'])
            : [];
        /** @var array<string, array{profile_id?: int, access_id?: int, structure_id?: int}> $groupMap */
        $groupMap = is_string($r['group_profile_mapping_json'] ?? null)
            ? JsonArrayHelper::decode($r['group_profile_mapping_json'])
            : [];

        return new SsoProviderConfig(
            id: (int) ($r['id'] ?? 0),
            tierId: (int) ($r['tier_id'] ?? $this->tier->tierId()),
            slug: (string) ($r['slug'] ?? 'default'),
            protocol: SsoProtocol::fromString((string) ($r['protocol'] ?? 'oidc')),
            displayName: (string) ($r['display_name'] ?? 'SSO'),
            iconClass: (string) ($r['icon_class'] ?? 'bi bi-shield-lock'),
            issuerUrl: $this->nullableString($r['issuer_url'] ?? null),
            discoveryUrl: $this->nullableString($r['discovery_url'] ?? null),
            authorizationEndpoint: $this->nullableString($r['authorization_endpoint'] ?? null),
            tokenEndpoint: $this->nullableString($r['token_endpoint'] ?? null),
            userinfoEndpoint: $this->nullableString($r['userinfo_endpoint'] ?? null),
            endSessionEndpoint: $this->nullableString($r['end_session_endpoint'] ?? null),
            jwksUri: $this->nullableString($r['jwks_uri'] ?? null),
            jwksCacheJson: $this->nullableString($r['jwks_cache_json'] ?? null),
            clientId: $this->nullableString($r['client_id'] ?? null),
            clientSecret: $encSecret !== '' ? $this->encryption->decrypt($encSecret) : null,
            samlEntityId: $this->nullableString($r['saml_entity_id'] ?? null),
            samlSsoUrl: $this->nullableString($r['saml_sso_url'] ?? null),
            samlSloUrl: $this->nullableString($r['saml_slo_url'] ?? null),
            samlX509Cert: $this->nullableString($r['saml_x509_cert'] ?? null),
            spEntityId: $this->nullableString($r['sp_entity_id'] ?? null),
            spX509Cert: $this->nullableString($r['sp_x509_cert'] ?? null),
            spSigningKey: $encSpKey !== '' ? $this->encryption->decrypt($encSpKey) : null,
            scopes: $scopes,
            attributeMapping: $attrMap,
            groupProfileMapping: $groupMap,
            allowedDomains: $allowedDomains,
            jitEnabled: (int) ($r['jit_enabled'] ?? 0) === 1,
            linkPolicy: SsoLinkPolicy::fromString((string) ($r['link_policy'] ?? 'verified_email')),
            mfaPolicy: SsoMfaPolicy::fromString((string) ($r['mfa_policy'] ?? 'adaptive')),
            defaultProfileId: isset($r['default_profile_id']) ? (int) $r['default_profile_id'] : null,
            defaultAccessId: isset($r['default_access_id']) ? (int) $r['default_access_id'] : null,
            defaultStructureId: isset($r['default_structure_id']) ? (int) $r['default_structure_id'] : null,
            sortOrder: (int) ($r['sort_order'] ?? 10),
            specialAccess: (int) ($r['special_access'] ?? 1),
            jwksCachedAt: $this->nullableString($r['jwks_cached_at'] ?? null)
        );
    }

    private function nullableString(mixed $val): ?string
    {
        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }

    /**
     * @param list<string> $default
     * @return list<string>
     */
    private function decodeStringList(mixed $rawJson, array $default): array
    {
        if (!is_string($rawJson) || trim($rawJson) === '') {
            return $default;
        }
        $decoded = JsonArrayHelper::decode($rawJson);
        if ($decoded === []) {
            return $default;
        }

        return array_values(array_filter(
            array_map(static fn(mixed $v): string => is_scalar($v) ? trim((string) $v) : '', $decoded),
            static fn(string $v): bool => $v !== ''
        ));
    }
}
