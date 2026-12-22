<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Format\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Format\Domain\Model\UserNumberFormatSettings;
use App\Core\Format\Domain\Service\NumberFormatterInterface;
use App\Core\Format\Domain\Service\NumberParserInterface;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Exception;
use PDO;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Unified Application Service for Number & Currency Formatting and Parsing.
 *
 * Integrates Yii3 CurrentUser and SessionInterface to provide context-aware,
 * user-personalized formatting across the entire Ammonly platform.
 *
 * @package App\Core\Format\Application\Service
 */
final class UserNumberFormatService implements NumberFormatterInterface, NumberParserInterface
{
    private const string SESSION_KEY = 'user_number_format';

    /** @var array<string, string> Standard currency symbol mapping. */
    private const array CURRENCY_SYMBOLS = [
        'PLN' => "z\u{0142}",
        'EUR' => '€',
        'USD' => '$',
        'GBP' => '£',
        'CHF' => 'CHF',
        'JPY' => '¥',
        'CAD' => 'CA$',
        'AUD' => 'AU$',
        'SEK' => 'kr',
        'NOK' => 'kr',
        'DKK' => 'kr',
        'CZK' => 'Kč',
        'HUF' => 'Ft',
        'UAH' => '₴',
    ];

    private readonly string $tablePrefix;
    private NumberCanonicalParser $parser;

    /**
     * @param CurrentUser|null $currentUser Optional Yii3 CurrentUser service.
     * @param SessionInterface|null $session Optional Yii3 SessionInterface service.
     * @param PDO|null $pdo Database connection for loading persistent settings.
     * @param string|null $tablePrefix Multi-tenant database table prefix.
     * @param NumberCanonicalParser|null $parser Optional canonical number parser.
     */
    public function __construct(
        private readonly ?CurrentUser $currentUser = null,
        private readonly ?SessionInterface $session = null,
        private readonly ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?NumberCanonicalParser $parser = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->parser = $parser ?? new NumberCanonicalParser();
    }

    /**
     * Resolves the active UserNumberFormatSettings for the current execution context.
     *
     * @return UserNumberFormatSettings Active settings instance.
     */
    public function getActiveSettings(): UserNumberFormatSettings
    {
        if ($this->session !== null && $this->session->has(self::SESSION_KEY)) {
            $cached = $this->session->get(self::SESSION_KEY);
            if (is_array($cached)) {
                return UserNumberFormatSettings::fromArray($cached);
            }
        }

        $userId = $this->currentUser?->getId();
        if ($userId !== null && $userId !== '' && (int) $userId > 0 && $this->pdo !== null) {
            $loaded = $this->loadSettingsFromDatabase((int) $userId);
            if ($loaded !== null) {
                if ($this->session !== null) {
                    $this->session->set(self::SESSION_KEY, $loaded->toArray());
                }
                return $loaded;
            }
        }

        return UserNumberFormatSettings::default();
    }

    /**
     * Invalidates cached number formatting settings in session.
     */
    public function clearSessionCache(): void
    {
        if ($this->session !== null) {
            $this->session->remove(self::SESSION_KEY);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function formatNumber(
        float|int|string|null $value,
        ?int $decimals = null,
        ?UserNumberFormatSettings $settings = null
    ): string {
        $canonical = $this->parseToCanonical($value, $settings);
        if ($canonical === null) {
            return '';
        }

        $active = $settings ?? $this->getActiveSettings();
        $prec = max(0, $decimals ?? ($this->parser->hasDecimalPart($canonical) ? 2 : 0));
        [$isNegative, $formatted] = $this->formatExactAbsolute($canonical, $prec, $active);

        return $isNegative ? '-' . $formatted : $formatted;
    }

    /**
     * {@inheritdoc}
     */
    public function formatCurrency(
        float|int|string|null $value,
        string $currency = 'PLN',
        ?int $decimals = null,
        ?UserNumberFormatSettings $settings = null
    ): string {
        $canonical = $this->parseToCanonical($value, $settings);
        if ($canonical === null) {
            return '';
        }

        $active = $settings ?? $this->getActiveSettings();
        $prec = max(0, $decimals ?? $active->currencyPrecision);
        [$isNegative, $formattedNumber] = $this->formatExactAbsolute($canonical, $prec, $active);

        $currCode = strtoupper(trim($currency));
        $currencyText = $active->currencyDisplayMode === UserNumberFormatSettings::MODE_CODE
            ? $currCode
            : (self::CURRENCY_SYMBOLS[$currCode] ?? $currCode);

        $assembled = match ($active->currencyPlacement) {
            UserNumberFormatSettings::PLACEMENT_AFTER_NOSPACE  => $formattedNumber . $currencyText,
            UserNumberFormatSettings::PLACEMENT_BEFORE_SPACE   => $currencyText . ' ' . $formattedNumber,
            UserNumberFormatSettings::PLACEMENT_BEFORE_NOSPACE => $currencyText . $formattedNumber,
            default                                            => $formattedNumber . ' ' . $currencyText,
        };

        if ($isNegative) {
            return match ($active->negativeFormat) {
                UserNumberFormatSettings::NEGATIVE_PARENTHESES   => '(' . $assembled . ')',
                UserNumberFormatSettings::NEGATIVE_MINUS_SUFFIX  => $assembled . '-',
                default                                          => '-' . $assembled,
            };
        }

        return $assembled;
    }

    /**
     * {@inheritdoc}
     */
    public function formatInteger(
        int|string|null $value,
        ?UserNumberFormatSettings $settings = null
    ): string {
        $canonical = $this->parseToCanonical($value, $settings);
        if ($canonical === null) {
            return '';
        }

        $active = $settings ?? $this->getActiveSettings();
        [$isNegative, $formatted] = $this->formatExactAbsolute($canonical, 0, $active);

        return $isNegative ? '-' . $formatted : $formatted;
    }

    /**
     * {@inheritdoc}
     */
    public function formatPercent(
        float|int|string|null $value,
        int $decimals = 2,
        ?UserNumberFormatSettings $settings = null
    ): string {
        $canonical = $this->parseToCanonical($value, $settings);
        if ($canonical === null) {
            return '';
        }

        $active = $settings ?? $this->getActiveSettings();
        [$isNegative, $formatted] = $this->formatExactAbsolute($canonical, max(0, $decimals), $active);
        $result = $formatted . ' %';

        return $isNegative ? '-' . $result : $result;
    }

    /**
     * Rounds a canonical numeric string via arbitrary-precision BigDecimal and determines sign post-rounding.
     *
     * @return array{0: bool, 1: string}
     */
    private function formatExactAbsolute(
        string $canonical,
        int $scale,
        UserNumberFormatSettings $active
    ): array {
        try {
            $scaled = BigDecimal::of($canonical)->toScale($scale, RoundingMode::HalfUp);
            $isNegative = $scaled->isNegative();
            $parts = explode('.', (string) $scaled->abs(), 2);
            $groupedInt = $this->groupDigits($parts[0], $active->getActualThousandsSeparator());
            $fracPart = $parts[1] ?? '';
            $formatted = $fracPart !== ''
                ? $groupedInt . $active->getActualDecimalSeparator() . $fracPart
                : $groupedInt;

            return [$isNegative, $formatted];
        } catch (MathException) {
            $rounded = round((float) $canonical, $scale);
            $formatted = number_format(
                abs($rounded),
                $scale,
                $active->getActualDecimalSeparator(),
                $active->getActualThousandsSeparator()
            );

            return [$rounded < 0.0, $formatted];
        }
    }

    private function groupDigits(string $digits, string $thousandsSep): string
    {
        $len = strlen($digits);
        if ($thousandsSep === '' || $len <= 3) {
            return $digits;
        }
        $headLen = $len % 3;
        $chunks = $headLen > 0 ? [substr($digits, 0, $headLen)] : [];
        for ($offset = $headLen; $offset < $len; $offset += 3) {
            $chunks[] = substr($digits, $offset, 3);
        }

        return implode($thousandsSep, $chunks);
    }

    /**
     * {@inheritdoc}
     */
    public function parseToCanonical(mixed $inputValue, ?UserNumberFormatSettings $settings = null): ?string
    {
        $active = $settings ?? $this->getActiveSettings();
        return $this->parser->parseToCanonical($inputValue, $active);
    }

    /**
     * {@inheritdoc}
     */
    public function parseFloat(mixed $inputValue, ?UserNumberFormatSettings $settings = null): ?float
    {
        $canonical = $this->parseToCanonical($inputValue, $settings);
        return $canonical !== null ? (float) $canonical : null;
    }

    /**
     * Statically parses input to float with fallback value.
     *
     * @param mixed $inputValue Input value.
     * @param float $default Fallback value if parsing fails.
     * @return float Parsed float or default.
     */
    public static function parseToFloat(mixed $inputValue, float $default = 0.0): float
    {
        $service = new self();
        $res = $service->parseFloat($inputValue);
        return $res ?? $default;
    }

    /**
     * Statically parses input to integer with fallback value.
     *
     * @param mixed $inputValue Input value.
     * @param int $default Fallback value if parsing fails.
     * @return int Parsed integer or default.
     */
    public static function parseToInt(mixed $inputValue, int $default = 0): int
    {
        $service = new self();
        $res = $service->parseInt($inputValue);
        return $res ?? $default;
    }

    /**
     * {@inheritdoc}
     */
    public function parseInt(mixed $inputValue, ?UserNumberFormatSettings $settings = null): ?int
    {
        if (is_int($inputValue)) {
            return $inputValue;
        }

        $canonical = $this->parseToCanonical($inputValue, $settings);
        if ($canonical === null) {
            return null;
        }

        return (preg_match('/^-?\d+$/', $canonical) && $canonical === (string) (int) $canonical)
            ? (int) $canonical
            : (int) round((float) $canonical);
    }

    private function resolveUsersTable(): string
    {
        $tier = AppTier::tryFromPrefix($this->tablePrefix);
        if ($tier !== null) {
            return $tier->usersTable();
        }

        return $this->tablePrefix . 'mod_users_records';
    }

    /**
     * Loads user formatting settings from persistent storage.
     */
    private function loadSettingsFromDatabase(int $userId): ?UserNumberFormatSettings
    {
        if ($this->pdo === null || $this->tablePrefix === AppTier::PREFIX_HELPDESK) {
            return null;
        }

        $tableName = $this->resolveUsersTable();
        $sql = "SELECT `number_format_preset`, `decimal_separator`, `thousands_separator`,
                       `currency_symbol_placement`, `currency_display_mode`, `currency_decimal_places`,
                       `negative_number_format`
                FROM {$tableName}
                WHERE `id` = :id
                LIMIT 1";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (is_array($row)) {
                return UserNumberFormatSettings::fromArray($row);
            }
        } catch (Exception $e) {
            error_log('[UserNumberFormatService] Failed loading user settings: ' . $e->getMessage());
        }

        return null;
    }
}
