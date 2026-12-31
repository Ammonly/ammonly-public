<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Domain\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable cryptographic catalog of official Apache-2.0 / MIT TinyASR runtime packs and language mappings.
 *
 * Every downloadable or offline-uploaded model file is verified against its canonical SHA-256 digest
 * and exact byte length before installation or cross-tier distribution.
 *
 * @package App\Core\Asr\Domain\Catalog
 */
final readonly class TinyAsrPackCatalog
{
    public const string DRIVER_KEY = 'tinyasr_local';
    public const string VAD_FILE = 'silero_vad.onnx.gz';
    public const string PARAGRAPH_FILE = 'tinypar.tpar.gz';

    /**
     * @var array<string, array{
     *     file: string,
     *     label: string,
     *     bytes: int,
     *     mb: float,
     *     sha256: string,
     *     languages: list<string>,
     *     isCore: bool
     * }>
     */
    private const array PACKS = [
        self::VAD_FILE => [
            'file'      => self::VAD_FILE,
            'label'     => 'Silero VAD (Voice Activity Detection)',
            'bytes'     => 1936861,
            'mb'        => 1.9,
            'sha256'    => '4f4fd094f7d05a852d037c5c190c91fd2c0b87047f4f788da63ad7322e7fbc13',
            'languages' => [],
            'isCore'    => true,
        ],
        self::PARAGRAPH_FILE => [
            'file'      => self::PARAGRAPH_FILE,
            'label'     => 'TinyPar (Paragraph & Sentence Boundary Model)',
            'bytes'     => 714826,
            'mb'        => 0.7,
            'sha256'    => 'cc84c450dd4e4fd84932e09f1e4154cced22ce2026a2e949d26ceeca072a4d50',
            'languages' => [],
            'isCore'    => true,
        ],
        'pl-cs-sk.tzf.gz' => [
            'file'      => 'pl-cs-sk.tzf.gz',
            'label'     => 'Polish, Czech, Slovak',
            'bytes'     => 31813763,
            'mb'        => 31.8,
            'sha256'    => '66ecf9a7b787e9dc77e8b1eb56357e38f309101ea8c531825b34961f8da891fd',
            'languages' => ['pl', 'cs', 'sk'],
            'isCore'    => false,
        ],
        'en-ru-uk.tzf.gz' => [
            'file'      => 'en-ru-uk.tzf.gz',
            'label'     => 'English, Ukrainian, Russian',
            'bytes'     => 33400935,
            'mb'        => 33.4,
            'sha256'    => '5215d4e6c90b9c119f1267862d83833ba5b6ea9c28c5df4ebefe4265e26f2f53',
            'languages' => ['en', 'uk', 'ru'],
            'isCore'    => false,
        ],
        'fr-de.tzf.gz' => [
            'file'      => 'fr-de.tzf.gz',
            'label'     => 'German, French',
            'bytes'     => 32274593,
            'mb'        => 32.3,
            'sha256'    => 'bad824503ae2250abab9004e36e863746e540209e01200a2294314e185a6b226',
            'languages' => ['de', 'fr'],
            'isCore'    => false,
        ],
        'en-es-it-pt.tzf.gz' => [
            'file'      => 'en-es-it-pt.tzf.gz',
            'label'     => 'Spanish, Italian, Portuguese',
            'bytes'     => 32201841,
            'mb'        => 32.2,
            'sha256'    => '7f2dcfcf16abd076769291aff538afa48ae08697c1ec69b90c7b9896f28b2e20',
            'languages' => ['es', 'it', 'pt'],
            'isCore'    => false,
        ],
        'nl-sv-no-da-is-af.tzf.gz' => [
            'file'      => 'nl-sv-no-da-is-af.tzf.gz',
            'label'     => 'Dutch, Swedish, Norwegian, Danish, Icelandic',
            'bytes'     => 38278216,
            'mb'        => 38.3,
            'sha256'    => 'f3953e13b986071c11fc333ae6d9ca973fc0a67e9364fb5203e4ac7082e8d234',
            'languages' => ['nl', 'sv', 'no', 'da', 'is'],
            'isCore'    => false,
        ],
        'hu-fi-et.tzf.gz' => [
            'file'      => 'hu-fi-et.tzf.gz',
            'label'     => 'Hungarian, Finnish, Estonian',
            'bytes'     => 37774766,
            'mb'        => 37.8,
            'sha256'    => '1a9748a89206e1dd0d34111d36e9c26e6ce81118da9258287601adcaaebca353',
            'languages' => ['hu', 'fi', 'et'],
            'isCore'    => false,
        ],
        'ro-sq.tzf.gz' => [
            'file'      => 'ro-sq.tzf.gz',
            'label'     => 'Romanian, Albanian',
            'bytes'     => 36809390,
            'mb'        => 36.8,
            'sha256'    => '3ded1e7a2330cf38ebabbf1521d90f91ab6f3c32fbf01be009910fc190546d91',
            'languages' => ['ro', 'sq'],
            'isCore'    => false,
        ],
        'lt-lv.tzf.gz' => [
            'file'      => 'lt-lv.tzf.gz',
            'label'     => 'Lithuanian, Latvian',
            'bytes'     => 36807639,
            'mb'        => 36.8,
            'sha256'    => '908d833e27a77289c20ff114b9567e45836d33eb7b79af037df649906b7d6991',
            'languages' => ['lt', 'lv'],
            'isCore'    => false,
        ],
        'bg-sr-hr-bs-sl-mk.tzf.gz' => [
            'file'      => 'bg-sr-hr-bs-sl-mk.tzf.gz',
            'label'     => 'Croatian, Slovenian, Bulgarian, Serbian',
            'bytes'     => 36792910,
            'mb'        => 36.8,
            'sha256'    => '5a0818f88129b4ca15a6e5684901329a056661d9b8b8025d69ac8bb242d9d189',
            'languages' => ['hr', 'sl', 'bg', 'sr', 'bs', 'mk'],
            'isCore'    => false,
        ],
        'tr-az.tzf.gz' => [
            'file'      => 'tr-az.tzf.gz',
            'label'     => 'Turkish, Azerbaijani',
            'bytes'     => 31313496,
            'mb'        => 31.3,
            'sha256'    => '8c24de3262e4615cb0734a32be7ebf9e48eaddf60d9a9bfd4f95d16bb0691a78',
            'languages' => ['tr', 'az'],
            'isCore'    => false,
        ],
        'el.tzf.gz' => [
            'file'      => 'el.tzf.gz',
            'label'     => 'Greek',
            'bytes'     => 35845004,
            'mb'        => 35.8,
            'sha256'    => 'd3f8672c1908d2bcc34c92ee33b32ea89deea0c0e94559b923d5b4a7f3cc2361',
            'languages' => ['el'],
            'isCore'    => false,
        ],
        'ar.tzf.gz' => [
            'file'      => 'ar.tzf.gz',
            'label'     => 'Arabic',
            'bytes'     => 31288180,
            'mb'        => 31.3,
            'sha256'    => 'ab77dcb6a17fd2b4b0d0ecf1534f6b1147ab28dbabcd6e5a4c4340bdd5eeb4e3',
            'languages' => ['ar'],
            'isCore'    => false,
        ],
        'zh.tzf.gz' => [
            'file'      => 'zh.tzf.gz',
            'label'     => 'Chinese (Simplified & Traditional)',
            'bytes'     => 37248428,
            'mb'        => 37.2,
            'sha256'    => '533cd1ccf30fc6f4e0308dfa81f80f0323bacc51a927c1850a24e7a8e176bb59',
            'languages' => ['zh'],
            'isCore'    => false,
        ],
        'ja.tzf.gz' => [
            'file'      => 'ja.tzf.gz',
            'label'     => 'Japanese',
            'bytes'     => 38764152,
            'mb'        => 38.8,
            'sha256'    => 'a45ae9ceefd835f445129186d305162ee40a2c7603b2c8bd762e4a51cbb303d7',
            'languages' => ['ja'],
            'isCore'    => false,
        ],
        'ko.tzf.gz' => [
            'file'      => 'ko.tzf.gz',
            'label'     => 'Korean',
            'bytes'     => 37771646,
            'mb'        => 37.8,
            'sha256'    => '90628502ceb88b0d06f7d47a0d01f2a2c5be7ff5df940050c8a58837396a24f0',
            'languages' => ['ko'],
            'isCore'    => false,
        ],
    ];

    /** @var array<string, array{name: string, native: string, modelCode: string}> */
    private const array LANGUAGE_META = [
        'pl' => ['name' => 'Polish', 'native' => 'Polski', 'modelCode' => 'pl'],
        'en' => ['name' => 'English', 'native' => 'English', 'modelCode' => 'en'],
        'de' => ['name' => 'German', 'native' => 'Deutsch', 'modelCode' => 'de'],
        'fr' => ['name' => 'French', 'native' => 'Français', 'modelCode' => 'fr'],
        'es' => ['name' => 'Spanish', 'native' => 'Español', 'modelCode' => 'es'],
        'it' => ['name' => 'Italian', 'native' => 'Italiano', 'modelCode' => 'it'],
        'pt' => ['name' => 'Portuguese', 'native' => 'Português', 'modelCode' => 'pt'],
        'uk' => ['name' => 'Ukrainian', 'native' => 'Українська', 'modelCode' => 'uk'],
        'cs' => ['name' => 'Czech', 'native' => 'Čeština', 'modelCode' => 'cs'],
        'sk' => ['name' => 'Slovak', 'native' => 'Slovenčina', 'modelCode' => 'sk'],
        'nl' => ['name' => 'Dutch', 'native' => 'Nederlands', 'modelCode' => 'nl'],
        'sv' => ['name' => 'Swedish', 'native' => 'Svenska', 'modelCode' => 'sv'],
        'no' => ['name' => 'Norwegian', 'native' => 'Norsk', 'modelCode' => 'no-Bokmål'],
        'da' => ['name' => 'Danish', 'native' => 'Dansk', 'modelCode' => 'da'],
        'is' => ['name' => 'Icelandic', 'native' => 'Íslenska', 'modelCode' => 'is'],
        'hu' => ['name' => 'Hungarian', 'native' => 'Magyar', 'modelCode' => 'hu'],
        'fi' => ['name' => 'Finnish', 'native' => 'Suomi', 'modelCode' => 'fi'],
        'et' => ['name' => 'Estonian', 'native' => 'Eesti', 'modelCode' => 'et'],
        'ro' => ['name' => 'Romanian', 'native' => 'Română', 'modelCode' => 'ro'],
        'sq' => ['name' => 'Albanian', 'native' => 'Shqip', 'modelCode' => 'sq'],
        'lt' => ['name' => 'Lithuanian', 'native' => 'Lietuvių', 'modelCode' => 'lt'],
        'lv' => ['name' => 'Latvian', 'native' => 'Latviešu', 'modelCode' => 'lv'],
        'hr' => ['name' => 'Croatian', 'native' => 'Hrvatski', 'modelCode' => 'hr'],
        'sl' => ['name' => 'Slovenian', 'native' => 'Slovenščina', 'modelCode' => 'sl'],
        'bg' => ['name' => 'Bulgarian', 'native' => 'Български', 'modelCode' => 'bg'],
        'sr' => ['name' => 'Serbian', 'native' => 'Srpski', 'modelCode' => 'sr_latn'],
        'bs' => ['name' => 'Bosnian', 'native' => 'Bosanski', 'modelCode' => 'bs'],
        'mk' => ['name' => 'Macedonian', 'native' => 'Македонски', 'modelCode' => 'mk'],
        'tr' => ['name' => 'Turkish', 'native' => 'Türkçe', 'modelCode' => 'tr'],
        'az' => ['name' => 'Azerbaijani', 'native' => 'Azərbaycan', 'modelCode' => 'az'],
        'el' => ['name' => 'Greek', 'native' => 'Ελληνικά', 'modelCode' => 'el'],
        'ar' => ['name' => 'Arabic', 'native' => 'العربية', 'modelCode' => 'ar'],
        'zh' => ['name' => 'Chinese', 'native' => '中文', 'modelCode' => 'zh-Hans'],
        'ja' => ['name' => 'Japanese', 'native' => '日本語', 'modelCode' => 'ja'],
        'ko' => ['name' => 'Korean', 'native' => '한국어', 'modelCode' => 'ko'],
        'ru' => ['name' => 'Russian', 'native' => 'Русский', 'modelCode' => 'ru'],
    ];

    /**
     * @return array<string, array{
     *     file: string,
     *     label: string,
     *     bytes: int,
     *     mb: float,
     *     sha256: string,
     *     languages: list<string>,
     *     isCore: bool
     * }>
     */
    public static function allPacks(): array
    {
        return self::PACKS;
    }

    /**
     * @return array{
     *     file: string,
     *     label: string,
     *     bytes: int,
     *     mb: float,
     *     sha256: string,
     *     languages: list<string>,
     *     isCore: bool
     * }|null
     */
    public static function findPack(string $fileName): ?array
    {
        $clean = strtolower(trim($fileName));

        return self::PACKS[$clean] ?? null;
    }

    public static function isAllowedRuntimeFile(string $fileName): bool
    {
        return self::findPack($fileName) !== null;
    }

    /** @return list<string> */
    public static function corePackFiles(): array
    {
        return [self::VAD_FILE, self::PARAGRAPH_FILE];
    }

    public static function resolvePackFileForLanguage(string $languageCode): ?string
    {
        $code = self::normalizeLanguageCode($languageCode);
        foreach (self::PACKS as $file => $meta) {
            if (!$meta['isCore'] && in_array($code, $meta['languages'], true)) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @return array{code: string, name: string, native: string, modelCode: string, packFile: string, mb: float}|null
     */
    public static function describeLanguage(string $languageCode): ?array
    {
        $code = self::normalizeLanguageCode($languageCode);
        $packFile = self::resolvePackFileForLanguage($code);
        $meta = self::LANGUAGE_META[$code] ?? null;
        if ($packFile === null || $meta === null) {
            return null;
        }
        $pack = self::PACKS[$packFile];

        return [
            'code'      => $code,
            'name'      => $meta['name'],
            'native'    => $meta['native'],
            'modelCode' => $meta['modelCode'],
            'packFile'  => $packFile,
            'mb'        => $pack['mb'],
        ];
    }

    /**
     * @return list<array{code: string, name: string, native: string, modelCode: string, packFile: string, mb: float}>
     */
    public static function allSupportedLanguages(): array
    {
        $out = [];
        foreach (array_keys(self::LANGUAGE_META) as $code) {
            $desc = self::describeLanguage($code);
            if ($desc !== null) {
                $out[] = $desc;
            }
        }

        return $out;
    }

    public static function normalizeLanguageCode(string $rawCode): string
    {
        $trimmed = strtolower(trim($rawCode));
        $primary = explode('-', str_replace('_', '-', $trimmed))[0];

        return preg_match('/^[a-z]{2,3}$/', $primary) === 1 ? $primary : '';
    }
}
