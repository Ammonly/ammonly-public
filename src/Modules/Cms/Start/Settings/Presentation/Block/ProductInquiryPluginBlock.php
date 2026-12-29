<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Storefront PDP Product Inquiry Drawer & Inline Inquiry Form Plugin Block (`{{ plugin:product_inquiry }}`).
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class ProductInquiryPluginBlock implements BlockInterface
{
    private const string REQUIRED_LABEL_CLOSE = ' *</label>';

    public function __construct(
        private ?TwigEnvironment $twig = null,
        private ?CmsConfigService $configService = null,
        private ?TranslatorInterface $translator = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $locale = strtolower(trim((string) ($options['language_code'] ?? $options['locale'] ?? 'pl')));
        $product = $options['product'] ?? null;

        if ($this->twig !== null && $product !== null
            && $this->twig->getLoader()->exists('cms/partials/product_inquiry_drawer.twig')) {
            return $this->twig->render('cms/partials/product_inquiry_drawer.twig', [
                'product'           => $product,
                'customer'          => $options['customer'] ?? null,
                'is_logged_in'      => (bool) ($options['is_logged_in'] ?? false),
                'storefront_config' => $this->configService?->toTwigArray($locale) ?? [],
            ]);
        }

        $productId = (int) ($options['product_id'] ?? 0);
        $productName = htmlspecialchars(
            (string) ($options['product_name'] ?? $this->tr('inquiry_drawer_title', 'Ask About This Product', $locale)),
            ENT_QUOTES,
            'UTF-8'
        );
        $firstLbl = htmlspecialchars($this->tr('first_name_label', 'First name', $locale), ENT_QUOTES, 'UTF-8');
        $lastLbl = htmlspecialchars($this->tr('last_name_label', 'Last name', $locale), ENT_QUOTES, 'UTF-8');
        $emailLbl = htmlspecialchars($this->tr('email_label', 'Email address', $locale), ENT_QUOTES, 'UTF-8');
        $msgLbl = htmlspecialchars($this->tr('inquiry_message_label', 'Your question', $locale), ENT_QUOTES, 'UTF-8');
        $btnLbl = htmlspecialchars($this->tr('chat_send_btn', 'Send Question', $locale), ENT_QUOTES, 'UTF-8');

        return '<section class="shop-inquiry-plugin shop-surface-card p-4 rounded-4" '
            . 'data-product-id="' . $productId . '">'
            . '<h3 class="h5 fw-bold shop-text-heading mb-3">' . $productName . '</h3>'
            . '<form action="/api/v1/cms/products/' . $productId . '/inquiry" method="POST" '
            . 'class="row g-3" data-shop-inquiry-plugin>'
            . '<div class="col-md-6"><label class="form-label small fw-bold">' . $firstLbl . self::REQUIRED_LABEL_CLOSE
            . '<input type="text" name="first_name" class="form-control shop-input" required minlength="2"></div>'
            . '<div class="col-md-6"><label class="form-label small fw-bold">' . $lastLbl . self::REQUIRED_LABEL_CLOSE
            . '<input type="text" name="last_name" class="form-control shop-input" required minlength="2"></div>'
            . '<div class="col-12"><label class="form-label small fw-bold">' . $emailLbl . self::REQUIRED_LABEL_CLOSE
            . '<input type="email" name="email" class="form-control shop-input" required></div>'
            . '<div class="col-12"><label class="form-label small fw-bold">' . $msgLbl . self::REQUIRED_LABEL_CLOSE
            . '<textarea name="message" class="form-control shop-input" rows="3" required minlength="5">'
            . '</textarea></div>'
            . '<div class="col-12 text-end"><button type="submit" class="btn btn-primary-glow rounded-pill px-4">'
            . $btnLbl . '</button></div></form></section>';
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
