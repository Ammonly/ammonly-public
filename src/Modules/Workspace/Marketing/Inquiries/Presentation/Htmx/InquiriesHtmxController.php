<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Inquiries\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Marketing\Inquiries\Application\DTO\InquiriesFaqToggleDto;
use App\Modules\Workspace\Marketing\Inquiries\Application\DTO\InquiriesReplyRequestDto;
use App\Modules\Workspace\Marketing\Inquiries\Application\Service\InquiriesConversationServiceInterface;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * HTMX controller rendering and mutating the CRM Inquiry conversation thread and FAQ state.
 */
final readonly class InquiriesHtmxController
{
    private const string BODY_TEMPLATE = '@Inquiries/partials/conversation_thread_body.twig';
    private const string ERR_INVALID_ID = 'Invalid inquiry ID.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_NOT_FOUND = 'Inquiry record not found.';

    public function __construct(
        private InquiriesConversationServiceInterface $conversationService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private PermissionContextFactory $contextFactory,
        private RequestValidationService $validationService = new RequestValidationService(),
    ) {
    }

    public function thread(ServerRequestInterface $request): ResponseInterface
    {
        return $this->runAuthorizedAction(
            $request,
            fn(int $inquiryId, PermissionContext $ctx): ResponseInterface => $this->renderBody(
                $this->conversationService->getConversationViewModel($inquiryId, $ctx)
            )
        );
    }

    public function reply(ServerRequestInterface $request): ResponseInterface
    {
        return $this->runAuthorizedAction(
            $request,
            function (int $inquiryId, PermissionContext $ctx) use ($request): ResponseInterface {
                $validation = $this->validationService->validateRequest($request, InquiriesReplyRequestDto::class);
                $dto = $validation->getDto();
                if (!$validation->isValid() || !$dto instanceof InquiriesReplyRequestDto) {
                    $draft = $dto instanceof InquiriesReplyRequestDto ? $dto->message : '';
                    return $this->renderValidationError(
                        $inquiryId,
                        $request,
                        $validation->getFirstError() ?? 'Invalid reply.',
                        $draft
                    );
                }

                $vm = $this->conversationService->postReply($inquiryId, $dto, $ctx);
                $vm['status_notice'] = 'Reply has been saved.';

                return $this->renderBody($vm, 200, 'inquiryThreadReplySaved');
            }
        );
    }

    public function toggleFaq(ServerRequestInterface $request): ResponseInterface
    {
        return $this->runAuthorizedAction(
            $request,
            function (int $inquiryId, PermissionContext $ctx) use ($request): ResponseInterface {
                $validation = $this->validationService->validateRequest($request, InquiriesFaqToggleDto::class);
                $dto = $validation->getDto();
                if (!$validation->isValid() || !$dto instanceof InquiriesFaqToggleDto) {
                    $err = $validation->getFirstError() ?? 'Invalid request.';
                    return $this->renderValidationError($inquiryId, $request, $err);
                }

                $vm = $this->conversationService->toggleFaq($inquiryId, $dto, $ctx);
                $vm['status_notice'] = 'FAQ publication status updated.';

                return $this->renderBody($vm, 200, 'inquiryFaqToggled');
            }
        );
    }

    /**
     * @param callable(int, PermissionContext): ResponseInterface $handler
     */
    private function runAuthorizedAction(ServerRequestInterface $request, callable $handler): ResponseInterface
    {
        $inquiryId = $this->resolveInquiryId($request);
        if ($inquiryId <= 0) {
            return $this->htmlError(self::ERR_INVALID_ID, 400);
        }

        try {
            $ctx = $this->contextFactory->createFromRequest($request);
            $response = $handler($inquiryId, $ctx);
        } catch (PermissionDeniedException) {
            $response = $this->htmlError(self::ERR_ACCESS_DENIED, 403);
        } catch (RecordNotFoundException) {
            $response = $this->htmlError(self::ERR_NOT_FOUND, 404);
        }

        return $response;
    }

    private function resolveInquiryId(ServerRequestInterface $request): int
    {
        $rawId = $request->getAttribute('inquiryId') ?? $request->getAttribute('id') ?? 0;
        if (is_numeric($rawId) && (int) $rawId > 0) {
            return (int) $rawId;
        }

        if (preg_match('#/htmx/inquiries/(\d+)/(?:thread|reply|faq-toggle)#', $request->getUri()->getPath(), $m)) {
            return (int) $m[1];
        }

        return 0;
    }

    /** @param array<string, mixed> $viewModel */
    private function renderBody(array $viewModel, int $status = 200, ?string $hxTrigger = null): ResponseInterface
    {
        $html = $this->twig->render(self::BODY_TEMPLATE, $viewModel);
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');

        if ($hxTrigger !== null && $hxTrigger !== '') {
            $response = $response->withHeader('HX-Trigger', $hxTrigger);
        }
        $response->getBody()->write($html);

        return $response;
    }

    private function renderValidationError(
        int $inquiryId,
        ServerRequestInterface $request,
        string $errorMessage,
        string $draftMessage = ''
    ): ResponseInterface {
        try {
            $ctx = $this->contextFactory->createFromRequest($request);
            $vm = $this->conversationService->getConversationViewModel($inquiryId, $ctx);
            $vm['error_message'] = $errorMessage;
            $vm['draft_message'] = $draftMessage;

            return $this->renderBody($vm, 422);
        } catch (PermissionDeniedException) {
            return $this->htmlError(self::ERR_ACCESS_DENIED, 403);
        } catch (RecordNotFoundException) {
            return $this->htmlError(self::ERR_NOT_FOUND, 404);
        }
    }

    private function htmlError(string $message, int $status): ResponseInterface
    {
        $escaped = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write('<div class="alert alert-danger m-3">' . $escaped . '</div>');

        return $response;
    }
}
