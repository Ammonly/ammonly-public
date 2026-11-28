<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Modules\Integrations\Application\Service\EmailSecurityScanner;
use App\Modules\Mail\Application\Contract\EmailContextAssociationServiceInterface;
use App\Modules\Mail\Application\Contract\EmailContextCrmResolverInterface;
use App\Modules\Mail\Application\Service\WebmailAuthService;
use App\Modules\Mail\Application\Service\WebmailFolderService;
use App\Modules\Mail\Application\Service\WebmailMessageService;
use App\Modules\Mail\Domain\Contract\WebmailSenderServiceInterface;
use App\Modules\Mail\Domain\Repository\MailRepositoryInterface;
use App\Modules\Mail\Domain\Repository\WebmailRecipientLookupRepositoryInterface;
use App\Modules\Mail\Presentation\Security\WebmailPermissionAuthorizer;
use App\Modules\Pdf\Application\Service\PdfGeneratorServiceInterface;
use App\Modules\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * Webmail HTMX Partial Swapping Controller.
 */
final readonly class WebmailHtmxController
{
    private WebmailFoldersHtmxController $foldersController;
    private WebmailComposeHtmxController $composeController;
    private WebmailMessageDetailHtmxController $detailController;
    private WebmailMessageActionHtmxController $actionController;
    private WebmailSettingsHtmxController $settingsController;
    private WebmailMessageListHtmxController $listController;
    private WebmailPermissionAuthorizer $authorizer;

    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private WebmailAuthService $authService,
        private WebmailFolderService $folderService,
        private WebmailMessageService $messageService,
        private WebmailSenderServiceInterface $senderService,
        private MailRepositoryInterface $mailRepo,
        private ?EmailSecurityScanner $securityScanner = null,
        private ?EmailContextAssociationServiceInterface $associationService = null,
        ?WebmailFoldersHtmxController $foldersController = null,
        ?WebmailComposeHtmxController $composeController = null,
        ?WebmailMessageDetailHtmxController $detailController = null,
        private ?PdfGeneratorServiceInterface $pdfGenerator = null,
        private ?PdfTemplateRepositoryInterface $pdfTemplateRepo = null,
        ?WebmailMessageActionHtmxController $actionController = null,
        ?WebmailSettingsHtmxController $settingsController = null,
        ?WebmailMessageListHtmxController $listController = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?EmailContextCrmResolverInterface $crmResolver = null,
        private ?WebmailRecipientLookupRepositoryInterface $recipientRepo = null,
        ?WebmailPermissionAuthorizer $authorizer = null,
        private ?WebmailAttachmentStagingService $stagingService = null,
        private ?WebmailCalendarInviteEnricher $calendarEnricher = null,
        private ?WebmailTemplateLookupService $templateLookupService = null,
        private ?WebmailAttachmentAndReceiptHtmxController $receiptController = null,
        private ?\App\Core\Security\Encryption\EncryptionServiceInterface $encryption = null,
        private ?\App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService $oauthTokenService = null,
        private ?WebmailOAuth2HtmxController $oauth2Controller = null,
        private ?\Yiisoft\Session\SessionInterface $session = null,
    ) {
        $this->authorizer = $authorizer
            ?? new WebmailPermissionAuthorizer($this->permissionGuard, $this->contextFactory);
        $this->foldersController = $foldersController ?? new WebmailFoldersHtmxController(
            $this->twig, $this->currentUser, $this->responseFactory,
            $this->authService, $this->folderService, $this->mailRepo
        );
        $this->composeController = $composeController ?? new WebmailComposeHtmxController(
            $this->twig, $this->currentUser, $this->responseFactory, $this->authService,
            $this->messageService, $this->senderService, $this->mailRepo,
            $this->pdfGenerator, $this->pdfTemplateRepo, $this->stagingService, $this->calendarEnricher,
            null, $this->templateLookupService, $this->permissionGuard, $this->contextFactory, $this->recipientRepo
        );
        $this->detailController = $detailController ?? new WebmailMessageDetailHtmxController(
            $this->twig, $this->currentUser, $this->responseFactory, $this->messageService,
            $this->securityScanner, $this->associationService, $this->crmResolver,
            null, $this->contextFactory, $this->folderService
        );
        $this->actionController = $actionController ?? new WebmailMessageActionHtmxController(
            $this->twig, $this->currentUser, $this->responseFactory, $this->authService,
            $this->messageService, $this->crmResolver
        );
        $this->settingsController = $settingsController ?? new WebmailSettingsHtmxController(
            $this->twig, $this->currentUser, $this->responseFactory, $this->authService, $this->folderService,
            null, $this->contextFactory, $this->mailRepo, $this->encryption, $this->oauthTokenService
        );
        $this->listController = $listController ?? new WebmailMessageListHtmxController(
            $this->twig, $this->currentUser, $this->responseFactory, $this->authService, $this->messageService
        );
    }

    public function foldersTree(ServerRequestInterface $request, bool $preferCache = false): ResponseInterface
    {
        return $this->guardView($request) ?? $this->foldersController->foldersTree($request, $preferCache);
    }

    public function accountFolders(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardView($request) ?? $this->foldersController->accountFolders($request);
    }

    public function messagesList(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardView($request) ?? $this->listController->messagesList($request);
    }

    public function messagePreview(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardView($request) ?? $this->detailController->messagePreview($request);
    }

    public function trustSender(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_MESSAGE_MANAGE)
            ?? $this->detailController->trustSender($request);
    }

    public function messageSecurityCheck(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardView($request) ?? $this->detailController->messageSecurityCheck($request);
    }

    public function messageRelations(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardView($request) ?? $this->detailController->messageRelations($request);
    }

    public function messageRelationsDetect(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_RELATIONS)
            ?? $this->detailController->messageRelationsDetect($request);
    }

    public function messageRelationsUnlink(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_RELATIONS)
            ?? $this->detailController->messageRelationsUnlink($request);
    }

    public function messageRelationsDrawer(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardView($request) ?? $this->detailController->messageRelationsDrawer($request);
    }

    public function messageRelationsLink(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_RELATIONS)
            ?? $this->detailController->messageRelationsLink($request);
    }

    public function messageRelationsSearch(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardView($request) ?? $this->detailController->messageRelationsSearch($request);
    }

    public function toggleFlag(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_MESSAGE_MANAGE)
            ?? $this->actionController->toggleFlag($request);
    }

    public function composeModal(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_SEND, 'create')
            ?? $this->composeController->composeModal($request);
    }

    public function sendMessage(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_SEND, 'create')
            ?? $this->composeController->sendMessage($request);
    }

    public function saveDraft(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_SEND, 'create')
            ?? $this->composeController->saveDraft($request);
    }

    public function quickSaveTemplate(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_SEND, 'create')
            ?? $this->composeController->quickSaveTemplate($request);
    }

    public function oauth2Authorize(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE)
            ?? $this->oauth2()->authorize($request);
    }

    public function oauth2Callback(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE)
            ?? $this->oauth2()->callback($request);
    }

    public function importMessages(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_MESSAGE_MANAGE, 'create')
            ?? $this->actionController->importMessages($request);
    }

    public function loginSubmit(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE)
            ?? $this->settingsController->loginSubmit($request);
    }

    public function settingsModal(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE)
            ?? $this->settingsController->settingsModal($request);
    }

    public function saveSettings(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE)
            ?? $this->settingsController->saveSettings($request);
    }

    public function saveSieveSettings(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE)
            ?? $this->settingsController->saveSieveSettings($request);
    }

    public function folderModal(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_FOLDER_MANAGE)
            ?? $this->foldersController->folderModal($request);
    }

    public function createFolder(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_FOLDER_MANAGE)
            ?? $this->foldersController->createFolder($request);
    }

    public function reorderMailboxes(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE)
            ?? $this->foldersController->reorderMailboxes($request);
    }

    public function moveMailbox(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE)
            ?? $this->foldersController->moveMailbox($request);
    }

    public function reorderFolder(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_FOLDER_MANAGE)
            ?? $this->foldersController->reorderFolder($request);
    }

    public function nestFolder(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_FOLDER_MANAGE)
            ?? $this->foldersController->nestFolder($request);
    }

    public function renameFolder(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_FOLDER_MANAGE)
            ?? $this->foldersController->renameFolder($request);
    }

    public function deleteFolder(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_FOLDER_MANAGE, 'delete')
            ?? $this->foldersController->deleteFolder($request);
    }

    public function deleteFolderModal(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_FOLDER_MANAGE, 'delete')
            ?? $this->foldersController->deleteFolderModal($request);
    }

    public function deleteFolderConfirm(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_FOLDER_MANAGE, 'delete')
            ?? $this->foldersController->deleteFolderConfirm($request);
    }

    public function mailboxInfoModal(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardView($request) ?? $this->foldersController->mailboxInfoModal($request);
    }

    public function unassignMailboxModal(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE, 'delete')
            ?? $this->foldersController->unassignMailboxModal($request);
    }

    public function unassignMailboxConfirm(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_ACCOUNT_MANAGE, 'delete')
            ?? $this->foldersController->unassignMailboxConfirm($request);
    }

    public function messageAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_MESSAGE_MANAGE)
            ?? $this->actionController->messageAction($request);
    }

    public function messageSource(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_DOWNLOAD_RAW, 'read')
            ?? $this->detailController->messageSource($request);
    }

    public function attachmentPreview(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_DOWNLOAD_ATTACHMENT, 'read')
            ?? $this->receipt()->attachmentPreview($request);
    }

    public function sendReadReceipt(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_SEND, 'create')
            ?? $this->receipt()->sendReadReceipt($request);
    }

    public function importVcardContact(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guardAction($request, WebmailPermissionAuthorizer::ACTION_RELATIONS, 'create')
            ?? $this->receipt()->importVcardContact($request, $this->authorizer->resolveContext($request));
    }

    private function oauth2(): WebmailOAuth2HtmxController
    {
        return $this->oauth2Controller ?? new WebmailOAuth2HtmxController(
            $this->twig, $this->currentUser, $this->responseFactory,
            $this->authService, $this->mailRepo, $this->encryption, null, $this->session
        );
    }

    private function receipt(): WebmailAttachmentAndReceiptHtmxController
    {
        return $this->receiptController ?? new WebmailAttachmentAndReceiptHtmxController(
            $this->twig, $this->currentUser, $this->responseFactory,
            $this->authService, $this->messageService, $this->senderService
        );
    }

    private function guardView(ServerRequestInterface $request): ?ResponseInterface
    {
        return $this->authorizer->canAccessWebmail($request)
            ? null
            : $this->authorizer->createHtmxForbiddenResponse($this->responseFactory);
    }

    private function guardAction(
        ServerRequestInterface $request,
        string $action,
        string $fallback = 'edit'
    ): ?ResponseInterface {
        return $this->authorizer->canPerformAction($request, $action, $fallback)
            ? null
            : $this->authorizer->createHtmxForbiddenResponse($this->responseFactory);
    }
}
