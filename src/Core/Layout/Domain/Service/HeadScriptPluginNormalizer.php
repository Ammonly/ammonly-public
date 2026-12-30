<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Normalizes `<head>`-scoped plugin rows (`google_tag`) so operators can create or edit them
 * without manually setting `position_code`, `chrome`, or `block_class`.
 *
 * @package App\Core\Layout\Domain\Service
 */
final readonly class HeadScriptPluginNormalizer
{
    public const string POSITION_HEAD_SCRIPTS = 'head-scripts';
    public const string POSITION_BODY_START = 'body-start';
    public const string WIDGET_TYPE_GOOGLE_TAG = 'google_tag';
    public const string GOOGLE_TAG_BLOCK_FQCN =
        'App\\Plugins\\Seo\\GoogleTag\\Presentation\\Block\\GoogleTagPluginBlock';

    /**
     * Returns true when `$positionCode` renders inside HTML `<head>` and must never be wrapped
     * in `<div>` chrome or `?tp=1` visual inspector frames inside `<head>`.
     */
    public static function isHeadPosition(string $positionCode): bool
    {
        return in_array(strtolower(trim($positionCode)), [self::POSITION_HEAD_SCRIPTS, 'head'], true);
    }

    /**
     * Normalizes a `layout_widgets` record row for `<head>` script archetypes (`google_tag`).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function normalizePluginRow(array $row): array
    {
        $widgetType = strtolower(trim((string) ($row['widget_type'] ?? '')));
        $blockClass = trim((string) ($row['block_class'] ?? ''));
        $isGoogleTag = $widgetType === self::WIDGET_TYPE_GOOGLE_TAG
            || str_ends_with($blockClass, 'GoogleTagPluginBlock');

        if (!$isGoogleTag) {
            return $row;
        }

        $row['widget_type'] = self::WIDGET_TYPE_GOOGLE_TAG;
        $row['position_code'] = self::POSITION_HEAD_SCRIPTS;
        $row['chrome'] = 'raw';
        $row['show_title'] = 0;

        if (
            $blockClass === ''
            || str_ends_with($blockClass, 'CustomHtmlWidgetBlock')
            || str_ends_with($blockClass, 'GoogleTagPluginBlock')
        ) {
            $row['block_class'] = self::GOOGLE_TAG_BLOCK_FQCN;
        }

        return $row;
    }
}
