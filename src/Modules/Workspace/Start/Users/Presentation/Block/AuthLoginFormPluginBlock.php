<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Authentication Login Form UI Plugin Block (`Users` Module `#250`, `login` position).
 *
 * Single source of truth for authentication login forms across `tabler`, `wcag`, and imported
 * shell templates via cascading `blocks/auth_login_form.twig` overrides.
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

        $rendered = $this->renderBlockTemplate(
            'blocks/auth_login_form.twig',
            array_merge($options, [
                'display_variant' => $variant,
                'wrap_in_card'    => $wrapInCard,
            ])
        );
        if ($rendered !== null) {
            return $rendered;
        }

        $basePath = $this->esc(rtrim((string) ($options['base_path'] ?? ''), '/'));

        return sprintf(
            '<form action="%s/login" method="POST" id="login-form" class="ammonly-plugin-login-form">'
            . '<input type="text" id="input-email" name="email" class="form-control mb-2" required>'
            . '<input type="password" id="input-password" name="password" class="form-control mb-3" required>'
            . '<button type="submit" id="btn-login-submit" class="btn btn-primary w-100">Sign in</button>'
            . '</form>',
            $basePath
        );
    }
}
