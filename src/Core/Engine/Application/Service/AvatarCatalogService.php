<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\ImageUploadException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Security\Sanitizer\SvgXmlSanitizerService;
use App\Core\Security\Sanitizer\SvgXmlSanitizerServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Avatar Catalog Service.
 *
 * Scans, verifies tenant-scoped uniqueness, and generates local SVG avatars without external calls.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class AvatarCatalogService implements AvatarCatalogServiceInterface
{
    public const int MAX_SEED_LENGTH = 128;

    public const array CATEGORIES = [
        'animals'  => ['name' => 'animals', 'label' => 'Animals (Forest & Pets)', 'icon' => 'bi bi-heart-fill',
            'desc' => 'Friendly forest and domestic animal portraits'],
        'wildlife' => ['name' => 'wildlife', 'label' => 'Wildlife & Birds', 'icon' => 'bi bi-feather',
            'desc' => 'Colorful exotic, marine, and bird avatars'],
        'mascots'  => ['name' => 'mascots', 'label' => 'Cute Mascots', 'icon' => 'bi bi-emoji-smile-fill',
            'desc' => 'Cheerful illustrated mascots and characters'],
        'bottts'   => ['name' => 'bottts', 'label' => 'Robots (Bottts)', 'icon' => 'bi bi-robot',
            'desc' => 'Expressive and friendly robot avatars'],
        'logos'    => ['name' => 'logos', 'label' => 'Company & Team Logos', 'icon' => 'bi bi-hexagon-fill',
            'desc' => 'Modern geometric emblems for companies and branches'],
    ];

    private const string GENERATED_REL_DIR = 'assets/images/avatars/generated';

    private SvgXmlSanitizerServiceInterface $sanitizer;

    public function __construct(
        private string $publicPath,
        private ?PDO $pdo = null,
        ?SvgXmlSanitizerServiceInterface $sanitizer = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->sanitizer = $sanitizer ?? new SvgXmlSanitizerService();
    }

    /**
     * @return array{catalog: array<string, array<string, mixed>>, taken_avatars: list<string>, total_count: int}
     */
    public function getCatalog(?int $moduleId = null, ?int $recordId = null, ?PermissionContext $context = null): array
    {
        $catalog = [];
        $baseAvatarsDir = rtrim($this->publicPath, '/\\') . '/assets/images/avatars';
        $totalCount = 0;

        foreach (self::CATEGORIES as $key => $meta) {
            $avatars = $this->scanDirectory($baseAvatarsDir . '/' . $key, '/assets/images/avatars/' . $key);
            $totalCount += count($avatars);
            $catalog[$key] = $meta + ['count' => count($avatars), 'avatars' => $avatars];
        }

        $generatedDir = $baseAvatarsDir . '/generated';
        if (is_dir($generatedDir)) {
            $genAvatars = $this->scanDirectory($generatedDir, '/' . self::GENERATED_REL_DIR);
            if ($genAvatars !== []) {
                $totalCount += count($genAvatars);
                $catalog['generated'] = [
                    'name' => 'generated', 'label' => 'Generated', 'icon' => 'bi bi-magic',
                    'desc' => 'Newly generated unique avatars', 'count' => count($genAvatars), 'avatars' => $genAvatars,
                ];
            }
        }

        return [
            'catalog'       => $catalog,
            'taken_avatars' => $this->getTakenAvatars($moduleId, $recordId, $context),
            'total_count'   => $totalCount,
        ];
    }

    /**
     * Generates a new unique local SVG avatar and persists it strictly via SafeStoragePathResolver.
     *
     * @param string      $avatarStyle Avatar style category.
     * @param string|null $seed        Optional seed string (bounded to 128 chars, hashed in filename).
     * @param int|null    $moduleId    Active module ID for uniqueness checking.
     * @param int|null    $recordId    Current record ID being edited.
     * @return array{avatar_url: string, style: string, seed: string}
     */
    public function generateAvatar(
        string $avatarStyle,
        ?string $seed = null,
        ?int $moduleId = null,
        ?int $recordId = null,
    ): array {
        unset($moduleId, $recordId);

        $allowed = array_keys(self::CATEGORIES);
        $resolvedStyle = in_array($avatarStyle, $allowed, true) ? $avatarStyle : 'animals';
        $trimmedSeed = $seed !== null ? trim($seed) : '';
        $resolvedSeed = $trimmedSeed !== ''
            ? mb_substr($trimmedSeed, 0, self::MAX_SEED_LENGTH)
            : bin2hex(random_bytes(6));
        $svgContent = $this->sanitizer->sanitize($this->generateFallbackSvg($resolvedSeed));

        $this->ensureGeneratedDirectoryExists();

        $seedToken = substr(hash('sha256', $resolvedSeed), 0, 16);
        $nonce = bin2hex(random_bytes(4));
        $fileName = sprintf('%s_%s_%s.svg', $resolvedStyle, $seedToken, $nonce);
        $safeTarget = SafeStoragePathResolver::resolveWritable(
            $this->publicPath,
            self::GENERATED_REL_DIR . '/' . $fileName
        );
        if ($safeTarget === null) {
            throw new ImageUploadException('Security path validation failure for generated avatar target.');
        }

        $written = $this->invokeQuietly(static fn(): int|false => file_put_contents($safeTarget, $svgContent));
        if ($written === false) {
            throw new ImageUploadException('Failed to write generated avatar file.');
        }

        return [
            'avatar_url' => '/' . self::GENERATED_REL_DIR . '/' . $fileName,
            'style'      => $resolvedStyle,
            'seed'       => $resolvedSeed,
        ];
    }

    /**
     * Retrieves all taken avatar URLs for the given module or users table within actor tenant scope.
     * Fails closed returning [] when PermissionContext is null or unauthenticated.
     *
     * @return list<string>
     */
    public function getTakenAvatars(
        ?int $moduleId = null,
        ?int $recordId = null,
        ?PermissionContext $context = null,
    ): array {
        if ($this->pdo === null || $context === null || !$context->isAuthenticated()) {
            return [];
        }

        $targets = $this->resolveTargetsForUniqueness($moduleId, $context);
        $taken = [];

        foreach ($targets as [$table, $moduleName]) {
            if ($this->permissionGuard !== null && !$this->permissionGuard->canView($context, 'module', $moduleName)) {
                continue;
            }
            $tableAvatars = $this->fetchTakenFromTable($table, $moduleName, $recordId, $context);
            if ($tableAvatars !== []) {
                array_push($taken, ...$tableAvatars);
            }
        }

        return array_values(array_unique($taken));
    }

    private function ensureGeneratedDirectoryExists(): void
    {
        $realPublic = realpath($this->publicPath);
        if ($realPublic === false || !is_dir($realPublic)) {
            throw new ImageUploadException('Avatar public root directory is unavailable.');
        }

        $cursor = rtrim($realPublic, DIRECTORY_SEPARATOR);
        foreach (explode('/', self::GENERATED_REL_DIR) as $segment) {
            $cursor .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($cursor)) {
                throw new InvalidArgumentException('Generated avatar directory cannot traverse a symbolic link.');
            }
            if (!is_dir($cursor)) {
                $created = $this->invokeQuietly(static fn(): bool => mkdir($cursor, 0755, false));
                if (!$created && !is_dir($cursor)) {
                    throw new ImageUploadException('Failed to create generated avatar storage directory.');
                }
            }
        }
    }

    /** @return list<array{0: string, 1: string}> */
    private function resolveTargetsForUniqueness(?int $moduleId, PermissionContext $context): array
    {
        $tier = AppTier::tryFromTierId($context->actorTierId) ?? (new TierPrefixResolver())->resolveTier();
        $prefix = $tier->prefix();

        if ($moduleId !== null && $this->pdo !== null) {
            $resolved = $this->lookupModuleTarget($prefix, $moduleId);
            if ($resolved !== null) {
                return [$resolved];
            }
        }

        return [[$tier->usersTable(), $tier->usersModuleName()]];
    }

    /** @return array{0: string, 1: string}|null */
    private function lookupModuleTarget(string $prefix, int $moduleId): ?array
    {
        if ($this->pdo === null) {
            return null;
        }

        try {
            $modTable = SqlIdentifierValidator::quote($prefix . 'core_module_records');
            $stmt = $this->pdo->prepare("SELECT `table_name`, `name` FROM {$modTable} WHERE `id` = :mid LIMIT 1");
            $stmt->execute([':mid' => $moduleId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $tableName = is_array($row) ? (string) ($row['table_name'] ?? '') : '';
            $moduleName = is_array($row) ? (string) ($row['name'] ?? '') : '';
            if (
                $tableName !== ''
                && SqlIdentifierValidator::isValid($tableName)
                && str_starts_with(strtolower($tableName), strtolower($prefix))
            ) {
                return [$tableName, $moduleName !== '' ? $moduleName : 'users'];
            }
        } catch (Exception $e) {
            error_log('[AvatarCatalogService] resolveTables error: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Fetches distinct assigned avatar URLs from a single table with lifecycle & Helpdesk tenant isolation.
     *
     * @return list<string>
     */
    private function fetchTakenFromTable(
        string $table,
        string $moduleName,
        ?int $recordId,
        PermissionContext $context,
    ): array {
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($table)) {
            return [];
        }

        $quotedTable = SqlIdentifierValidator::quote($table);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $sql = "SELECT DISTINCT `avatar_url` FROM {$quotedTable} WHERE `avatar_url` IS NOT NULL AND `avatar_url` != ''";
        $params = [];

        if (isset($cols['special_access'])) {
            $sql .= ' AND `special_access` = 1';
        }

        $tenantClause = $this->resolveHelpdeskCompanyClause($table, $cols, $moduleName, $context, $params);
        if ($tenantClause === null) {
            return [];
        }
        $sql .= $tenantClause;

        if ($recordId !== null) {
            $sql .= ' AND `id` != :rid';
            $params[':rid'] = $recordId;
        }

        return $this->executeAvatarQuery($sql, $params);
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $params
     * @return string|null SQL fragment to append, or null to fail closed.
     */
    private function resolveHelpdeskCompanyClause(
        string $table,
        array $cols,
        string $moduleName,
        PermissionContext $context,
        array &$params,
    ): ?string {
        $canBypass = $context->actorTierId !== AppTier::from('helpdesk')->tierId()
            || ($this->permissionGuard !== null
                && $this->permissionGuard->canView($context, 'all_companies', $moduleName));
        if ($canBypass) {
            return '';
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return null;
        }

        $params[':cid'] = $context->actorCompanyId;
        $clause = null;
        if (isset($cols['company_id'])) {
            $clause = ' AND `company_id` = :cid';
        } elseif (str_ends_with(strtolower($table), '_companies_records')) {
            $clause = ' AND `id` = :cid';
        }

        return $clause;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<string>
     */
    private function executeAvatarQuery(string $sql, array $params): array
    {
        if ($this->pdo === null) {
            return [];
        }

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

            return array_values(array_filter($rows, static fn(mixed $v): bool => is_string($v) && $v !== ''));
        } catch (Exception $e) {
            error_log('[AvatarCatalogService] fetchTaken error: ' . $e->getMessage());

            return [];
        }
    }

    /** @return list<string> */
    private function scanDirectory(string $dir, string $webPrefix): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $files = glob($dir . '/*.svg') ?: [];
        sort($files);
        $result = [];
        foreach ($files as $file) {
            $result[] = $webPrefix . '/' . basename($file);
        }

        return $result;
    }

    private function generateFallbackSvg(string $seed): string
    {
        $hash = hash('sha256', $seed);
        $hue1 = hexdec(substr($hash, 0, 2)) % 360;
        $hue2 = ($hue1 + 45) % 360;
        $hueFur = ($hue1 + 160) % 360;
        $initial = strtoupper(substr($seed, 0, 2));

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 120" width="120" height="120">'
            . '<defs><linearGradient id="g" x1="0%%" y1="0%%" x2="100%%" y2="100%%">'
            . '<stop offset="0%%" stop-color="hsl(%d, 72%%, 48%%)"/>'
            . '<stop offset="100%%" stop-color="hsl(%d, 80%%, 32%%)"/></linearGradient></defs>'
            . '<circle cx="60" cy="60" r="58" fill="url(#g)"/>'
            . '<polygon points="26,52 30,20 52,38" fill="hsl(%d, 82%%, 56%%)"/>'
            . '<polygon points="94,52 90,20 68,38" fill="hsl(%d, 82%%, 56%%)"/>'
            . '<ellipse cx="60" cy="64" rx="33" ry="29" fill="hsl(%d, 82%%, 56%%)"/>'
            . '<ellipse cx="60" cy="73" rx="16" ry="12" fill="#fff7ed"/>'
            . '<circle cx="46" cy="57" r="5" fill="#1e293b"/><circle cx="74" cy="57" r="5" fill="#1e293b"/>'
            . '<circle cx="44.5" cy="55.5" r="1.8" fill="#ffffff"/><circle cx="72.5" cy="55.5" r="1.8" fill="#ffffff"/>'
            . '<ellipse cx="60" cy="69" rx="5" ry="3.5" fill="#1e293b"/>'
            . '<path d="M54,76 Q60,81 66,76" fill="none" stroke="#1e293b" stroke-width="2.4" stroke-linecap="round"/>'
            . '<text x="60" y="108" font-size="10" font-family="sans-serif" font-weight="bold" '
            . 'fill="#ffffff" fill-opacity="0.75" text-anchor="middle" dominant-baseline="middle">%s</text></svg>',
            $hue1, $hue2, $hueFur, $hueFur, $hueFur,
            htmlspecialchars($initial, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        );
    }

    /**
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    private function invokeQuietly(Closure $callback): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }
}
