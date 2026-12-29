<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use Exception;

/**
 * Atomic Sign-Out / Logout Action UI Plugin Block (`Users` Module `#250`, `status` position).
 *
 * Renders the CSRF-protected POST `/logout` form via overrideable `blocks/logout_action.twig`
 * across `tabler`, `wcag`, and imported shell templates.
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
        $label = trim((string) ($options['label'] ?? ''))
            ?: $this->translate('ui_sign_out', 'Sign out');

        $rendered = $this->renderBlockTemplate('blocks/logout_action.twig', [
            'variant'    => $variant,
            'base_path'  => $basePath,
            'csrf_token' => $csrfToken,
            'label'      => $label,
        ]);
        if ($rendered !== null) {
            return $rendered;
        }

        $baseEsc = $this->esc($basePath);
        $csrfEsc = $this->esc($csrfToken);
        $labelEsc = $this->esc($label);

        if ($this->isWcag($options)) {
            return sprintf(
                '<form action="%s/logout" method="POST" class="d-inline m-0 p-0">'
                . '<input type="hidden" name="_csrf" value="%s">'
                . '<button type="submit" id="btn-topbar-logout" '
                . 'class="btn btn-ghost-dark border-0 rounded-1 px-3 py-1 fw-bold" title="%s" aria-label="%s">'
                . '<i class="bi bi-box-arrow-right me-1" aria-hidden="true"></i><span>%s</span>'
                . '</button></form>',
                $baseEsc,
                $csrfEsc,
                $labelEsc,
                $labelEsc,
                $labelEsc
            );
        }

        return sprintf(
            '<form action="%s/logout" method="POST" class="d-inline m-0 p-0">'
            . '<input type="hidden" name="_csrf" value="%s">'
            . '<button type="submit" id="btn-topbar-logout" class="btn btn-icon btn-ghost-secondary '
            . 'rounded-circle btn-topbar-logout d-none d-sm-inline-flex" data-bs-toggle="tooltip" '
            . 'data-bs-placement="bottom" title="%s" aria-label="%s">'
            . '<i class="bi bi-box-arrow-right fs-3 text-body" aria-hidden="true"></i></button></form>',
            $baseEsc,
            $csrfEsc,
            $labelEsc,
            $labelEsc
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
