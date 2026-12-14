<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\CoreEnvironmentInitializer;
use App\Core\Template\Infrastructure\Repository\SqlViewTemplateRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Resolves the active tier shell template across all 4 tiers (`p_`, `h_`, `c_`, `s_`) via the
 * 3-step template cascade (`1. User preference -> 2. Menu item template_id -> 3. Tier default`)
 * and maps all 4 shell contexts (`main`, `login` with fallback to `main`, `component`, `error`).
 *
 * @phpstan-type ResolvedTierShell array{
 *     template_id: int|null, code: string, theme_slug: string, name: string, package_code: string,
 *     twig_template: string, main_twig_template: string, login_twig_template: string,
 *     component_twig_template: string, error_twig_template: string, uses_main_shell_for_login: bool,
 *     uses_fontawesome: bool, has_custom_tokens: bool, sticky_header: bool, fluid_container: bool,
 *     version_hash: string, style_config: array<string, mixed>
 * }
 */
final readonly class TierShellTemplateResolver
{
    public const string CONTEXT_MAIN = 'main';
    public const string CONTEXT_LOGIN = 'login';
    public const string CONTEXT_COMPONENT = 'component';
    public const string CONTEXT_ERROR = 'error';
    public const string PREF_KEY_TEMPLATE = 'preferred_template';

    private const array MASTER_SHELL_TYPES = ['tier_shell', 'storefront_theme'];
    private const string LABEL_WCAG_AAA = 'WCAG 2.2 AAA';
    private const string TWIG_PATH_PATTERN = '/^(@[a-z0-9_-]+\/)?[a-z0-9_\/-]+\.twig$/i';
    private const string SAFE_SLUG_PATTERN = '/^[a-z0-9_.-]{2,80}$/i';

    private SqlViewTemplateRepository $repository;
    private AppTier $tier;
    private string $prefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?SqlViewTemplateRepository $repository = null,
        AppTier|string|null $tierOrProfile = null,
    ) {
        $this->tier = $this->resolveAppTier($tierOrProfile);
        $this->prefix = $this->tier->prefix();
        $this->repository = $repository ?? new SqlViewTemplateRepository($this->pdo, $this->tier);
    }

    public function getTier(): AppTier { return $this->tier; }

    public static function fromEnvironment(AppTier $tier): self
    {
        return new self((new CoreEnvironmentInitializer())->initializeDatabase(null)[0], null, $tier);
    }

    /**
     * Resolves the active shell template via the 3-step cascade and selects the Twig layout for `$context`.
     *
     * @return ResolvedTierShell
     */
    public function resolveActiveShell(
        ?string $userTemplateCode = null,
        ?int $menuTemplateId = null,
        string $context = self::CONTEXT_MAIN,
    ): array {
        $row = $this->findByCascade($userTemplateCode, $menuTemplateId);
        if ($row === null) {
            return $this->buildBuiltinFallback($userTemplateCode, $context);
        }

        return $this->hydrateResolvedShell($row, $context);
    }

    /** @return array<string, mixed> */
    public function resolveShellStyleForTokens(int $templateId, bool $allowDraftPreview = false): array
    {
        if ($templateId <= 0) {
            return [];
        }
        $row = $allowDraftPreview
            ? $this->repository->findByIdForPreview($templateId)
            : $this->repository->findActiveById($templateId);

        return is_array($row) ? $this->buildMergedStyleConfig($row) : [];
    }

    public function resolveShellVersionHash(int $templateId, bool $allowDraftPreview = false): string
    {
        if ($templateId <= 0) {
            return '__missing__';
        }
        $row = $allowDraftPreview
            ? $this->repository->findByIdForPreview($templateId)
            : $this->repository->findActiveById($templateId);
        if (!is_array($row)) {
            return '__missing__';
        }
        $style = $this->buildMergedStyleConfig($row);

        return substr(hash('sha256', (string) ($row['updated_at'] ?? '') . ':' . json_encode($style)), 0, 10);
    }

    /**
     * Lists all active switchable shell templates registered in the current tier (`is_default` first).
     *
     * @return list<array{
     *     id: int, code: string, theme_slug: string, name: string, label: string,
     *     is_default: bool, uses_fontawesome: bool
     * }>
     */
    public function listSwitchableTemplates(): array
    {
        $rows = $this->repository->findAllActiveShells();
        if ($rows === []) {
            return $this->buildDefaultSwitchableList();
        }

        $items = [];
        foreach ($rows as $row) {
            $code = (string) ($row['code'] ?? 'tabler');
            $fullName = trim((string) ($row['name'] ?? $code));
            $short = trim(explode('—', $fullName, 2)[0]);
            $style = $this->decodeJsonMap($row['style_config_json'] ?? null);
            $items[] = [
                'id'               => (int) ($row['id'] ?? 0),
                'code'             => $code,
                'theme_slug'       => $this->resolveThemeSlug($row),
                'name'             => $fullName,
                'label'            => $short !== '' ? $short : $fullName,
                'is_default'       => ((int) ($row['is_default'] ?? 0)) === 1,
                'uses_fontawesome' => !empty($style['uses_fontawesome']),
            ];
        }

        return $items;
    }

    /** @return list<string> */
    public function resolveAllowedThemeSlugs(): array
    {
        $slugs = ['tabler', 'wcag'];
        foreach ($this->listSwitchableTemplates() as $tpl) {
            $slugs[] = strtolower($tpl['code']);
            $slugs[] = strtolower($tpl['theme_slug']);
        }

        return array_values(array_unique(array_filter($slugs, static fn(string $s): bool => $s !== '')));
    }

    public function loadUserPreferredTemplate(int $userId): ?string
    {
        return UserLoginTemplateSyncService::loadUserTemplate($this->pdo, $this->prefix, $userId);
    }

    public function saveUserPreferredTemplate(int $userId, string $templateCode): void
    {
        UserLoginTemplateSyncService::saveUserTemplate($this->pdo, $this->prefix, $userId, $templateCode);
    }

    public function loadShopCustomerPreferredTemplate(int $customerId): ?string
    {
        return UserLoginTemplateSyncService::loadShopCustomerTemplate($this->pdo, $this->prefix, $customerId);
    }

    public function saveShopCustomerPreferredTemplate(int $customerId, string $templateCode): void
    {
        UserLoginTemplateSyncService::saveShopCustomerTemplate($this->pdo, $this->prefix, $customerId, $templateCode);
    }

    /** @return array<string, mixed>|null */
    private function findByCascade(?string $userCode, ?int $menuTemplateId): ?array
    {
        if ($userCode !== null && $this->isValidCandidateSlug($userCode)) {
            $matched = $this->findActiveShellByCodeOrSlug(trim($userCode));
            if ($matched !== null) {
                return $matched;
            }
        }

        if ($menuTemplateId !== null && $menuTemplateId > 0) {
            $byMenu = $this->repository->findActiveById($menuTemplateId);
            if (is_array($byMenu) && in_array($byMenu['view_type'] ?? '', self::MASTER_SHELL_TYPES, true)) {
                return $byMenu;
            }
        }

        return $this->repository->findDefaultActiveShell();
    }

    /** @return array<string, mixed>|null */
    private function findActiveShellByCodeOrSlug(string $candidate): ?array
    {
        $needle = strtolower($candidate);
        foreach ($this->repository->findAllActiveShells() as $row) {
            $code = strtolower((string) ($row['code'] ?? ''));
            $slug = strtolower($this->resolveThemeSlug($row));
            if ($code === $needle || $slug === $needle) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @return ResolvedTierShell
     */
    private function hydrateResolvedShell(array $row, string $context): array
    {
        $defaultMain = $this->tier->isStorefront() ? 'shop/layout.twig' : 'layouts/admin_main.twig';
        $defaultError = $this->tier->isStorefront() ? 'shop/404.twig' : 'layouts/error.twig';
        $mainTwig = $this->sanitizeTwigPath($row['twig_template'] ?? null, $defaultMain);
        $rawLogin = is_string($row['login_twig_template'] ?? null) ? trim($row['login_twig_template']) : '';
        $usesMainForLogin = $rawLogin === '';
        $loginTwig = $usesMainForLogin ? $mainTwig : $this->sanitizeTwigPath($rawLogin, $mainTwig);
        $compTwig = $this->sanitizeTwigPath($row['component_twig_template'] ?? null, 'layouts/popup_window.twig');
        $errTwig = $this->sanitizeTwigPath($row['error_twig_template'] ?? null, $defaultError);

        $style = $this->buildMergedStyleConfig($row);
        $themeSlug = $this->resolveThemeSlug($row);
        $activeTwig = match ($context) {
            self::CONTEXT_LOGIN     => $loginTwig,
            self::CONTEXT_COMPONENT => $compTwig,
            self::CONTEXT_ERROR     => $errTwig,
            default                 => $mainTwig,
        };
        $seed = (string) ($row['updated_at'] ?? '') . ':' . json_encode($style);

        return [
            'template_id'              => isset($row['id']) ? (int) $row['id'] : null,
            'code'                     => (string) ($row['code'] ?? 'tabler'),
            'theme_slug'               => $themeSlug,
            'name'                     => (string) ($row['name'] ?? 'Shell Template'),
            'package_code'             => trim((string) ($row['package_code'] ?? 'custom')) ?: 'custom',
            'twig_template'            => $activeTwig,
            'main_twig_template'       => $mainTwig,
            'login_twig_template'      => $loginTwig,
            'component_twig_template'  => $compTwig,
            'error_twig_template'      => $errTwig,
            'uses_main_shell_for_login' => $usesMainForLogin,
            'uses_fontawesome'         => !empty($style['uses_fontawesome']),
            'has_custom_tokens'        => StorefrontColorTokenResolver::hasCustomTierShellTokens($style, $themeSlug),
            'sticky_header'            => (bool) ($style['sticky_header'] ?? true),
            'fluid_container'          => (bool) ($style['fluid_container'] ?? !$this->tier->isStorefront()),
            'version_hash'             => substr(hash('sha256', $seed), 0, 10),
            'style_config'             => $style,
        ];
    }

    /** @return ResolvedTierShell */
    private function buildBuiltinFallback(?string $userCode, string $context): array
    {
        $isWcag = is_string($userCode) && strtolower(trim($userCode)) === 'wcag';
        $shopCode = $isWcag ? 'shop_theme_wcag_aaa' : 'shop_theme_orbital_pro';
        $adminCode = $isWcag ? 'wcag' : 'tabler';
        $code = $this->tier->isStorefront() ? $shopCode : $adminCode;

        return $this->hydrateResolvedShell([
            'id'                      => null,
            'code'                    => $code,
            'name'                    => $isWcag ? self::LABEL_WCAG_AAA . ' Shell' : 'Default Shell',
            'package_code'            => $isWcag ? 'layout_wcag' : 'layout_tabler',
            'twig_template'           => $this->tier->isStorefront() ? 'shop/layout.twig' : 'layouts/admin_main.twig',
            'login_twig_template'     => $this->tier->isStorefront()
                ? 'shop/account/login.twig'
                : 'layouts/guest_auth.twig',
            'component_twig_template' => 'layouts/popup_window.twig',
            'error_twig_template'     => $this->tier->isStorefront() ? 'shop/404.twig' : 'layouts/error.twig',
            'sticky_header'           => 1,
            'fluid_container'         => $this->tier->isStorefront() ? 0 : 1,
            'style_config_json'       => '{}',
        ], $context);
    }

    private function buildDefaultSwitchableList(): array
    {
        if ($this->tier->isStorefront()) {
            return [
                ['id' => 29, 'code' => 'shop_theme_orbital_pro', 'theme_slug' => 'storefront_pro',
                    'name' => 'Orbital Pro', 'label' => 'Orbital Pro', 'is_default' => true,
                    'uses_fontawesome' => false],
                ['id' => 32, 'code' => 'shop_theme_wcag_aaa', 'theme_slug' => 'wcag',
                    'name' => self::LABEL_WCAG_AAA, 'label' => self::LABEL_WCAG_AAA, 'is_default' => false,
                    'uses_fontawesome' => false],
            ];
        }

        return [
            ['id' => 100, 'code' => 'tabler', 'theme_slug' => 'tabler',
                'name' => 'Tabler Fluid UI', 'label' => 'Tabler Fluid UI', 'is_default' => true,
                'uses_fontawesome' => false],
            ['id' => 101, 'code' => 'wcag', 'theme_slug' => 'wcag',
                'name' => self::LABEL_WCAG_AAA, 'label' => self::LABEL_WCAG_AAA, 'is_default' => false,
                'uses_fontawesome' => false],
        ];
    }

    /** @param array<string, mixed> $row */
    private function resolveThemeSlug(array $row): string
    {
        $code = strtolower(trim((string) ($row['code'] ?? '')));
        $pkg = strtolower(trim((string) ($row['package_code'] ?? '')));
        $isWcag = in_array($code, ['wcag', 'shop_theme_wcag_aaa'], true)
            || in_array($pkg, ['layout_wcag', 'template_storefront_wcag'], true);

        return match (true) {
            $isWcag                            => 'wcag',
            $code === 'tabler',
            $pkg === 'layout_tabler'           => 'tabler',
            str_starts_with($pkg, 'imported_') => substr($pkg, 9),
            str_starts_with($pkg, 'template_') => substr($pkg, 9),
            $code !== ''                       => $code,
            default                            => 'tabler',
        };
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function buildMergedStyleConfig(array $row): array
    {
        $style = $this->decodeJsonMap($row['style_config_json'] ?? null);
        foreach (['color_primary', 'color_accent', 'color_header_bg', 'color_body_bg'] as $cKey) {
            $hex = StorefrontColorTokenResolver::normalizeHexColor($row[$cKey] ?? ($style[$cKey] ?? null));
            if ($hex !== null) {
                $style[$cKey] = $hex;
            }
        }
        if (array_key_exists('sticky_header', $row) && $row['sticky_header'] !== null) {
            $style['sticky_header'] = ((int) $row['sticky_header']) === 1;
        }
        if (array_key_exists('fluid_container', $row) && $row['fluid_container'] !== null) {
            $style['fluid_container'] = ((int) $row['fluid_container']) === 1;
        }
        if (isset($row['logo_url']) && is_string($row['logo_url']) && trim($row['logo_url']) !== '') {
            $style['logo_url'] = trim($row['logo_url']);
        }
        if (isset($row['font_family']) && is_string($row['font_family']) && trim($row['font_family']) !== '') {
            $style['font_family'] = trim($row['font_family']);
        }

        return $style;
    }

    /** @return array<string, mixed> */
    private function decodeJsonMap(mixed $raw): array
    {
        $decoded = (is_string($raw) && trim($raw) !== '') ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function sanitizeTwigPath(mixed $rawPath, string $fallback): string
    {
        if (!is_string($rawPath)) {
            return $fallback;
        }
        $clean = ltrim(trim($rawPath), '/');

        return (
            $clean === ''
            || str_contains($clean, '..')
            || str_contains($clean, '//')
            || preg_match(self::TWIG_PATH_PATTERN, $clean) !== 1
        ) ? $fallback : $clean;
    }

    private function isValidCandidateSlug(string $value): bool
    {
        return preg_match(self::SAFE_SLUG_PATTERN, trim($value)) === 1;
    }

    private function resolveAppTier(AppTier|string|null $tierOrProfile): AppTier
    {
        if ($tierOrProfile instanceof AppTier) {
            return $tierOrProfile;
        }
        if (is_string($tierOrProfile) && trim($tierOrProfile) !== '') {
            return (new TierPrefixResolver())->resolveTier($tierOrProfile);
        }

        return (new TierPrefixResolver())->resolveTier();
    }
}
