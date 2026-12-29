<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\PostInstall;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Installer\Contract\PostInstallHookInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Cms\Start\Banners\Presentation\Block\HeroBannerWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\CustomHtmlWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\FeaturePillarsWidgetBlock;
use PDO;
use PDOException;

/**
 * Seeds baseline legal/informational CMS pages (`pl` & `en`), localized layout widgets,
 * and CMS menu entity bindings during clean Tier 3 (`cms`) installation.
 *
 * Strictly idempotent: never overwrites merchant-customized pages or existing widget keys.
 *
 * @package App\Core\Installer\PostInstall
 */
final readonly class CmsBaselinePostInstallHook implements PostInstallHookInterface
{
    private const string SQL_VALUES_KEYWORD = ') VALUES (';

    /**
     * @var list<array{key: string, assoc: string, schema: string, featured: int, sort: int, menu_assoc: string}>
     */
    private const array BASELINE_PAGES = [
        ['key' => 'terms', 'assoc' => 'assoc_page_terms', 'schema' => 'WebPage',
            'featured' => 0, 'sort' => 10, 'menu_assoc' => 'assoc_footer_terms'],
        ['key' => 'privacy', 'assoc' => 'assoc_page_privacy', 'schema' => 'WebPage',
            'featured' => 0, 'sort' => 20, 'menu_assoc' => 'assoc_footer_privacy'],
        ['key' => 'returns', 'assoc' => 'assoc_page_returns', 'schema' => 'WebPage',
            'featured' => 1, 'sort' => 30, 'menu_assoc' => 'assoc_footer_returns'],
        ['key' => 'shipping', 'assoc' => 'assoc_page_shipping', 'schema' => 'WebPage',
            'featured' => 1, 'sort' => 40, 'menu_assoc' => 'assoc_footer_shipping'],
        ['key' => 'about', 'assoc' => 'assoc_page_about', 'schema' => 'AboutPage',
            'featured' => 1, 'sort' => 50, 'menu_assoc' => 'assoc_footer_about'],
        ['key' => 'contact', 'assoc' => 'assoc_page_contact', 'schema' => 'ContactPage',
            'featured' => 0, 'sort' => 60, 'menu_assoc' => 'assoc_footer_contact'],
        ['key' => 'faq', 'assoc' => 'assoc_page_faq', 'schema' => 'FAQPage',
            'featured' => 1, 'sort' => 70, 'menu_assoc' => 'assoc_footer_faq'],
    ];

    private string $translationsDir;

    public function __construct(?string $translationsDir = null)
    {
        $this->translationsDir = $translationsDir ?? dirname(__DIR__, 4) . '/resources/translations';
    }

    /**
     * {@inheritdoc}
     */
    public function execute(PDO $pdo, string $prefix, array $tierConfig, array $options): void
    {
        unset($options);
        $tierName = strtolower(trim((string) ($tierConfig['name'] ?? '')));
        if ($prefix !== AppTier::cms()->prefix() && $tierName !== 'cms') {
            return;
        }

        $safePrefix = SqlIdentifierValidator::isValid(rtrim($prefix, '_')) ? $prefix : AppTier::cms()->prefix();

        try {
            $plCatalog = $this->loadSeedCatalog('pl');
            $enCatalog = $this->loadSeedCatalog('en');

            $this->seedPagesForLocale($pdo, $safePrefix, 'pl', $plCatalog);
            $this->seedPagesForLocale($pdo, $safePrefix, 'en', $enCatalog);
            $this->bindMenuEntityIds($pdo, $safePrefix);
            $this->seedPolishBaselineWidgets($pdo, $safePrefix, $plCatalog);
            $this->seedBaselineNotifications($pdo, $safePrefix, ['en' => $enCatalog, 'pl' => $plCatalog]);
        } catch (PDOException $e) {
            error_log('[CmsBaselinePostInstallHook] Baseline seed skipped: ' . $e->getMessage());
        }
    }

    /**
     * @return array<string, string>
     */
    private function loadSeedCatalog(string $locale): array
    {
        $localeDir = rtrim($this->translationsDir, '/\\') . '/' . $locale;
        $files = [$localeDir . '/cms_pages_seed.php'];
        $shards = glob($localeDir . '/cms_pages_seed_part*.php');
        if (is_array($shards)) {
            sort($shards);
            array_push($files, ...$shards);
        }

        $out = [];
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            /** @var mixed $raw */
            $raw = require $file;
            if (!is_array($raw)) {
                continue;
            }
            foreach ($raw as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $out[$k] = str_replace('/assets/images/shop/', '/assets/images/cms/', $v);
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $catalog
     */
    private function seedPagesForLocale(PDO $pdo, string $prefix, string $locale, array $catalog): void
    {
        if ($catalog === []) {
            return;
        }

        $rawTable = $prefix . 'mod_pages_records';
        $table = SqlIdentifierValidator::quote($rawTable);
        $hasActiveCol = SqlTableSchemaHelper::hasColumn($pdo, $rawTable, 'is_active');
        $activeColSql = $hasActiveCol ? '`is_active`, ' : '';
        $activeValSql = $hasActiveCol ? '1, ' : '';
        $checkStmt = $pdo->prepare(
            "SELECT `id` FROM {$table} WHERE `language_code` = :lang AND `slug` = :slug LIMIT 1"
        );
        $insertStmt = $pdo->prepare(
            "INSERT INTO {$table} ("
            . '`title`, `name`, `slug`, `language_code`, `association_key`, `template_id`, '
            . '`sidebar_position`, `view_access`, `schema_type`, `is_featured`, `featured_order`, '
            . "`content`, `excerpt`, `meta_title`, `meta_description`, `status`, {$activeColSql}"
            . '`sort_order`, `special_access`, `created_by`, `owner`'
            . self::SQL_VALUES_KEYWORD
            . ':title, :name, :slug, :lang, :assoc, 10, '
            . "'none', 'guest', :schema, :featured, :sort, "
            . ":content, :excerpt, :meta_title, :meta_desc, 'active', {$activeValSql}"
            . ':sort_order, 1, 1, 1)'
        );

        foreach (self::BASELINE_PAGES as $def) {
            $k = $def['key'];
            $slug = trim($catalog["seed_page_{$k}_slug"] ?? '');
            $title = trim($catalog["seed_page_{$k}_title"] ?? '');
            $content = trim($catalog["seed_page_{$k}_content"] ?? '');
            $excerpt = trim($catalog["seed_page_{$k}_excerpt"] ?? '');
            if ($slug === '' || $title === '' || $content === '') {
                continue;
            }

            $checkStmt->execute([':lang' => $locale, ':slug' => $slug]);
            if ($checkStmt->fetchColumn() !== false) {
                continue;
            }

            $insertStmt->execute([
                ':title'      => $title,
                ':name'       => $title,
                ':slug'       => $slug,
                ':lang'       => $locale,
                ':assoc'      => $def['assoc'],
                ':schema'     => $def['schema'],
                ':featured'   => $def['featured'],
                ':sort'       => $def['sort'],
                ':content'    => $content,
                ':excerpt'    => $excerpt,
                ':meta_title' => $title,
                ':meta_desc'  => $excerpt,
                ':sort_order' => $def['sort'],
            ]);
        }
    }

    private function bindMenuEntityIds(PDO $pdo, string $prefix): void
    {
        $pagesTable = SqlIdentifierValidator::quote($prefix . 'mod_pages_records');
        $menuTable = SqlIdentifierValidator::quote($prefix . 'core_menu_records');
        $findPage = $pdo->prepare(
            "SELECT `id` FROM {$pagesTable} WHERE `association_key` = :assoc ORDER BY "
            . "CASE WHEN `language_code` = 'pl' THEN 0 ELSE 1 END ASC LIMIT 1"
        );
        $updMenu = $pdo->prepare(
            "UPDATE {$menuTable} SET `target_entity_id` = :pid "
            . 'WHERE `association_key` IN (:menu_assoc, :header_assoc) AND `target_entity_id` IS NULL'
        );

        foreach (self::BASELINE_PAGES as $def) {
            $findPage->execute([':assoc' => $def['assoc']]);
            $pageId = $findPage->fetchColumn();
            if ($pageId === false) {
                continue;
            }

            $headerAssoc = $def['key'] === 'contact' ? 'assoc_menu_cms_contact' : $def['menu_assoc'];
            $updMenu->execute([
                ':pid'          => (int) $pageId,
                ':menu_assoc'   => $def['menu_assoc'],
                ':header_assoc' => $headerAssoc,
            ]);
        }
    }

    /**
     * @param array<string, string> $plCatalog
     */
    private function seedPolishBaselineWidgets(PDO $pdo, string $prefix, array $plCatalog): void
    {
        if ($plCatalog === []) {
            return;
        }

        $rawWidgetsTable = $prefix . 'core_layout_widgets';
        $widgetsTable = SqlIdentifierValidator::quote($rawWidgetsTable);
        $hasActiveCol = SqlTableSchemaHelper::hasColumn($pdo, $rawWidgetsTable, 'is_active');
        $activeColSql = $hasActiveCol ? '`is_active`, ' : '';
        $activeValSql = $hasActiveCol ? '1, ' : '';
        $check = $pdo->prepare("SELECT `id` FROM {$widgetsTable} WHERE `widget_key` = :key LIMIT 1");
        $insert = $pdo->prepare(
            "INSERT INTO {$widgetsTable} ("
            . '`widget_key`, `plugin_type`, `widget_type`, `title`, `show_title`, `heading_tag`, '
            . '`position_code`, `theme_name`, `display_variant`, `chrome`, `block_class`, '
            . '`params_json`, `language_code`, `view_access`, `menu_assignment`, `assigned_menu_ids`, '
            . "`sort_order`, {$activeColSql}`special_access`, `owner`, `created_by`"
            . self::SQL_VALUES_KEYWORD
            . ':wkey, :ptype, :wtype, :title, 0, :htag, '
            . ":pos, '*', :variant, 'raw', :bclass, "
            . ':params, :lang, :access, :assign, :menus, '
            . "1, {$activeValSql}1, 1, 1)"
        );

        $widgets = [
            [
                'wkey'    => 'cms_hero_main',
                'ptype'   => 'layout_block',
                'wtype'   => 'hero_banner',
                'title'   => 'CMS Hero Banner (PL)',
                'htag'    => 'h1',
                'pos'     => 'hero-banner',
                'variant' => 'default',
                'bclass'  => HeroBannerWidgetBlock::class,
                'params'  => $plCatalog['seed_widget_hero_json'] ?? '',
                'assign'  => 'selected',
                'menus'   => '4110',
            ],
            [
                'wkey'    => 'cms_home_pillars',
                'ptype'   => 'layout_block',
                'wtype'   => 'feature_pillars',
                'title'   => 'CMS Trust Pillars (PL)',
                'htag'    => 'h3',
                'pos'     => 'home-top',
                'variant' => 'card',
                'bclass'  => FeaturePillarsWidgetBlock::class,
                'params'  => $plCatalog['seed_widget_pillars_json'] ?? '',
                'assign'  => 'selected',
                'menus'   => '4110',
            ],
            [
                'wkey'    => 'cms_footer_about',
                'ptype'   => 'layout_block',
                'wtype'   => 'custom_html',
                'title'   => 'Footer About Block (PL)',
                'htag'    => 'h6',
                'pos'     => 'footer-about',
                'variant' => 'default',
                'bclass'  => CustomHtmlWidgetBlock::class,
                'params'  => $plCatalog['seed_widget_footer_about_json'] ?? '',
                'assign'  => 'all',
                'menus'   => null,
            ],
        ];

        foreach ($widgets as $w) {
            if ($w['params'] === '') {
                continue;
            }
            $check->execute([':key' => $w['wkey']]);
            if ($check->fetchColumn() !== false) {
                continue;
            }
            $insert->execute([
                ':wkey'    => $w['wkey'],
                ':ptype'   => $w['ptype'],
                ':wtype'   => $w['wtype'],
                ':title'   => $w['title'],
                ':htag'    => $w['htag'],
                ':pos'     => $w['pos'],
                ':variant' => $w['variant'],
                ':bclass'  => $w['bclass'],
                ':params'  => $w['params'],
                ':lang'    => 'pl',
                ':access'  => 'guest',
                ':assign'  => $w['assign'],
                ':menus'   => $w['menus'],
            ]);
        }
    }

    /**
     * @param array<string, array<string, string>> $catalogsByLocale
     */
    private function seedBaselineNotifications(PDO $pdo, string $prefix, array $catalogsByLocale): void
    {
        $rawTable = $prefix . 'mod_notifications_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $rawTable);
        if (!isset($cols['language_code'], $cols['display_mode'], $cols['message'])) {
            return;
        }

        $safeTable = SqlIdentifierValidator::quote($rawTable);
        $check = $pdo->prepare(
            "SELECT `id` FROM {$safeTable} WHERE `display_mode` = 'banner' AND `language_code` = :lang LIMIT 1"
        );
        $insert = $pdo->prepare(
            "INSERT INTO {$safeTable} ("
            . '`title`, `type`, `display_mode`, `pill_text`, `message`, `cta_label`, `target_url`, '
            . '`language_code`, `view_access`, `sort_order`, `is_read`, `status`, `special_access`, '
            . '`created_by`, `owner`'
            . self::SQL_VALUES_KEYWORD
            . ":title, 'promo', 'banner', :pill, :msg, :cta, :url, :lang, 'guest', 10, 0, 'active', 1, 1, 1)"
        );

        foreach ($catalogsByLocale as $locale => $catalog) {
            $rawJson = $catalog['seed_widget_announcement_json'] ?? '';
            $decoded = $rawJson !== '' ? json_decode($rawJson, true) : null;
            if (!is_array($decoded) || trim((string) ($decoded['message'] ?? '')) === '') {
                continue;
            }
            $check->execute([':lang' => $locale]);
            if ($check->fetchColumn() !== false) {
                continue;
            }
            $msg = trim((string) $decoded['message']);
            $insert->execute([
                ':title' => mb_substr($msg, 0, 180),
                ':pill'  => trim((string) ($decoded['pill_text'] ?? '')),
                ':msg'   => $msg,
                ':cta'   => trim((string) ($decoded['cta_label'] ?? '')),
                ':url'   => trim((string) ($decoded['cta_url'] ?? '/cms/products')),
                ':lang'  => $locale,
            ]);
        }
    }
}
