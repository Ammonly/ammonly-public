<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Chat\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Domain\Model\WriteOnlyIntakeReceipt;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Chat\Application\DTO\ShopChatSendMessageDto;
use App\Modules\Shop\Chat\Application\DTO\ShopContactInquiryDto;
use App\Modules\Shop\Chat\Application\DTO\ShopProductQuestionDto;
use App\Modules\Shop\Chat\Application\Service\ShopProductChatService;
use App\Modules\Shop\Chat\Domain\Exception\ShopChatException;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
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
 * @package App\Modules\Shop\Chat\Presentation\Api
 */
final readonly class ShopProductChatApiController
{
    use ApiResponseTrait;

    private const string HONEYPOT_MSG = 'Invalid submission detected.';
    private const string PRODUCT_UNAVAILABLE_MSG = 'Product is not available.';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ShopProductChatService $chatService,
        private ShopCustomerSessionManager $sessionManager = new ShopCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?ShopCustomerAccountService $customerService = null,
        private TrustedDomainService $trustedDomainService = new TrustedDomainService(),
        private ?bool $liveChatEnabled = null,
        private ?ShopCatalogService $catalogService = null,
        private StorefrontViewAccessPolicy $viewAccessPolicy = new StorefrontViewAccessPolicy(),
        private ?TierResidencyPolicy $residencyPolicy = null,
    ) {
    }

    /**
     * Submits a general storefront contact inquiry.
     * POST /api/v1/shop/contact
     */
    public function submitContact(ServerRequestInterface $request): ResponseInterface
    {
        $valResult = $this->validationService->validateRequest($request, ShopContactInquiryDto::class);
        if (!$valResult->isValid || !$valResult->dto instanceof ShopContactInquiryDto) {
            return $this->jsonError(
                $this->responseFactory,
                $valResult->getFirstError() ?? 'Invalid contact inquiry data.',
                422
            );
        }

        $dto = $valResult->dto;
        if (!$dto->privacyAccepted) {
            return $this->jsonError(
                $this->responseFactory,
                'You must accept the Privacy Policy to submit an inquiry.',
                422
            );
        }

        return $this->executeContactSubmission($dto, $request);
    }

    /**
     * Submits a structured PDP inquiry (`first_name`, `last_name`, `email`, `message`, `privacy_accepted`).
     * POST /api/v1/shop/products/{id}/inquiry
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
     * POST /api/v1/shop/products/{id}/chat/start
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
     * POST /api/v1/shop/products/{id}/chat/message
     */
    public function sendMessage(ServerRequestInterface $request, int $productId = 0): ResponseInterface
    {
        if ($this->isOnDemandMode() || !$this->isLiveChatEnabled()) {
            $denyMsg = $this->isOnDemandMode()
                ? 'Direct anonymous thread mutation is disabled on On-Demand tiers.'
                : self::LIVE_CHAT_DISABLED_MSG;

            return $this->jsonError($this->responseFactory, $denyMsg, 403);
        }
        $resolvedId = (int) ($request->getAttribute('id') ?? $productId);
        $valResult = $this->validationService->validateRequest($request, ShopChatSendMessageDto::class);
        if (!$valResult->isValid || !$valResult->dto instanceof ShopChatSendMessageDto) {
            return $this->jsonError(
                $this->responseFactory,
                $valResult->getFirstError() ?? 'Invalid chat message payload.',
                422
            );
        }

        return $this->dispatchCustomerChatMessage($valResult->dto, $resolvedId);
    }

    private function dispatchCustomerChatMessage(ShopChatSendMessageDto $dto, int $resolvedId): ResponseInterface
    {
        try {
            $result = $this->chatService->addCustomerMessage($dto->threadToken, $dto->message, $resolvedId);

            return $this->jsonSuccess($this->responseFactory, [
                'success'    => true,
                'message_id' => $result['message_id'],
                'created_at' => $result['created_at'],
            ], 200);
        } catch (InvalidArgumentException $e) {
            error_log('[ShopProductChatApiController] sendMessage validation: ' . $e->getMessage());
            [$errMsg, $errCode] = ['Invalid message payload.', 422];
        } catch (ShopChatException $e) {
            error_log('[ShopProductChatApiController] sendMessage thread error: ' . $e->getMessage());
            [$errMsg, $errCode] = ['Conversation thread is unavailable or closed.', 404];
        } catch (Exception $e) {
            error_log('[ShopProductChatApiController] sendMessage failed: ' . $e->getMessage());
            [$errMsg, $errCode] = ['Failed to send message.', 500];
        }

        return $this->jsonError($this->responseFactory, $errMsg, $errCode);
    }

    /**
     * Retrieves all messages for an existing inquiry thread using `X-Chat-Thread-Token` header.
     * GET /api/v1/shop/products/{id}/chat/messages
     */
    public function getMessages(ServerRequestInterface $request, int $productId = 0): ResponseInterface
    {
        if ($this->isOnDemandMode() || !$this->isLiveChatEnabled()) {
            $denyMsg = $this->isOnDemandMode()
                ? 'Direct anonymous thread read is disabled on On-Demand tiers.'
                : self::LIVE_CHAT_DISABLED_MSG;

            return $this->jsonError($this->responseFactory, $denyMsg, 403);
        }
        $resolvedId = (int) ($request->getAttribute('id') ?? $productId);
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

    /**
     * Retrieves public FAQ Q&A entries for product detail page.
     * GET /api/v1/shop/products/{id}/faq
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
        $visitorCtx = StorefrontWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);

        return $this->catalogService->isProductVisibleToVisitor($productId, $this->viewAccessPolicy, $visitorCtx);
    }

    private function handleStructuredProductInquiry(
        ServerRequestInterface $request,
        int $productId,
        ?int $customerId,
        bool $requirePrivacy
    ): ResponseInterface {
        $enrichedRequest = $this->hydrateAuthenticatedRequest($request, $customerId);
        $valResult = $this->validationService->validateRequest($enrichedRequest, ShopProductQuestionDto::class);
        $error = null;
        if (!$valResult->isValid || !$valResult->dto instanceof ShopProductQuestionDto) {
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
        ShopProductQuestionDto $dto,
        int $productId,
        ?int $customerId,
        ServerRequestInterface $request
    ): ResponseInterface {
        try {
            $locale = StorefrontWebContextHelper::resolveShopLocale($request);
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
            error_log('[ShopProductChatApiController] submitInquiry validation: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Invalid product inquiry submission.', 422);
        } catch (Exception $e) {
            error_log('[ShopProductChatApiController] submitInquiry failed: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Failed to submit product inquiry.', 500);
        }
    }

    private function executeContactSubmission(
        ShopContactInquiryDto $dto,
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
            error_log('[ShopProductChatApiController] submitContact validation: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Invalid contact inquiry submission.', 422);
        } catch (Exception $e) {
            error_log('[ShopProductChatApiController] submitContact failed: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Failed to submit contact inquiry.', 500);
        }
    }

    private function hydrateAuthenticatedRequest(
        ServerRequestInterface $request,
        ?int $customerId
    ): ServerRequestInterface {
        if ($customerId === null || $this->customerService === null) {
            return $request;
        }
        $customer = $this->customerService->getCustomer($customerId);
        if ($customer === null) {
            return $request;
        }

        $body = (array) $request->getParsedBody();
        if (trim((string) ($body['first_name'] ?? $body['firstName'] ?? '')) === ''
            && trim((string) ($customer->firstName ?? '')) !== '') {
            $body['first_name'] = $customer->firstName;
        }
        if (trim((string) ($body['last_name'] ?? $body['lastName'] ?? '')) === ''
            && trim((string) ($customer->lastName ?? '')) !== '') {
            $body['last_name'] = $customer->lastName;
        }
        if (trim((string) ($body['email'] ?? '')) === '') {
            $body['email'] = $customer->email;
        }
        if (!isset($body['privacy_accepted']) && !isset($body['privacyAccepted'])) {
            $body['privacy_accepted'] = true;
        }

        return $request->withParsedBody($body);
    }

    private function isLiveChatEnabled(): bool
    {
        return $this->liveChatEnabled
            ?? RuntimeSettingResolver::getBool('shop.product_live_chat_enabled', default: false);
    }

    private function isOnDemandMode(): bool
    {
        return $this->residencyPolicy?->isOnDemandTier(AppTier::shop()) === true;
    }
}
