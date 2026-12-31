<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Inquiries\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Domain\Model\WriteOnlyIntakeReceipt;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Portal\Inquiries\Application\DTO\CmsChatSendMessageDto;
use App\Core\Portal\Inquiries\Application\DTO\CmsContactInquiryDto;
use App\Core\Portal\Inquiries\Application\DTO\CmsProductInquiryPayloadDto;
use App\Core\Portal\Inquiries\Application\DTO\CmsProductQuestionDto;
use App\Core\Portal\Inquiries\Application\Service\CmsProductChatService;
use App\Core\Portal\Inquiries\Domain\Exception\CmsChatException;
use App\Core\Portal\Account\Application\Service\CmsCustomerAccountService;
use App\Core\Portal\Account\Application\Service\CmsCustomerSessionManager;
use App\Core\Content\Settings\Presentation\Service\CmsWebContextHelper;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * REST API controller for product inquiry threads, structured PDP inquiries, and Q&A knowledge base.
 *
 * @package App\Core\Portal\Inquiries\Presentation\Api
 */
final readonly class CmsProductChatApiController
{
    use ApiResponseTrait;

    private const string HONEYPOT_MSG = 'Invalid submission detected.';
    private const string PRODUCT_UNAVAILABLE_MSG = 'Product is not available.';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private CmsProductChatService $chatService,
        private CmsCustomerSessionManager $sessionManager = new CmsCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?CmsCustomerAccountService $customerService = null,
        private TrustedDomainService $trustedDomainService = new TrustedDomainService(),
        private ?bool $liveChatEnabled = null,
        private ?CmsCatalogService $catalogService = null,
        private TierVisibilityAccessPolicy $viewAccessPolicy = new TierVisibilityAccessPolicy(),
        private ?TierResidencyPolicy $residencyPolicy = null,
    ) {
    }

    /**
     * Submits a general storefront contact inquiry.
     * POST /api/v1/cms/contact
     */
    public function submitContact(ServerRequestInterface $request): ResponseInterface
    {
        $valResult = $this->validationService->validateRequest($request, CmsContactInquiryDto::class);
        $error = null;
        if (!$valResult->isValid || !$valResult->dto instanceof CmsContactInquiryDto) {
            $error = $valResult->getFirstError() ?? 'Invalid contact inquiry data.';
        } elseif ($valResult->dto->isHoneypotTriggered()) {
            $error = self::HONEYPOT_MSG;
        } elseif (!$valResult->dto->privacyAccepted) {
            $error = 'You must accept the Privacy Policy to submit an inquiry.';
        }

        return $error !== null
            ? $this->jsonError($this->responseFactory, $error, 422)
            : $this->executeContactSubmission($valResult->dto, $request);
    }

    /**
     * Submits a structured PDP inquiry (`first_name`, `last_name`, `email`, `message`, `privacy_accepted`).
     * POST /api/v1/cms/products/{id}/inquiry
     */
    public function submitInquiry(ServerRequestInterface $request, int $productId = 0): ResponseInterface
    {
        $resolvedId = (int) ($request->getAttribute('id') ?? $productId);
        if (!$this->isProductAccessible($request, $resolvedId)) {
            return $this->jsonError($this->responseFactory, self::PRODUCT_UNAVAILABLE_MSG, 404);
        }
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);

        return $this->handleStructuredProductInquiry($request, $resolvedId, $customerId, requirePrivacy: true);
    }

    private const string LIVE_CHAT_DISABLED_MSG = 'Live product chat is currently disabled.';

    /**
     * Starts a new product inquiry thread via validated DTO with mandatory guest GDPR consent.
     * POST /api/v1/cms/products/{id}/chat/start
     */
    public function start(ServerRequestInterface $request, int $productId): ResponseInterface
    {
        if (!$this->isLiveChatEnabled()) {
            return $this->jsonError($this->responseFactory, self::LIVE_CHAT_DISABLED_MSG, 403);
        }
        $resolvedId = (int) ($request->getAttribute('id') ?? $productId);
        if (!$this->isProductAccessible($request, $resolvedId)) {
            return $this->jsonError($this->responseFactory, self::PRODUCT_UNAVAILABLE_MSG, 404);
        }
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);

        return $this->handleStructuredProductInquiry(
            $request,
            $resolvedId,
            $customerId,
            requirePrivacy: $customerId === null
        );
    }

    /**
     * Appends a customer message to an existing inquiry thread.
     * POST /api/v1/cms/products/{id}/chat/message
     */
    public function sendMessage(ServerRequestInterface $request, int $productId = 0): ResponseInterface
    {
        $resolvedId = (int) ($request->getAttribute('id') ?? $productId);
        $guardErr = $this->guardLiveChatThreadAccess($request, $resolvedId, 'mutation');
        if ($guardErr !== null) {
            return $guardErr;
        }
        $valResult = $this->validationService->validateRequest($request, CmsChatSendMessageDto::class);
        if (!$valResult->isValid || !$valResult->dto instanceof CmsChatSendMessageDto) {
            return $this->jsonError(
                $this->responseFactory,
                $valResult->getFirstError() ?? 'Invalid chat message payload.',
                422
            );
        }

        return $this->dispatchCustomerChatMessage($valResult->dto, $resolvedId);
    }

    private function dispatchCustomerChatMessage(CmsChatSendMessageDto $dto, int $resolvedId): ResponseInterface
    {
        try {
            $result = $this->chatService->addCustomerMessage($dto->threadToken, $dto->message, $resolvedId);

            return $this->jsonSuccess($this->responseFactory, [
                'success'    => true,
                'message_id' => $result['message_id'],
                'created_at' => $result['created_at'],
            ], 200);
        } catch (InvalidArgumentException $e) {
            error_log('[CmsProductChatApiController] sendMessage validation: ' . $e->getMessage());
            [$errMsg, $errCode] = ['Invalid message payload.', 422];
        } catch (CmsChatException $e) {
            error_log('[CmsProductChatApiController] sendMessage thread error: ' . $e->getMessage());
            [$errMsg, $errCode] = ['Conversation thread is unavailable or closed.', 404];
        } catch (Exception $e) {
            error_log('[CmsProductChatApiController] sendMessage failed: ' . $e->getMessage());
            [$errMsg, $errCode] = ['Failed to send message.', 500];
        }

        return $this->jsonError($this->responseFactory, $errMsg, $errCode);
    }

    /**
     * Retrieves all messages for an existing inquiry thread using `X-Chat-Thread-Token` header.
     * GET /api/v1/cms/products/{id}/chat/messages
     */
    public function getMessages(ServerRequestInterface $request, int $productId = 0): ResponseInterface
    {
        $resolvedId = (int) ($request->getAttribute('id') ?? $productId);
        $guardErr = $this->guardLiveChatThreadAccess($request, $resolvedId, 'read');
        if ($guardErr !== null) {
            return $guardErr;
        }
        $params = $request->getQueryParams();
        $token = trim($request->getHeaderLine('X-Chat-Thread-Token'));
        if (isset($params['token']) || isset($params['thread_token']) || $token === '') {
            $msg = (isset($params['token']) || isset($params['thread_token']))
                ? 'Thread token must be provided in the X-Chat-Thread-Token header.'
                : 'Thread token header is required.';
            return $this->jsonError($this->responseFactory, $msg, 400);
        }

        $thread = $this->chatService->getThreadMessages($token, $resolvedId);

        return $thread !== null
            ? $this->jsonSuccess($this->responseFactory, [
                'product_name'   => $thread['chat']['product_name'] ?? '',
                'status'         => $thread['chat']['status'] ?? 'open',
                'inquiry_number' => $thread['chat']['inquiry_number'] ?? '',
                'messages'       => $thread['messages'],
            ], 200)
            : $this->jsonError($this->responseFactory, 'Conversation thread does not exist.', 404);
    }

    private function guardLiveChatThreadAccess(
        ServerRequestInterface $request, int $resolvedId, string $op
    ): ?ResponseInterface {
        if ($this->isOnDemandMode() || !$this->isLiveChatEnabled()) {
            $denyMsg = $this->isOnDemandMode()
                ? "Direct anonymous thread {$op} is disabled on On-Demand tiers."
                : self::LIVE_CHAT_DISABLED_MSG;

            return $this->jsonError($this->responseFactory, $denyMsg, 403);
        }
        if ($resolvedId > 0 && !$this->isProductAccessible($request, $resolvedId)) {
            return $this->jsonError($this->responseFactory, self::PRODUCT_UNAVAILABLE_MSG, 404);
        }

        return null;
    }

    /**
     * Retrieves public FAQ Q&A entries for product detail page.
     * GET /api/v1/cms/products/{id}/faq
     */
    public function getFaq(ServerRequestInterface $request, int $productId): ResponseInterface
    {
        $resolvedId = (int) ($request->getAttribute('id') ?? $productId);
        if (!$this->isProductAccessible($request, $resolvedId)) {
            return $this->jsonError($this->responseFactory, self::PRODUCT_UNAVAILABLE_MSG, 404);
        }
        $faq = $this->chatService->getPublicProductFaq($resolvedId);

        return $this->jsonSuccess($this->responseFactory, [
            'product_id' => $resolvedId,
            'faq'        => $faq,
        ], 200);
    }

    private function isProductAccessible(ServerRequestInterface $request, int $productId): bool
    {
        if ($this->catalogService === null) {
            return true;
        }
        $visitorCtx = CmsWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);

        return $this->catalogService->isProductVisibleToVisitor($productId, $this->viewAccessPolicy, $visitorCtx);
    }

    private function handleStructuredProductInquiry(
        ServerRequestInterface $request,
        int $productId,
        ?int $customerId,
        bool $requirePrivacy
    ): ResponseInterface {
        $payloadResult = $this->validationService->validateRequest($request, CmsProductInquiryPayloadDto::class);
        if (!$payloadResult->isValid || !$payloadResult->dto instanceof CmsProductInquiryPayloadDto) {
            return $this->jsonError(
                $this->responseFactory,
                $payloadResult->getFirstError() ?? 'Invalid product inquiry data.',
                422
            );
        }
        $customer = ($customerId !== null && $this->customerService !== null)
            ? $this->customerService->getCustomer($customerId)
            : null;
        $valResult = $this->validationService->validateDto($payloadResult->dto->toQuestionDto($customer));
        $error = null;
        if (!$valResult->isValid || !$valResult->dto instanceof CmsProductQuestionDto) {
            $error = $valResult->getFirstError() ?? 'Invalid product inquiry data.';
        } elseif ($valResult->dto->isHoneypotTriggered()) {
            $error = self::HONEYPOT_MSG;
        } elseif ($requirePrivacy && !$valResult->dto->privacyAccepted) {
            $error = 'You must accept the Privacy Policy to submit an inquiry.';
        }

        return $error !== null
            ? $this->jsonError($this->responseFactory, $error, 422)
            : $this->executeStructuredInquiry($valResult->dto, $productId, $customerId, $request);
    }

    private function executeStructuredInquiry(
        CmsProductQuestionDto $dto,
        int $productId,
        ?int $customerId,
        ServerRequestInterface $request
    ): ResponseInterface {
        try {
            $locale = CmsWebContextHelper::resolveShopLocale($request);
            $ip = ClientIpResolver::fromEnvironment()->resolve($request);
            $rawHost = trim($request->getUri()->getHost());
            $safeHost = ($rawHost !== '' && $this->trustedDomainService->isHostTrusted($rawHost)) ? $rawHost : null;
            $res = $this->chatService->createProductInquiry(
                productId: $productId,
                dto: $dto,
                customerId: $customerId,
                locale: $locale,
                ipAddress: $ip,
                userAgent: $request->getHeaderLine('User-Agent'),
                requestHost: $safeHost
            );

            $payload = $this->isOnDemandMode()
                ? WriteOnlyIntakeReceipt::publicAcknowledgement()
                : [
                    'success'        => true,
                    'chat_id'        => $res['chat_id'],
                    'inquiry_number' => $res['inquiry_number'],
                    'thread_token'   => $res['thread_token'],
                    'message_id'     => $res['message_id'],
                ];

            return $this->jsonSuccess($this->responseFactory, $payload, 201);
        } catch (InvalidArgumentException $e) {
            error_log('[CmsProductChatApiController] submitInquiry validation: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Invalid product inquiry submission.', 422);
        } catch (Exception $e) {
            error_log('[CmsProductChatApiController] submitInquiry failed: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Failed to submit product inquiry.', 500);
        }
    }

    private function executeContactSubmission(
        CmsContactInquiryDto $dto,
        ServerRequestInterface $request
    ): ResponseInterface {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);

        try {
            $result = $this->chatService->submitGeneralInquiry($dto, $customerId);
            $payload = $this->isOnDemandMode()
                ? WriteOnlyIntakeReceipt::publicAcknowledgement()
                : [
                    'chat_id'      => $result['chat_id'],
                    'thread_token' => $result['thread_token'],
                    'message_id'   => $result['message_id'],
                    'ticket_ref'   => $result['ticket_ref'],
                ];

            return $this->jsonSuccess($this->responseFactory, $payload, 201);
        } catch (InvalidArgumentException $e) {
            error_log('[CmsProductChatApiController] submitContact validation: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Invalid contact inquiry submission.', 422);
        } catch (Exception $e) {
            error_log('[CmsProductChatApiController] submitContact failed: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Failed to submit contact inquiry.', 500);
        }
    }

    private function isLiveChatEnabled(): bool
    {
        return $this->liveChatEnabled
            ?? RuntimeSettingResolver::getBool('cms.product_live_chat_enabled', default: false);
    }

    private function isOnDemandMode(): bool
    {
        return $this->residencyPolicy?->isOnDemandTier(ActiveTierContext::tier()) === true;
    }
}
