<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Seller Identity & Registration Details Widget Block (`{{ plugin:store_identity }}`).
 *
 * Reads merchant legal, address, registration (NIP, KRS, REGON, BDO), contact, website, and
 * settlement IBAN fields from `StorefrontConfigService` (backed by Shop Organizational Structure
 * `s_mod_structure_records`) so legal and contact pages always reflect live organization records.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class StoreIdentityWidgetBlock implements BlockInterface
{
    private const string ROW_COL_OPEN = '<div class="col-12 col-sm-6 d-flex align-items-start gap-2">';

    public function __construct(
        private ?StorefrontConfigService $configService = null,
        private ?TranslatorInterface $translator = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $cfg = $this->configService ?? new StorefrontConfigService();
        $lang = strtolower(trim((string) ($options['language_code'] ?? $cfg->defaultLocale())));

        $heading = trim((string) ($options['title'] ?? ''));
        if ($heading === '') {
            $heading = $this->t('identity_heading', 'Merchant & Data Controller Details', $lang);
        }

        $rows = array_merge(
            $this->buildCoreAndRegistrationRows($cfg, $lang),
            $this->buildContactAndSettlementRows($cfg, $lang)
        );

        return '<aside class="shop-store-identity shop-surface-card p-3.5 rounded-4 my-3">'
            . '<h3 class="h6 fw-bold shop-text-heading mb-3 d-flex align-items-center gap-2">'
            . '<i class="bi bi-patch-check-fill text-info" aria-hidden="true"></i>'
            . '<span>' . $this->esc($heading) . '</span></h3>'
            . '<div class="row g-2.5">' . implode('', $rows) . '</div></aside>';
    }

    /** @return list<string> */
    private function buildCoreAndRegistrationRows(StorefrontConfigService $cfg, string $lang): array
    {
        $addressParts = array_values(array_filter([
            $cfg->companyStreet(),
            trim($cfg->companyPostalCode() . ' ' . $cfg->companyCity()),
            $cfg->companyCountryDisplay(),
        ], static fn(string $v): bool => $v !== ''));
        $addressLine = $addressParts !== []
            ? implode(', ', $addressParts)
            : $this->t('identity_address_not_provided', 'Not specified', $lang);

        $rows = [
            $this->formatRow('bi-building', $this->t('identity_entity', 'Entity', $lang), $cfg->displayCompanyName()),
            $this->formatRow('bi-geo-alt', $this->t('identity_address', 'Address', $lang), $addressLine),
        ];

        $registrations = [
            ['bi-receipt', $this->t('identity_tax_id', 'Tax ID', $lang), $cfg->companyNip()],
            ['bi-journal-bookmark', $this->t('identity_krs', 'KRS', $lang), $cfg->companyKrs()],
            ['bi-hash', $this->t('identity_regon', 'REGON', $lang), $cfg->companyRegon()],
            ['bi-recycle', $this->t('identity_bdo', 'BDO', $lang), $cfg->companyBdo()],
        ];
        foreach ($registrations as [$icon, $label, $val]) {
            if ($val !== '') {
                $rows[] = $this->formatRow($icon, $label, $val);
            }
        }

        return $rows;
    }

    /** @return list<string> */
    private function buildContactAndSettlementRows(StorefrontConfigService $cfg, string $lang): array
    {
        $rows = [];
        $email = $cfg->contactEmail();
        if ($email !== '') {
            $rows[] = $this->formatLinkRow(
                'bi-envelope',
                'E-mail',
                'mailto:' . $email,
                $email,
                'small fw-semibold text-info text-decoration-none',
                false
            );
        }

        $phone = $cfg->contactPhone();
        if ($phone !== '') {
            $telDigits = (string) preg_replace('/[^\d+]/', '', $phone);
            $rows[] = $this->formatLinkRow(
                'bi-telephone',
                $this->t('identity_phone', 'Phone', $lang),
                'tel:' . $telDigits,
                $phone,
                'small fw-semibold shop-text-heading text-decoration-none',
                false
            );
        }

        $website = SafeStorefrontUrlFilter::sanitize($cfg->companyWebsite(), '');
        if ($website !== '' && preg_match('#^https?://#i', $website) === 1) {
            $rows[] = $this->formatLinkRow(
                'bi-globe',
                $this->t('identity_website', 'Website', $lang),
                $website,
                $website,
                'small fw-semibold text-info text-decoration-none',
                true
            );
        }

        $hours = $cfg->supportHours();
        if ($hours !== '') {
            $rows[] = $this->formatRow('bi-clock', $this->t('identity_hours', 'Support Hours', $lang), $hours);
        }

        $iban = $cfg->bankIban();
        if ($iban !== '') {
            $rows[] = $this->formatRow('bi-bank', $this->t('identity_iban', 'Bank Account', $lang), $iban);
        }

        return $rows;
    }

    private function formatRow(string $icon, string $label, string $value): string
    {
        return sprintf(
            self::ROW_COL_OPEN
            . '<i class="bi %s text-info mt-0.5" aria-hidden="true"></i>'
            . '<div><div class="extra-small shop-text-muted">%s</div>'
            . '<div class="small fw-semibold shop-text-heading">%s</div></div></div>',
            $this->esc($icon),
            $this->esc($label),
            $this->esc($value)
        );
    }

    private function formatLinkRow(
        string $icon,
        string $label,
        string $href,
        string $text,
        string $linkClass,
        bool $external,
    ): string {
        $extAttrs = $external ? ' target="_blank" rel="noopener noreferrer"' : '';

        return sprintf(
            self::ROW_COL_OPEN
            . '<i class="bi %s text-info mt-0.5" aria-hidden="true"></i>'
            . '<div><div class="extra-small shop-text-muted">%s</div>'
            . '<a href="%s" class="%s"%s>%s</a></div></div>',
            $this->esc($icon),
            $this->esc($label),
            $this->esc($href),
            $this->esc($linkClass),
            $extAttrs,
            $this->esc($text)
        );
    }

    private function esc(string $val): string
    {
        return htmlspecialchars($val, ENT_QUOTES, 'UTF-8');
    }

    private function t(string $key, string $fallback, string $locale): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $translated = $this->translator->translate($key, [], 'shop', $locale);
        return $translated !== $key && $translated !== '' ? $translated : $fallback;
    }
}
