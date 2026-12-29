<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Tickets\Presentation\Web\Controller;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Support\Tickets\Application\DTO\TicketCsatSubmitDto;
use App\Modules\Workspace\Support\Tickets\Application\Service\TicketCsatSurveyService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;

/**
 * Handles public 1-click CSAT satisfaction survey links (`/workspace/csat/{token}`)
 * and optional customer feedback comment submissions.
 *
 * @package App\Modules\Workspace\Support\Tickets\Presentation\Web\Controller
 */
final readonly class TicketCsatController
{
    private const string TEMPLATE_LANDING = 'tickets/csat_survey_landing.twig';
    private const int MAX_COMMENT_LENGTH = 2000;

    private RequestValidationService $validator;

    public function __construct(
        private TicketCsatSurveyService $surveyService,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        ?RequestValidationService $validator = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
    }

    /**
     * Handles GET `/workspace/csat/{token}?rating=1..5` landing preview and POST rating submission.
     */
    public function handle(ServerRequestInterface $request, string $token): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->renderSurveyPreview($token, $request->getQueryParams());
        }

        return $this->handleSubmission($request, $token);
    }

    private function handleSubmission(
        ServerRequestInterface $request,
        string $token
    ): ResponseInterface {
        $validated = $this->validator->validateRequest($request, TicketCsatSubmitDto::class);
        /** @var TicketCsatSubmitDto|null $dto */
        $dto = $validated->dto;
        if (!$validated->isValid || $dto === null || $dto->rating < 1 || $dto->rating > 5) {
            $firstErr = $validated->getFirstError() ?? 'Valid rating (1-5) is required.';

            return $this->htmlResponse(htmlspecialchars($firstErr, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 422);
        }

        $comment = $dto->csatComment;
        if ($comment !== null && mb_strlen(trim($comment)) > self::MAX_COMMENT_LENGTH) {
            return $this->htmlResponse('Comment must not exceed 2000 characters.', 422);
        }

        $result = $this->surveyService->submitRatingByToken($token, $dto->rating, $comment);
        $alreadySubmitted = $result['already_submitted'];
        $html = $this->twig->render(self::TEMPLATE_LANDING, [
            'token'             => $token,
            'success'           => $result['success'] || $alreadySubmitted,
            'already_submitted' => $alreadySubmitted,
            'ticket_no'         => $result['ticket_no'],
            'rating'            => $result['rating'],
            'comment'           => $alreadySubmitted ? null : $result['comment'],
            'submitted'         => $result['success'],
        ]);

        $status = 404;
        if ($result['success']) {
            $status = 200;
        } elseif ($alreadySubmitted) {
            $status = 409;
        }

        return $this->htmlResponse($html, $status);
    }

    /**
     * @param array<string, mixed> $queryParams
     */
    private function renderSurveyPreview(string $token, array $queryParams): ResponseInterface
    {
        $survey = $this->surveyService->findSurveyByToken($token);
        $alreadySubmitted = $survey !== null && $survey['already_submitted'];
        $previewRating = $this->resolvePreviewRating($queryParams, $survey, $alreadySubmitted);
        $html = $this->twig->render(self::TEMPLATE_LANDING, [
            'token'             => $token,
            'success'           => $survey !== null,
            'already_submitted' => $alreadySubmitted,
            'ticket_no'         => $survey['ticket_no'] ?? null,
            'rating'            => $survey !== null ? $previewRating : 0,
            'comment'           => null,
            'submitted'         => false,
        ]);

        return $this->htmlResponse($html, $survey !== null ? 200 : 404);
    }

    /**
     * @param array<string, mixed>                                                               $queryParams
     * @param array{ticket_no: string, rating: int, comment: null, already_submitted: bool}|null $survey
     */
    private function resolvePreviewRating(array $queryParams, ?array $survey, bool $alreadySubmitted): int
    {
        if ($alreadySubmitted && $survey !== null) {
            return $survey['rating'] > 0 ? $survey['rating'] : 5;
        }
        if (isset($queryParams['rating']) && is_numeric($queryParams['rating'])) {
            return max(1, min(5, (int) $queryParams['rating']));
        }

        return ($survey !== null && $survey['rating'] > 0) ? $survey['rating'] : 5;
    }

    private function htmlResponse(string $html, int $status): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }
}
