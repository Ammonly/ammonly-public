<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Calendar\Application\DTO\CalendarRsvpInputDto;
use App\Modules\Workspace\Desk\Calendar\Application\Service\CalendarIcsGenerator;
use App\Modules\Workspace\Desk\Calendar\Application\Service\CalendarInvitationServiceInterface;
use App\Modules\Workspace\Desk\Calendar\Application\Service\CalendarRsvpTokenService;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Http\ContentDispositionHeader;

/**
 * Public Web Controller for Calendar Event RSVP Actions and .ics Calendar File Downloads.
 *
 * Renders a safe non-mutating confirmation prompt on GET and executes RSVP status mutation
 * plus organizer notification exclusively on POST.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Presentation\Web
 */
final readonly class CalendarRsvpWebController
{
    private const string STATUS_ACCEPTED = 'accepted';
    private const string STATUS_DECLINED = 'declined';
    private const string STATUS_TENTATIVE = 'tentative';
    private const string DEFAULT_LANG = 'pl';
    private const string CONTENT_TYPE_HTML = 'text/html; charset=UTF-8';
    private const string CACHE_NO_STORE = 'no-store, no-cache, must-revalidate';
    private const string ERR_EVENT_NOT_FOUND = 'Event not found.';
    private const string ERR_INACTIVE_ATTENDEE = 'Invitation is no longer active for this attendee.';

    private CalendarRsvpViewRenderer $viewRenderer;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private CalendarRsvpTokenService $tokenService,
        private CalendarInvitationServiceInterface $invitationService,
        private CalendarIcsGenerator $icsGenerator,
        ?TwigEnvironment $twig = null,
        private ?string $baseUrl = null,
        private ?TrustedDomainService $trustedDomainService = null
    ) {
        $this->viewRenderer = new CalendarRsvpViewRenderer($twig);
    }

    /** Handles GET RSVP confirmation prompt and POST RSVP mutation. */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $rawResponse, $lang] = $this->extractRequestInputs($request);
        $resolved = $this->validateTokenAndActiveEvent($token, $lang);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }

        $event = $resolved['event'];
        $attendeeEmail = $resolved['attendee_email'];
        $normalizedResponse = $this->normalizeResponse($rawResponse);
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->renderConfirmationPrompt(
                $request,
                $event,
                $attendeeEmail,
                $normalizedResponse,
                $token,
                $lang
            );
        }

        return $this->applyConfirmedRsvp(
            $request,
            $event,
            $resolved['calendar_id'],
            $attendeeEmail,
            $normalizedResponse,
            $token,
            $lang
        );
    }

    /** Handles .ics file download request: GET /calendar/rsvp/download?token=... */
    public function downloadIcs(ServerRequestInterface $request): ResponseInterface
    {
        $token = trim((string) ($request->getQueryParams()['token'] ?? ''));
        $verified = $this->tokenService->verifyToken($token);
        if ($verified === null) {
            return $this->renderErrorResponse(400, 'Invalid or expired token.', 'en');
        }

        $event = $this->invitationService->findCalendarRecord($verified['calendar_id']);
        $isActiveEvent = $event !== null && $this->isEventActive($event);
        $attendees = $isActiveEvent ? $this->invitationService->extractAttendees($event['attendees'] ?? null) : [];
        if (!$isActiveEvent || !$this->isInvitedAttendee($attendees, $verified['attendee_email'])) {
            return $this->renderErrorResponse(
                !$isActiveEvent ? 404 : 403,
                !$isActiveEvent ? self::ERR_EVENT_NOT_FOUND : 'Access denied.',
                'en'
            );
        }

        $organizer = $this->invitationService->resolveOrganizer($event);
        $icsContent = $this->icsGenerator->generateRequest($event, $attendees, $organizer, $verified['attendee_email']);

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/calendar; charset=UTF-8; method=REQUEST')
            ->withHeader('Content-Disposition', ContentDispositionHeader::attachment('event.ics'))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
        $response->getBody()->write($icsContent);

        return $response;
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function extractRequestInputs(ServerRequestInterface $request): array
    {
        if (strtoupper($request->getMethod()) === 'POST') {
            $val = (new RequestValidationService())->validateRequest($request, CalendarRsvpInputDto::class);
            /** @var CalendarRsvpInputDto|null $dto */
            $dto = $val->dto;
            $token = trim($dto !== null ? $dto->token : '');
            $rawResponse = trim($dto !== null ? $dto->response : '');
            $rawLang = strtolower(trim($dto !== null ? $dto->lang : self::DEFAULT_LANG));
        } else {
            $query = $request->getQueryParams();
            $token = trim((string) ($query['token'] ?? ''));
            $rawResponse = trim((string) ($query['response'] ?? ''));
            $rawLang = strtolower(trim((string) ($query['lang'] ?? self::DEFAULT_LANG)));
        }
        $lang = in_array($rawLang, ['pl', 'en'], true) ? $rawLang : self::DEFAULT_LANG;

        return [$token, $rawResponse, $lang];
    }

    /** @return ResponseInterface|array{calendar_id: int, attendee_email: string, event: array<string, mixed>} */
    private function validateTokenAndActiveEvent(string $token, string $lang): ResponseInterface|array
    {
        $verified = $this->tokenService->verifyToken($token);
        if ($verified === null) {
            return $this->renderErrorResponse(400, 'Invalid or expired invitation link.', $lang);
        }

        $calendarId = $verified['calendar_id'];
        $event = $this->invitationService->findCalendarRecord($calendarId);
        if ($event === null || !$this->isEventActive($event)) {
            return $this->renderErrorResponse(404, self::ERR_EVENT_NOT_FOUND, $lang);
        }

        return ['calendar_id' => $calendarId, 'attendee_email' => $verified['attendee_email'], 'event' => $event];
    }

    /** @param array<string, mixed> $event */
    private function isEventActive(array $event): bool
    {
        return !array_key_exists('special_access', $event) || (int) $event['special_access'] === 1;
    }

    /** @param array<string, mixed> $event */
    private function renderConfirmationPrompt(
        ServerRequestInterface $request,
        array $event,
        string $attendeeEmail,
        string $selectedResponse,
        string $token,
        string $lang
    ): ResponseInterface {
        if (!$this->isAttendeeListedInEvent($event, $attendeeEmail)) {
            return $this->renderErrorResponse(403, self::ERR_INACTIVE_ATTENDEE, $lang);
        }

        $organizer = $this->invitationService->resolveOrganizer($event);
        $effectiveBaseUrl = $this->resolveBaseUrl($request);
        $html = $this->viewRenderer->renderPrompt([
            'subject'           => (string) ($event['subject'] ?? 'Calendar Event'),
            'organizer_name'    => (string) ($organizer['name'] ?? 'Organizer'),
            'attendee_email'    => $attendeeEmail,
            'selected_response' => $selectedResponse,
            'formatted_date'    => $this->formatEventSchedule($event, $lang),
            'token'             => $token,
            'lang'              => $lang,
            'action_url'        => "{$effectiveBaseUrl}/calendar/rsvp",
            'download_ics_url'  => "{$effectiveBaseUrl}/calendar/rsvp/download?token=" . urlencode($token),
        ]);

        return $this->createHtmlResponse(200, $html);
    }

    /** @param array<string, mixed> $event */
    private function applyConfirmedRsvp(
        ServerRequestInterface $request,
        array $event,
        int $calendarId,
        string $attendeeEmail,
        string $normalizedResponse,
        string $token,
        string $lang
    ): ResponseInterface {
        $previousStatus = $this->resolveCurrentAttendeeStatus($event, $attendeeEmail);
        if (!$this->invitationService->updateAttendeeStatus($calendarId, $attendeeEmail, $normalizedResponse)) {
            return $this->renderErrorResponse(403, self::ERR_INACTIVE_ATTENDEE, $lang);
        }

        if ($previousStatus !== $normalizedResponse) {
            $this->invitationService->sendOrganizerRsvpNotification($event, $attendeeEmail, $normalizedResponse);
        }

        $effectiveBaseUrl = $this->resolveBaseUrl($request);
        $context = [
            'event'            => $event,
            'organizer'        => $this->invitationService->resolveOrganizer($event),
            'attendee_email'   => $attendeeEmail,
            'response'         => $normalizedResponse,
            'lang'             => $lang,
            'formatted_date'   => $this->formatEventSchedule($event, $lang),
            'token'            => $token,
            'change_urls'      => $this->buildChangeUrls($token, $lang, $effectiveBaseUrl),
            'download_ics_url' => "{$effectiveBaseUrl}/calendar/rsvp/download?token=" . urlencode($token),
        ];

        return $this->createHtmlResponse(
            200,
            $this->viewRenderer->renderConfirmation($context, $event, $normalizedResponse, $lang)
        );
    }

    /** @param array<string, mixed> $event */
    private function formatEventSchedule(array $event, string $lang): string
    {
        return $this->invitationService->formatEventDate(
            (string) ($event['start_date'] ?? 'now'),
            (string) ($event['end_date'] ?? '+1 hour'),
            ((int) ($event['is_all_day'] ?? 0)) === 1,
            $lang
        );
    }

    /** @param array<string, mixed> $event */
    private function isAttendeeListedInEvent(array $event, string $email): bool
    {
        $raw = $event['attendees'] ?? null;
        $extracted = $this->invitationService->extractAttendees($raw);
        if ($extracted !== []) {
            return $this->isInvitedAttendee($extracted, $email);
        }
        if (is_array($raw)) {
            return $this->isInvitedAttendee($raw, $email);
        }

        return is_string($raw) && trim($raw) !== '' && stripos($raw, trim($email)) !== false;
    }

    /** @param array<string, mixed> $event */
    private function resolveCurrentAttendeeStatus(array $event, string $email): ?string
    {
        $normalized = strtolower(trim($email));
        foreach ($this->invitationService->extractAttendees($event['attendees'] ?? null) as $att) {
            if (strtolower(trim($att['email'])) === $normalized) {
                $status = strtolower(trim($att['status']));

                return $status !== '' ? $status : null;
            }
        }

        return null;
    }

    /** @param array<int|string, mixed> $attendees */
    private function isInvitedAttendee(array $attendees, string $email): bool
    {
        $normalized = strtolower(trim($email));
        foreach ($attendees as $attendee) {
            if (is_array($attendee) && strtolower(trim((string) ($attendee['email'] ?? ''))) === $normalized) {
                return true;
            }
        }

        return false;
    }

    private function normalizeResponse(string $raw): string
    {
        return match (strtolower($raw)) {
            'accepted', 'yes', 'tak', '1' => self::STATUS_ACCEPTED,
            'declined', 'no', 'nie', '2'  => self::STATUS_DECLINED,
            default                       => self::STATUS_TENTATIVE,
        };
    }

    /** @return array{yes: string, maybe: string, no: string} */
    private function buildChangeUrls(string $token, string $lang, string $baseUrl): array
    {
        $base = "{$baseUrl}/calendar/rsvp?token=" . urlencode($token) . "&lang={$lang}";

        return [
            'yes'   => "{$base}&response=" . self::STATUS_ACCEPTED,
            'maybe' => "{$base}&response=" . self::STATUS_TENTATIVE,
            'no'    => "{$base}&response=" . self::STATUS_DECLINED,
        ];
    }

    private function resolveBaseUrl(ServerRequestInterface $request): string
    {
        $envBase = getenv('APP_BASE_URL');
        $fallbackBase = (string) ($_ENV['APP_BASE_URL'] ?? ($envBase !== false ? $envBase : ''));
        $configured = ($this->baseUrl !== null && $this->baseUrl !== '') ? $this->baseUrl : $fallbackBase;
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        $uri = $request->getUri();
        $host = trim($uri->getHost());
        $domainGuard = $this->trustedDomainService ?? new TrustedDomainService();
        if ($host === '' || !$domainGuard->isHostTrusted($host)) {
            return '';
        }

        $rawScheme = strtolower($uri->getScheme());
        $scheme = in_array($rawScheme, ['http', 'https'], true) ? $rawScheme : 'https';
        $port = $uri->getPort();
        $portStr = ($port !== null && $port !== 80 && $port !== 443) ? ':' . $port : '';

        return "{$scheme}://{$host}{$portStr}";
    }

    private function createHtmlResponse(int $statusCode, string $html): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($statusCode)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML)
            ->withHeader('Cache-Control', self::CACHE_NO_STORE)
            ->withHeader('Referrer-Policy', 'no-referrer');
        $response->getBody()->write($html);

        return $response;
    }

    private function renderErrorResponse(int $statusCode, string $message, string $lang): ResponseInterface
    {
        return $this->createHtmlResponse($statusCode, $this->viewRenderer->renderError($message, $lang));
    }
}
