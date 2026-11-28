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
use PDO;
use Exception;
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
        $floatVal = (float) $canonical;
        $isNegative = ($floatVal < 0.0);
        $absVal = abs($floatVal);

        $prec = $decimals ?? ($this->parser->hasDecimalPart($canonical) ? 2 : 0);
        $formatted = number_format(
            $absVal,
            $prec,
            $active->getActualDecimalSeparator(),
            $active->getActualThousandsSeparator()
        );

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
        $floatVal = (float) $canonical;
        $isNegative = ($floatVal < 0.0);
        $absVal = abs($floatVal);

        $prec = $decimals ?? $active->currencyPrecision;
        $formattedNumber = number_format(
            $absVal,
            $prec,
            $active->getActualDecimalSeparator(),
            $active->getActualThousandsSeparator()
        );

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
        $intVal = (int) round((float) $canonical);
        $isNegative = ($intVal < 0);
        $absVal = abs($intVal);

        $formatted = number_format(
            $absVal,
            0,
            $active->getActualDecimalSeparator(),
            $active->getActualThousandsSeparator()
        );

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
        $floatVal = (float) $canonical;
        $isNegative = ($floatVal < 0.0);
        $absVal = abs($floatVal);

        $formatted = number_format(
            $absVal,
            $decimals,
            $active->getActualDecimalSeparator(),
            $active->getActualThousandsSeparator()
        );

        $result = $formatted . ' %';
        return $isNegative ? '-' . $result : $result;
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
