<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * SSTI-safe allowlisted merge-token resolver for storefront HTML blocks and CMS pages.
 *
 * Expands `{{ store.<token> }}` placeholders exclusively from `StorefrontConfigService`
 * with strict HTML entity escaping (`ENT_QUOTES`). Unknown tokens remain untouched or empty.
 *
 * @package App\Modules\Shop\Application\Service
 */
final readonly class StorefrontTokenResolver
{
    private const string TOKEN_PATTERN = '/\{\{\s*store\.([a-z0-9_]+)\s*\}\}/i';

    public function __construct(
        private ?StorefrontConfigService $configService = null
    ) {
    }

    /**
     * Expands allowlisted `{{ store.* }}` tokens inside an HTML fragment.
     */
    public function resolve(string $html): string
    {
        if (!str_contains($html, '{{') || !str_contains(strtolower($html), 'store.')) {
            return $html;
        }
        $cfg = $this->configService ?? new StorefrontConfigService();
        $map = $this->buildTokenMap($cfg);

        return (string) preg_replace_callback(
            self::TOKEN_PATTERN,
            static function (array $matches) use ($map): string {
                $key = strtolower($matches[1]);

                return $map[$key] ?? '';
            },
            $html
        );
    }

    /**
     * Returns metadata catalog of available tokens for Visual Studio insertion menus.
     *
     * @return list<array{token: string, label: string, description: string}>
     */
    public static function availableTokens(): array
    {
        return [
            ['token' => '{{ store.company_name }}', 'label' => 'Company Name', 'description' => 'Store legal name'],
            ['token' => '{{ store.address }}', 'label' => 'Full Address', 'description' => 'Street, ZIP, city'],
            ['token' => '{{ store.nip }}', 'label' => 'Tax ID (NIP)', 'description' => 'Merchant VAT / Tax ID'],
            ['token' => '{{ store.krs }}', 'label' => 'KRS Number', 'description' => 'Company registration no.'],
            ['token' => '{{ store.phone_link }}', 'label' => 'Phone Link', 'description' => 'Clickable tel: link'],
            ['token' => '{{ store.email_link }}', 'label' => 'Email Link', 'description' => 'Clickable mailto: link'],
            ['token' => '{{ store.hours }}', 'label' => 'Support Hours', 'description' => 'Customer service hours'],
            ['token' => '{{ store.iban }}', 'label' => 'Bank IBAN', 'description' => 'Merchant bank account'],
            [
                'token'       => '{{ store.contact_block }}',
                'label'       => 'Footer Contact Block',
                'description' => 'Full address',
            ],
        ];
    }

    /** @return array<string, string> */
    private function buildTokenMap(StorefrontConfigService $cfg): array
    {
        $company = $cfg->displayCompanyName();
        $street = $cfg->companyStreet();
        $postal = $cfg->companyPostalCode();
        $city = $cfg->companyCity();
        $nip = $cfg->companyNip();
        $krs = $cfg->companyKrs();
        $phone = $cfg->contactPhone();
        $email = $cfg->contactEmail();
        $hours = $cfg->supportHours();
        $iban = $cfg->bankIban();

        $cityPart = trim($postal . ' ' . $city);
        $addrParts = array_values(array_filter([$street, $cityPart], static fn(string $v): bool => $v !== ''));
        $address = implode(', ', $addrParts);

        return [
            'company_name'  => self::esc($company),
            'app_name'      => self::esc($cfg->appName()),
            'street'        => self::esc($street),
            'postal_code'   => self::esc($postal),
            'city'          => self::esc($city),
            'address'       => self::esc($address),
            'nip'           => self::esc($nip),
            'tax_id'        => self::esc($nip),
            'krs'           => self::esc($krs),
            'phone'         => self::esc($phone),
            'email'         => self::esc($email),
            'hours'         => self::esc($hours),
            'iban'          => self::esc($iban),
            'phone_link'    => $this->renderPhoneLink($phone),
            'email_link'    => $this->renderEmailLink($email),
            'contact_block' => $this->renderContactBlock($company, $address, $nip, $phone, $email),
        ];
    }

    private function renderPhoneLink(string $phone): string
    {
        if ($phone === '') {
            return '';
        }
        $href = (string) preg_replace('/[^0-9+]/', '', $phone);
        if ($href === '') {
            return self::esc($phone);
        }

        return '<a href="tel:' . self::esc($href) . '" class="shop-footer-link">'
            . '<i class="bi bi-telephone text-info me-1" aria-hidden="true"></i>'
            . '<span class="tabular-nums">' . self::esc($phone) . '</span></a>';
    }

    private function renderEmailLink(string $email): string
    {
        if ($email === '') {
            return '';
        }
        $escaped = self::esc($email);

        return '<a href="mailto:' . $escaped . '" class="shop-footer-link">'
            . '<i class="bi bi-envelope text-info me-1" aria-hidden="true"></i>'
            . '<span>' . $escaped . '</span></a>';
    }

    private function renderContactBlock(
        string $company,
        string $address,
        string $nip,
        string $phone,
        string $email
    ): string {
        $lines = [];
        if ($company !== '') {
            $lines[] = '<strong class="shop-text-heading">' . self::esc($company) . '</strong>';
        }
        if ($address !== '') {
            $lines[] = '<span><i class="bi bi-geo-alt text-info me-1" aria-hidden="true"></i>'
                . self::esc($address) . '</span>';
        }
        if ($nip !== '') {
            $lines[] = '<span class="extra-small">NIP: <span class="tabular-nums">'
                . self::esc($nip) . '</span></span>';
        }
        if ($phone !== '') {
            $lines[] = $this->renderPhoneLink($phone);
        }
        if ($email !== '') {
            $lines[] = $this->renderEmailLink($email);
        }
        if ($lines === []) {
            return '';
        }

        return '<address class="small shop-text-muted mb-3 fst-normal d-flex flex-column gap-1">'
            . implode('', $lines) . '</address>';
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
