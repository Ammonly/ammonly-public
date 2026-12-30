<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\StoreIdentity\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Seller Identity & Registration Details Page Plugin (`{{ plugin:store_identity }}`).
 *
 * Reads merchant legal, address, registration (NIP, KRS, REGON, BDO), contact, website, and
 * settlement IBAN fields from `CmsConfigService`.
 */
final readonly class StoreIdentityWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'compact'];

    public function __construct(
        private ?CmsConfigService $configService = null,
        ?TranslatorInterface $translator = null,
        ?TwigEnvironment $twig = null,
    ) {
        parent::__construct($twig, $translator);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return self::SUPPORTED_VARIANTS;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $cfg = $this->configService ?? new CmsConfigService();
        $lang = strtolower(trim((string) ($options['language_code'] ?? $cfg->defaultLocale())));

        $heading = trim((string) ($options['title'] ?? ''));
        if ($heading === '') {
            $heading = $this->t('identity_heading', 'Merchant & Data Controller Details', $lang);
        }

        $rows = array_merge(
            $this->buildCoreAndRegistrationRows($cfg, $lang),
            $this->buildContactAndSettlementRows($cfg, $lang),
        );

        return $this->renderPluginTemplate(
            'store_identity',
            [
                'variant' => $this->resolveVariant($options),
                'heading' => $heading,
                'rows'    => $rows,
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @return list<array{
     *     icon: string,
     *     label: string,
     *     value: string,
     *     href: string,
     *     link_class: string,
     *     external: bool
     * }>
     */
    private function buildCoreAndRegistrationRows(CmsConfigService $cfg, string $lang): array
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
            $this->plainRow('bi-building', $this->t('identity_entity', 'Entity', $lang), $cfg->displayCompanyName()),
            $this->plainRow('bi-geo-alt', $this->t('identity_address', 'Address', $lang), $addressLine),
        ];

        $registrations = [
            ['bi-receipt', $this->t('identity_tax_id', 'Tax ID', $lang), $cfg->companyNip()],
            ['bi-journal-bookmark', $this->t('identity_krs', 'KRS', $lang), $cfg->companyKrs()],
            ['bi-hash', $this->t('identity_regon', 'REGON', $lang), $cfg->companyRegon()],
            ['bi-recycle', $this->t('identity_bdo', 'BDO', $lang), $cfg->companyBdo()],
        ];
        foreach ($registrations as [$icon, $label, $val]) {
            if ($val !== '') {
                $rows[] = $this->plainRow($icon, $label, $val);
            }
        }

        return $rows;
    }

    /**
     * @return list<array{
     *     icon: string,
     *     label: string,
     *     value: string,
     *     href: string,
     *     link_class: string,
     *     external: bool
     * }>
     */
    private function buildContactAndSettlementRows(CmsConfigService $cfg, string $lang): array
    {
        $rows = [];
        $email = $cfg->contactEmail();
        if ($email !== '') {
            $rows[] = [
                'icon'       => 'bi-envelope',
                'label'      => 'E-mail',
                'value'      => $email,
                'href'       => 'mailto:' . $email,
                'link_class' => 'small fw-semibold text-info text-decoration-none',
                'external'   => false,
            ];
        }

        $phone = $cfg->contactPhone();
        if ($phone !== '') {
            $telDigits = (string) preg_replace('/[^\d+]/', '', $phone);
            $rows[] = [
                'icon'       => 'bi-telephone',
                'label'      => $this->t('identity_phone', 'Phone', $lang),
                'value'      => $phone,
                'href'       => 'tel:' . $telDigits,
                'link_class' => 'small fw-semibold shop-text-heading text-decoration-none',
                'external'   => false,
            ];
        }

        $website = SafeCmsUrlFilter::sanitize($cfg->companyWebsite(), '');
        if ($website !== '' && preg_match('#^https?://#i', $website) === 1) {
            $rows[] = [
                'icon'       => 'bi-globe',
                'label'      => $this->t('identity_website', 'Website', $lang),
                'value'      => $website,
                'href'       => $website,
                'link_class' => 'small fw-semibold text-info text-decoration-none',
                'external'   => true,
            ];
        }

        $hours = $cfg->supportHours();
        if ($hours !== '') {
            $rows[] = $this->plainRow('bi-clock', $this->t('identity_hours', 'Support Hours', $lang), $hours);
        }

        $iban = $cfg->bankIban();
        if ($iban !== '') {
            $rows[] = $this->plainRow('bi-bank', $this->t('identity_iban', 'Bank Account', $lang), $iban);
        }

        return $rows;
    }

    /**
     * @return array{
     *     icon: string,
     *     label: string,
     *     value: string,
     *     href: string,
     *     link_class: string,
     *     external: bool
     * }
     */
    private function plainRow(string $icon, string $label, string $value): array
    {
        return [
            'icon'       => $icon,
            'label'      => $label,
            'value'      => $value,
            'href'       => '',
            'link_class' => '',
            'external'   => false,
        ];
    }

    private function t(string $key, string $fallback, string $locale): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $translated = $this->translator->translate($key, [], 'cms', $locale);

        return $translated !== $key && $translated !== '' ? $translated : $fallback;
    }
}
