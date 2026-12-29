<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Twig\Environment as TwigEnvironment;
use Twig\Error\Error as TwigError;

/**
 * Renders public Calendar RSVP Twig templates with XSS-safe plain HTML fallbacks when Twig is unavailable.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Presentation\Web
 */
final readonly class CalendarRsvpViewRenderer
{
    private const string ENCODING_UTF8 = 'UTF-8';
    private const string ERR_TITLE = 'Invitation Error';

    public function __construct(
        private ?TwigEnvironment $twig = null
    ) {
    }

    /**
     * Renders the non-mutating RSVP confirmation prompt page.
     *
     * @param array<string, string> $view
     */
    public function renderPrompt(array $view): string
    {
        return $this->renderTwigOrFallback(
            '@calendar/rsvp_prompt.twig',
            $view,
            fn(): string => $this->buildFallbackPromptHtml($view)
        );
    }

    /**
     * Renders the post-mutation RSVP confirmation page.
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $event
     */
    public function renderConfirmation(array $context, array $event, string $response, string $lang): string
    {
        return $this->renderTwigOrFallback(
            'web/calendar/rsvp_confirmation.twig',
            $context,
            fn(): string => $this->buildFallbackPageHtml(
                $lang,
                'RSVP Confirmation',
                sprintf(
                    '<h1>%s</h1><p>Status recorded: %s</p>',
                    $this->escape((string) ($event['subject'] ?? 'Calendar Event')),
                    $this->escape($response)
                )
            )
        );
    }

    /**
     * Renders a public RSVP error page.
     */
    public function renderError(string $message, string $lang): string
    {
        return $this->renderTwigOrFallback(
            '@calendar/rsvp_error.twig',
            ['lang' => $lang, 'title' => self::ERR_TITLE, 'message' => $message],
            fn(): string => $this->buildFallbackPageHtml(
                $lang,
                self::ERR_TITLE,
                sprintf('<h1>%s</h1><p>%s</p>', $this->escape(self::ERR_TITLE), $this->escape($message))
            )
        );
    }

    /**
     * @param array<string, mixed> $context
     * @param callable(): string   $fallback
     */
    private function renderTwigOrFallback(string $template, array $context, callable $fallback): string
    {
        if ($this->twig !== null) {
            try {
                $rendered = $this->twig->render($template, $context);
                if ($rendered !== '') {
                    return $rendered;
                }
            } catch (TwigError $e) {
                error_log(
                    sprintf('CalendarRsvpViewRenderer: Twig render failed for "%s": %s', $template, $e->getMessage())
                );
            }
        }

        return $fallback();
    }

    /** @param array<string, string> $view */
    private function buildFallbackPromptHtml(array $view): string
    {
        $subject = $this->escape($view['subject']);
        $selected = $this->escape($view['selected_response']);
        $body = sprintf(
            '<h1>%s</h1><p>%s &middot; %s</p><p>Attendee: <strong>%s</strong></p>'
            . '<form method="post" action="%s">'
            . '<input type="hidden" name="token" value="%s">'
            . '<input type="hidden" name="lang" value="%s">'
            . '<button type="submit" name="response" value="%s">Confirm response (%s)</button>'
            . '</form><p><a href="%s">Download .ics</a></p>',
            $subject,
            $this->escape($view['formatted_date']),
            $this->escape($view['organizer_name']),
            $this->escape($view['attendee_email']),
            $this->escape($view['action_url']),
            $this->escape($view['token']),
            $this->escape($view['lang']),
            $selected,
            $selected,
            $this->escape($view['download_ics_url'])
        );

        return $this->buildFallbackPageHtml($view['lang'], 'Confirm RSVP - ' . $view['subject'], $body);
    }

    private function buildFallbackPageHtml(string $lang, string $title, string $bodyHtml): string
    {
        return sprintf(
            '<!DOCTYPE html><html lang="%s"><head><meta charset="UTF-8"><title>%s</title></head>'
            . '<body><main>%s</main></body></html>',
            $this->escape($lang),
            $this->escape($title),
            $bodyHtml
        );
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, self::ENCODING_UTF8);
    }
}
