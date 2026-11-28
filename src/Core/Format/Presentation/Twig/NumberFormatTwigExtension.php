<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Format\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Format\Application\Service\UserNumberFormatService;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;

/**
 * Twig Extension providing localized number and currency formatting filters and functions.
 *
 * @package App\Core\Format\Presentation\Twig
 */
final class NumberFormatTwigExtension extends AbstractAttributeTwigExtension
{
    public function __construct(
        private readonly UserNumberFormatService $formatService
    ) {
    }

    #[AsTwigFilter('user_number')]
    public function filterNumber(float|int|string|null $value, ?int $decimals = null): string
    {
        return $this->formatService->formatNumber($value, $decimals);
    }

    #[AsTwigFilter('user_currency')]
    public function filterCurrency(
        float|int|string|null $value,
        string $currency = 'PLN',
        ?int $decimals = null
    ): string {
        return $this->formatService->formatCurrency($value, $currency, $decimals);
    }

    #[AsTwigFilter('user_integer')]
    public function filterInteger(int|string|null $value): string
    {
        return $this->formatService->formatInteger($value);
    }

    #[AsTwigFilter('user_percent')]
    public function filterPercent(float|int|string|null $value, int $decimals = 2): string
    {
        return $this->formatService->formatPercent($value, $decimals);
    }

    /**
     * @return array<string, mixed>
     */
    #[AsTwigFunction('user_number_format_config')]
    public function getConfig(): array
    {
        return $this->formatService->getActiveSettings()->toArray();
    }

    #[AsTwigFunction('user_number_preset')]
    public function getPreset(): string
    {
        return $this->formatService->getActiveSettings()->preset;
    }

    #[AsTwigFunction('user_decimal_sep')]
    public function getDecimalSeparator(): string
    {
        return $this->formatService->getActiveSettings()->getActualDecimalSeparator();
    }

    #[AsTwigFunction('user_thousands_sep')]
    public function getThousandsSeparator(): string
    {
        return $this->formatService->getActiveSettings()->getActualThousandsSeparator();
    }

    #[AsTwigFunction('user_currency_placement')]
    public function getCurrencyPlacement(): string
    {
        return $this->formatService->getActiveSettings()->currencyPlacement;
    }

    #[AsTwigFunction('user_currency_mode')]
    public function getCurrencyDisplayMode(): string
    {
        return $this->formatService->getActiveSettings()->currencyDisplayMode;
    }

    #[AsTwigFunction('user_currency_decimals')]
    public function getCurrencyDecimals(): int
    {
        return $this->formatService->getActiveSettings()->currencyPrecision;
    }

    #[AsTwigFunction('format_currency')]
    public function formatCurrencyFn(
        float|int|string|null $value,
        string $currency = 'PLN',
        ?int $decimals = null
    ): string {
        return $this->filterCurrency($value, $currency, $decimals);
    }

    #[AsTwigFunction('format_number')]
    public function formatNumberFn(float|int|string|null $value, ?int $decimals = null): string
    {
        return $this->filterNumber($value, $decimals);
    }
}
