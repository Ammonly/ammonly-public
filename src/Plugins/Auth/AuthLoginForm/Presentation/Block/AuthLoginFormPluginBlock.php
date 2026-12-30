<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Auth\AuthLoginForm\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Authentication Login Form Page Plugin (`login` position).
 */
final readonly class AuthLoginFormPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'card', 'minimal'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        if (($options['is_authenticated'] ?? false) === true) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $shell = is_array($options['active_shell_template'] ?? null) ? $options['active_shell_template'] : [];
        $wrapInCard = (bool) ($options['wrap_in_card'] ?? ($shell['uses_main_shell_for_login'] ?? false))
            || $variant === 'card';
        $basePath = rtrim((string) ($options['base_path'] ?? ''), '/');

        return $this->renderPluginTemplate(
            'auth_login_form',
            array_merge($options, [
                'display_variant' => $variant,
                'wrap_in_card'    => $wrapInCard,
                'clean_base_path' => $basePath,
            ]),
            'blocks/auth_login_form.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
