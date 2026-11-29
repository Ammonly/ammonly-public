<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Mail\Application\Service\EmailTemplateCompilerService;
use App\Modules\Mail\Application\Service\EmailTemplateCompilerServiceInterface;
use App\Modules\Mail\Domain\Repository\MailTemplateRepositoryInterface;
use App\Modules\Mail\Domain\Service\EmailBlockRegistry;
use App\Shared\Utils\JsonArrayHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Web Controller for Email Template Visual Block Builder and Block Persistence.
 *
 * Exclusively manages email templates (`mail_templates` module across tiers `p_`, `h_`, `c_`, `s_`)
 * with strict fail-close capability and record-level authorization.
 *
 * @package App\Modules\Mail\Presentation\Web
 */
final readonly class MailTemplateWebController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string HEADER_NO_CACHE = 'no-store, no-cache, must-revalidate, max-age=0';
    private const string ROUTE_TEMPLATES_PREFIX = '/mail/templates/';
    private const string MODULE_NAME = 'mail_templates';

    private EmailTemplateCompilerServiceInterface $compiler;

    /**
     * MailTemplateWebController constructor.
     *
     * @param ResponseFactoryInterface                   $responseFactory    PSR-17 response factory.
     * @param TwigEnvironment|null                       $twig               Twig template engine.
     * @param EmailTemplateCompilerServiceInterface|null $compiler           Email block compiler.
     * @param MailTemplateRepositoryInterface|null       $templateRepository Template repository.
     * @param PermissionContextFactory|null              $contextFactory     Security context factory.
     * @param PermissionGuard|null                       $permissionGuard    Capability guard.
     * @param AdminTierContextServiceInterface|null      $tierContext        Optional tier context service.
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?TwigEnvironment $twig = null,
        ?EmailTemplateCompilerServiceInterface $compiler = null,
        private ?MailTemplateRepositoryInterface $templateRepository = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?AdminTierContextServiceInterface $tierContext = null,
    ) {
        $this->compiler = $compiler ?? new EmailTemplateCompilerService();
    }

    /**
     * Handles GET /mail/templates/builder/{templateId}
     *
     * @param int                         $templateId Target template ID.
     * @param ServerRequestInterface|null $request    Incoming HTTP request.
     * @return ResponseInterface Rendered visual email block builder view.
     */
    public function builder(int $templateId, ?ServerRequestInterface $request = null): ResponseInterface
    {
        $ctxOrResponse = $this->authorizeBuilderRequest($request);
        if ($ctxOrResponse instanceof ResponseInterface) {
            return $ctxOrResponse;
        }

        /** @var ServerRequestInterface $request */
        [$prefixOverride, $tierQuerySuffix] = $this->resolveTierOverride($request, $ctxOrResponse);
        $templateOrResponse = $this->loadAuthorizedTemplate($templateId, $prefixOverride, $ctxOrResponse, 'read', true);
        if ($templateOrResponse instanceof ResponseInterface) {
            return $templateOrResponse;
        }
        $template = $templateOrResponse;

        $blocksJson = !empty($template['blocks_json'])
            ? JsonArrayHelper::decode((string) $template['blocks_json'])
            : null;
        if (is_array($blocksJson) && array_is_list($blocksJson)) {
            $blocksJson = ['blocks' => $blocksJson];
        }
        if (!is_array($blocksJson) || empty($blocksJson['blocks'])) {
            $blocksJson = $this->resolveDefaultEmailBlocks($template);
        }

        $templateDto = (object) [
            'id'           => (int) $template['id'],
            'name'         => (string) ($template['name'] ?? 'Email Template'),
            'code'         => (string) ($template['code'] ?? ''),
            'subject'      => (string) ($template['subject'] ?? ''),
            'bodyHtml'     => (string) ($template['body_html'] ?? ''),
            'blocksJson'   => $blocksJson,
            'cssStyles'    => (string) ($template['css_styles'] ?? ''),
            'languageCode' => (string) ($template['language_code'] ?? 'pl'),
        ];

        /** @var TwigEnvironment $twig */
        $twig = $this->twig;
        $defaultReturn = self::ROUTE_TEMPLATES_PREFIX . $templateId . $tierQuerySuffix;
        $rawReturn = (string) ($request->getQueryParams()['return_url'] ?? $defaultReturn);
        $html = $twig->render('modules/mail_templates/builder.twig', [
            'template'          => $templateDto,
            'blocks'            => $blocksJson['blocks'] ?? [],
            'block_definitions' => EmailBlockRegistry::getAll(),
            'save_url'          => '/mail/templates/save-blocks/' . $templateId . $tierQuerySuffix,
            'return_url'        => SafeRedirectPathNormalizer::normalize($rawReturn, $defaultReturn),
        ]);

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }

    private function authorizeBuilderRequest(?ServerRequestInterface $request): PermissionContext|ResponseInterface
    {
        if ($this->twig === null) {
            $response = $this->responseFactory->createResponse(500)
                ->withHeader('Content-Type', 'text/plain; charset=utf-8');
            $response->getBody()->write('Twig template engine is not configured.');

            return $response;
        }
        if ($request === null || $this->contextFactory === null) {
            return $this->responseFactory->createResponse(403);
        }

        $ctx = $this->contextFactory->createFromRequest($request);
        $guard = $this->permissionGuard ?? new PermissionGuard();
        $allowed = $guard->canView($ctx, self::MODULE_NAME) || $guard->canAction($ctx, 'edit', self::MODULE_NAME);

        return $allowed ? $ctx : $this->responseFactory->createResponse(403);
    }

    /**
     * @return array<string, mixed>|ResponseInterface
     */
    private function loadAuthorizedTemplate(
        int $templateId,
        ?string $prefixOverride,
        PermissionContext $ctx,
        string $recordOp,
        bool $renderHtmlNotFound
    ): array|ResponseInterface {
        $template = $this->findTemplateRow($templateId, $prefixOverride);
        if ($template === null) {
            $response = $this->responseFactory->createResponse(404);
            if ($renderHtmlNotFound) {
                $response = $response->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
                $response->getBody()->write('Email template with specified ID does not exist.');
            }

            return $response;
        }

        $guard = $this->permissionGuard ?? new PermissionGuard();
        $recordSubject = array_merge($template, ['module' => self::MODULE_NAME]);

        return $guard->canRecord($ctx, $recordSubject, $recordOp)
            ? $template
            : $this->responseFactory->createResponse(403);
    }

    /**
     * Handles POST /mail/templates/save-blocks/{templateId}
     *
     * @param ServerRequestInterface $request    Incoming request.
     * @param int                    $templateId Target template ID.
     * @return ResponseInterface Redirect or confirmation response.
     */
    public function saveBlocks(ServerRequestInterface $request, int $templateId): ResponseInterface
    {
        $ctx = $this->contextFactory?->createFromRequest($request);
        $guard = $this->permissionGuard ?? new PermissionGuard();
        if ($ctx === null || !$guard->canAction($ctx, 'edit', self::MODULE_NAME)) {
            return $this->responseFactory->createResponse(403);
        }

        [$prefixOverride, $tierQuerySuffix] = $this->resolveTierOverride($request, $ctx);
        $templateOrResponse = $this->loadAuthorizedTemplate($templateId, $prefixOverride, $ctx, 'edit', false);
        if ($templateOrResponse instanceof ResponseInterface) {
            return $templateOrResponse;
        }

        $body = $request->getParsedBody();
        $data = is_array($body) ? $body : [];
        $rawBlocks = (string) ($data['blocks_json'] ?? '');
        $cssStyles = $this->sanitizeCss((string) ($data['css_styles'] ?? ''));

        $compiledHtml = $rawBlocks !== '' ? $this->compiler->compileBlocks($rawBlocks, $cssStyles) : '';
        if ($compiledHtml === '' && isset($data['body_html'])) {
            $compiledHtml = HtmlSanitizerService::sanitizeRichText((string) $data['body_html']);
        }

        $this->updateTemplateRow($templateId, $rawBlocks, $compiledHtml, $cssStyles, $prefixOverride);

        $fallbackReturn = self::ROUTE_TEMPLATES_PREFIX . $templateId . $tierQuerySuffix;
        $rawReturn = (string) ($data['return_url'] ?? $fallbackReturn);
        $returnUrl = SafeRedirectPathNormalizer::normalize($rawReturn, $fallbackReturn);

        return $this->responseFactory->createResponse(302)
            ->withHeader('Location', $returnUrl)
            ->withHeader('Cache-Control', self::HEADER_NO_CACHE);
    }

    /**
     * Resolves tier table prefix override when switching tiers in Panel or via explicit request parameter.
     *
     * @return array{0: ?string, 1: string} [prefixOverride, tierQuerySuffix]
     */
    private function resolveTierOverride(ServerRequestInterface $request, PermissionContext $ctx): array
    {
        if ($ctx->actorTierId !== AppTier::panel()->tierId()) {
            $actorTier = AppTier::tryFromTierId($ctx->actorTierId);

            return [$actorTier?->prefix(), ''];
        }

        $query = $request->getQueryParams();
        $body = $request->getParsedBody();
        $data = is_array($body) ? $body : [];
        $rawTier = $query['tier'] ?? $query['level'] ?? $data['tier'] ?? $data['level'] ?? null;

        if (is_string($rawTier) && trim($rawTier) !== '') {
            $tier = AppTier::tryFromProfile(trim($rawTier));
            if ($tier !== null) {
                $this->tierContext?->setActiveTier($tier);
                $suffix = '?tier=' . rawurlencode($tier->folderName());

                return [$tier->prefix(), $suffix];
            }
        }

        $activeTier = $this->tierContext?->getActiveTier($request);
        $suffix = ($activeTier !== null && $activeTier !== AppTier::panel())
            ? '?tier=' . rawurlencode($activeTier->folderName())
            : '';

        return [$activeTier?->prefix(), $suffix];
    }

    /**
     * Strips HTML and style closing tags from custom CSS string.
     */
    private function sanitizeCss(string $css): string
    {
        if ($css === '') {
            return '';
        }

        $stripped = preg_replace('#</?\s*(?:style|script)[^>]*>#i', '', $css) ?? '';

        return trim(strip_tags($stripped));
    }

    /**
     * Resolves default email blocks when blocks_json is empty.
     *
     * @param array<string, mixed> $template Row data.
     * @return array{blocks: array<int, array<string, mixed>>}
     */
    private function resolveDefaultEmailBlocks(array $template): array
    {
        $code = (string) ($template['code'] ?? '');
        $lang = (string) ($template['language_code'] ?? 'pl');
        if ($code === 'PASSWORD_RESET') {
            return ['blocks' => EmailBlockRegistry::getPasswordResetDefaultBlocks($lang)];
        }

        $name = (string) ($template['name'] ?? 'Notification');
        $bodyHtml = (string) ($template['body_html'] ?? '');
        $content = $bodyHtml !== ''
            ? HtmlSanitizerService::sanitizeRichText($bodyHtml)
            : 'System notification content.';

        return [
            'blocks' => [
                [
                    'id'    => 'eml_def_header',
                    'type'  => 'email_header_logo',
                    'sort'  => 10,
                    'props' => ['app_name' => 'Ammonly', 'align' => 'center'],
                ],
                [
                    'id'    => 'eml_def_heading',
                    'type'  => 'email_heading',
                    'sort'  => 20,
                    'props' => ['text' => $name, 'level' => 'h2', 'align' => 'left', 'color' => '#1e293b'],
                ],
                [
                    'id'    => 'eml_def_paragraph',
                    'type'  => 'email_paragraph',
                    'sort'  => 30,
                    'props' => ['content' => $content, 'align' => 'left', 'color' => '#334155'],
                ],
                [
                    'id'    => 'eml_def_footer',
                    'type'  => 'email_footer_unsubscribe',
                    'sort'  => 40,
                    'props' => [
                        'company_name' => 'Ammonly Platform',
                        'notice_text'  => 'Message generated automatically by the system.',
                    ],
                ],
            ],
        ];
    }

    /**
     * Finds email template row from database.
     *
     * @return array<string, mixed>|null
     */
    private function findTemplateRow(int $templateId, ?string $prefixOverride = null): ?array
    {
        return $this->templateRepository?->findById($templateId, $prefixOverride);
    }

    /**
     * Updates email template blocks and compiled HTML.
     */
    private function updateTemplateRow(
        int $templateId,
        string $blocksJson,
        string $compiledHtml,
        string $cssStyles,
        ?string $prefixOverride = null
    ): void {
        $this->templateRepository?->updateBlocks(
            $templateId,
            $blocksJson !== '' ? $blocksJson : null,
            $compiledHtml,
            $cssStyles !== '' ? $cssStyles : null,
            $prefixOverride
        );
    }
}
