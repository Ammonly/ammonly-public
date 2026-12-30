<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Forms\ProductInquiry\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Storefront PDP Product Inquiry Drawer & Inline Inquiry Form Page Plugin (`{{ plugin:product_inquiry }}`).
 */
final readonly class ProductInquiryPluginBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'card'];

    public function __construct(
        ?TwigEnvironment $twig = null,
        private ?CmsConfigService $configService = null,
        ?TranslatorInterface $translator = null,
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
        $locale = strtolower(trim((string) ($options['language_code'] ?? $options['locale'] ?? 'pl')));
        $product = $options['product'] ?? null;

        if (
            $this->twig !== null
            && $product !== null
            && $this->twig->getLoader()->exists('cms/partials/product_inquiry_drawer.twig')
        ) {
            return $this->twig->render('cms/partials/product_inquiry_drawer.twig', [
                'product'           => $product,
                'customer'          => $options['customer'] ?? null,
                'is_logged_in'      => (bool) ($options['is_logged_in'] ?? false),
                'storefront_config' => $this->configService?->toTwigArray($locale) ?? [],
            ]);
        }

        return $this->renderPluginTemplate(
            'product_inquiry',
            [
                'variant'      => $this->resolveVariant($options),
                'product_id'   => (int) ($options['product_id'] ?? 0),
                'product_name' => (string) ($options['product_name']
                    ?? $this->tr('inquiry_drawer_title', 'Ask About This Product', $locale)),
                'csrf_token'   => trim((string) ($options['csrf_token'] ?? '')),
                'labels'       => [
                    'first_name' => $this->tr('first_name_label', 'First name', $locale),
                    'last_name'  => $this->tr('last_name_label', 'Last name', $locale),
                    'email'      => $this->tr('email_label', 'Email address', $locale),
                    'message'    => $this->tr('inquiry_message_label', 'Your question', $locale),
                    'submit'     => $this->tr('chat_send_btn', 'Send Question', $locale),
                ],
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    private function tr(string $key, string $fallback, string $locale): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $translated = $this->translator->translate($key, [], 'cms', $locale);

        return $translated !== '' && $translated !== $key ? $translated : $fallback;
    }
}
