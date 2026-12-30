<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Auth\LogoutAction\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use Exception;

/**
 * Atomic Sign-Out / Logout Action Page Plugin (`status` position).
 */
final readonly class LogoutActionPluginBlock extends AbstractConfigurablePluginBlock
{
    private const string CSRF_SNIPPET = '{{ csrf_token() }}';

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'labeled'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveVariant($options);
        $basePath = rtrim((string) ($options['base_path'] ?? ''), '/');
        $csrfToken = $this->resolveCsrfToken($options);
        $label = trim((string) ($options['label'] ?? '')) ?: $this->translate('ui_sign_out', 'Sign out');

        return $this->renderPluginTemplate(
            'logout_action',
            [
                'variant'    => $variant,
                'base_path'  => $basePath,
                'csrf_token' => $csrfToken,
                'label'      => $label,
                'is_wcag'    => $this->isWcag($options),
            ],
            'blocks/logout_action.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /** @param array<string, mixed> $options */
    private function resolveCsrfToken(array $options): string
    {
        if (isset($options['csrf_token']) && is_string($options['csrf_token'])) {
            return $options['csrf_token'];
        }
        $token = '';
        if ($this->twig !== null) {
            try {
                $token = $this->twig->createTemplate(self::CSRF_SNIPPET)->render();
            } catch (Exception $e) {
                error_log('[LogoutActionPluginBlock] CSRF notice: ' . $e->getMessage());
            }
        }

        return $token;
    }
}
