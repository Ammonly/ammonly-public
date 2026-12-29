<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\HtmxEngineExtendedActionGateway;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Web\Dto\KbVoteRequestDto;
use App\Core\Engine\Presentation\Web\Dto\PublishKbFromTicketDto;
use App\Core\Engine\Presentation\Web\HtmxEngineRequestHandler;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles Knowledge Base HTMX actions: Publish from Ticket, Quick Search, and Deduplicated Article Voting.
 *
 * @package App\Core\Engine\Presentation\Web\Support
 */
final readonly class HtmxTicketKbActionsHandler
{
    private const string ERR_DB_UNAVAILABLE = 'Database unavailable';
    private const string ERR_FORBIDDEN = 'Forbidden';
    private const string ERR_VALIDATION = 'Validation failed';
    private const string MODULE_KB = 'knowledge_base';
    private const string MODULE_TICKETS = 'tickets';

    private RequestValidationService $validator;
    private KbVoteDeduplicator $voteDeduplicator;

    public function __construct(
        private HtmxEngineRequestHandler $parent,
        ?RequestValidationService $validator = null,
        ?KbVoteDeduplicator $voteDeduplicator = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
        $this->voteDeduplicator = $voteDeduplicator ?? new KbVoteDeduplicator();
    }

    public function handlePublishKb(
        ServerRequestInterface $r,
        int $ticketId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $method = $r->getMethod();
        if ($method !== 'GET' && $method !== 'POST') {
            return $this->parent->getFactory()->createResponse(405);
        }
        $resolved = $this->authorizePublishKb($ticketId, $ctx);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        [$gw, $ticket] = $resolved;

        return $method === 'GET'
            ? $this->renderTwigModal('engine/modals/modal_kb_publish_from_ticket.twig', [
                'ticket_id' => $ticketId,
                'ticket'    => $ticket,
            ])
            : $this->executePublishKb($r, $gw, $ticketId, $ctx);
    }

    public function handleKbQuickSearch(ServerRequestInterface $r, PermissionContext $ctx): ResponseInterface
    {
        $gw = $this->parent->getEngineApi()->getExtendedActionGateway();
        if (!$gw->isAvailable()) {
            return $this->json(['error' => self::ERR_DB_UNAVAILABLE], 503);
        }
        $guard = $gw->getGuard();
        $prefix = $gw->resolveActiveTierPrefix($ctx);
        $hdCompanyId = $prefix !== null
            ? CompanyIsolationScopeResolver::resolve($guard, $ctx, $prefix, self::MODULE_KB)
            : false;
        $canSearch = $prefix !== null
            && $ctx->isAuthenticated()
            && $guard->canView($ctx, self::MODULE_KB, self::MODULE_KB)
            && $hdCompanyId !== false;
        if (!$canSearch) {
            return $this->json(['error' => self::ERR_FORBIDDEN], 403);
        }

        $q = $r->getQueryParams();
        $search = isset($q['q']) && is_string($q['q']) ? trim($q['q']) : '';
        $target = isset($q['target']) && is_string($q['target']) ? trim($q['target']) : '';

        return $this->renderTwigModal('engine/modals/modal_kb_quick_search.twig', [
            'articles'         => $gw->searchKbArticles($search, $prefix, $hdCompanyId),
            'canned_responses' => $gw->searchCannedResponses($search, $prefix, $hdCompanyId),
            'target_textarea'  => $target,
            'query'            => $search,
        ]);
    }

    public function handleKbVote(
        ServerRequestInterface $r,
        int $articleId,
        PermissionContext $ctx,
    ): ResponseInterface {
        if ($r->getMethod() !== 'POST') {
            return $this->parent->getFactory()->createResponse(405);
        }
        $resolved = $this->authorizeKbVote($articleId, $ctx);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        [$gw, $prefix, $hdCompanyId] = $resolved;

        return $this->executeKbVote($r, $gw, $articleId, $prefix, $hdCompanyId, $ctx);
    }

    private function executeKbVote(
        ServerRequestInterface $r,
        HtmxEngineExtendedActionGateway $gw,
        int $articleId,
        string $prefix,
        ?int $hdCompanyId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $validated = $this->validator->validateRequest($r, KbVoteRequestDto::class);
        if (!$validated->isValid || !$validated->dto instanceof KbVoteRequestDto) {
            return $this->json(['error' => self::ERR_VALIDATION, 'errors' => $validated->errors], 422);
        }

        if (!$this->voteDeduplicator->claimVote($r, $prefix, $articleId, $ctx->actorUserId)) {
            $existing = $gw->fetchKbArticle($articleId, $prefix, $hdCompanyId) ?? [];

            return $this->json([
                'error'         => 'You have already voted on this article.',
                'already_voted' => true,
                'data'          => $this->buildVoteDataPayload($articleId, $existing),
            ], 409);
        }

        $gw->incrementKbVote($articleId, $validated->dto->isHelpful(), $prefix, $hdCompanyId);
        $row = $gw->fetchKbArticle($articleId, $prefix, $hdCompanyId) ?? [];

        return $this->json(['status' => 'ok', 'data' => $this->buildVoteDataPayload($articleId, $row)], 200);
    }

    /** @return ResponseInterface|array{0: HtmxEngineExtendedActionGateway, 1: array<string, mixed>} */
    private function authorizePublishKb(int $ticketId, PermissionContext $ctx): ResponseInterface|array
    {
        $gw = $this->parent->getEngineApi()->getExtendedActionGateway();
        if (!$gw->isAvailable()) {
            return $this->json(['error' => self::ERR_DB_UNAVAILABLE], 503);
        }
        $guard = $gw->getGuard();
        $prefix = $gw->resolveActiveTierPrefix($ctx);
        $ticketsTable = $prefix !== null ? $gw->resolveTicketsTable($prefix) : null;
        $hdCompanyId = $prefix !== null
            ? CompanyIsolationScopeResolver::resolve($guard, $ctx, $prefix, self::MODULE_TICKETS)
            : false;
        $canPub = $prefix !== null
            && $ticketsTable !== null
            && $ctx->isAuthenticated()
            && $guard->canView($ctx, self::MODULE_TICKETS, self::MODULE_TICKETS)
            && $guard->canAction($ctx, 'create', self::MODULE_KB)
            && $hdCompanyId !== false;
        if (!$canPub) {
            return $this->json(['error' => self::ERR_FORBIDDEN], 403);
        }
        $ticket = $gw->fetchScopedRow($ticketsTable, $ticketId, $prefix, $hdCompanyId);

        return match (true) {
            $ticket === null || (int) ($ticket['special_access'] ?? 1) !== 1
                => $this->json(['error' => 'Ticket not found'], 404),
            !$guard->canRecord($ctx, $ticket + ['module_name' => self::MODULE_TICKETS], 'read')
                => $this->json(['error' => self::ERR_FORBIDDEN], 403),
            default => [$gw, $ticket],
        };
    }

    private function executePublishKb(
        ServerRequestInterface $r,
        HtmxEngineExtendedActionGateway $gw,
        int $ticketId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $validated = $this->validator->validateRequest($r, PublishKbFromTicketDto::class);
        if (!$validated->isValid || !$validated->dto instanceof PublishKbFromTicketDto) {
            return $this->json(['error' => self::ERR_VALIDATION, 'errors' => $validated->errors], 422);
        }

        return $this->runPublishKb($gw, $ticketId, $validated->dto, $ctx);
    }

    private function runPublishKb(
        HtmxEngineExtendedActionGateway $gw,
        int $ticketId,
        PublishKbFromTicketDto $dto,
        PermissionContext $ctx,
    ): ResponseInterface {
        try {
            $result = $gw->createKbPublisherService()->publishFromTicket($ticketId, $dto->toOverridesArray(), $ctx);

            return $this->json(['status' => 'ok', 'data' => $result], 201)
                ->withHeader('HX-Trigger', (string) json_encode(['kbArticlePublished' => $result]));
        } catch (PermissionDeniedException $e) {
            error_log('[HtmxTicketKbActionsHandler] Publish KB denied: ' . $e->getMessage());

            return $this->json(['error' => self::ERR_FORBIDDEN], 403);
        } catch (InvalidArgumentException $e) {
            error_log('[HtmxTicketKbActionsHandler] Publish KB invalid input: ' . $e->getMessage());

            return $this->json(['error' => 'Unable to publish knowledge base article.'], 422);
        }
    }

    /** @return ResponseInterface|array{0: HtmxEngineExtendedActionGateway, 1: string, 2: ?int} */
    private function authorizeKbVote(int $articleId, PermissionContext $ctx): ResponseInterface|array
    {
        $gw = $this->parent->getEngineApi()->getExtendedActionGateway();
        if (!$gw->isAvailable()) {
            return $this->json(['error' => self::ERR_DB_UNAVAILABLE], 503);
        }
        $guard = $gw->getGuard();
        $prefix = $gw->resolveActiveTierPrefix($ctx);
        $hdCompanyId = $prefix !== null
            ? CompanyIsolationScopeResolver::resolve($guard, $ctx, $prefix, self::MODULE_KB)
            : false;
        $canVote = $prefix !== null
            && $ctx->isAuthenticated()
            && $guard->canView($ctx, self::MODULE_KB, self::MODULE_KB)
            && $hdCompanyId !== false;
        if (!$canVote) {
            return $this->json(['error' => self::ERR_FORBIDDEN], 403);
        }
        $article = $gw->fetchKbArticle($articleId, $prefix, $hdCompanyId);

        return match (true) {
            $article === null || (int) ($article['special_access'] ?? 1) !== 1
                => $this->json(['error' => 'Article not found'], 404),
            !$this->canAccessKbArticle($guard, $ctx, $article, $prefix)
                => $this->json(['error' => self::ERR_FORBIDDEN], 403),
            default => [$gw, $prefix, $hdCompanyId],
        };
    }

    /** @param array<string, mixed> $article */
    private function canAccessKbArticle(
        PermissionGuard $guard,
        PermissionContext $ctx,
        array $article,
        string $prefix,
    ): bool {
        $scope = (string) ($article['visibility_scope'] ?? 'public_helpdesk');
        $allowed = TierAccessPolicy::hasCompanyIsolationForPrefix($prefix)
            ? ['public', 'public_helpdesk', '']
            : ['public', 'public_helpdesk', 'internal', ''];
        if (!in_array($scope, $allowed, true)) {
            return false;
        }
        $subject = $article + ['module_name' => self::MODULE_KB];
        $isPublished = (string) ($article['article_status'] ?? 'published') === 'published';
        if ((int) ($article['special_access'] ?? 1) === 1 && $isPublished) {
            unset($subject['owner'], $subject['owner_id'], $subject['user_id'], $subject['created_by']);
        }

        return $guard->canRecord($ctx, $subject, 'read');
    }

    /**
     * @param array<string, mixed> $row
     * @return array{article_id: int, helpful_yes_count: int, helpful_no_count: int}
     */
    private function buildVoteDataPayload(int $articleId, array $row): array
    {
        return [
            'article_id'        => $articleId,
            'helpful_yes_count' => (int) ($row['helpful_yes_count'] ?? 0),
            'helpful_no_count'  => (int) ($row['helpful_no_count'] ?? 0),
        ];
    }

    /** @param array<string, mixed> $vars */
    private function renderTwigModal(string $template, array $vars): ResponseInterface
    {
        $twig = $this->parent->getTwig();
        $res = $this->parent->getFactory()->createResponse(200)
            ->withHeader('Content-Type', 'text/html; charset=UTF-8');
        $res->getBody()->write($twig !== null ? $twig->render($template, $vars) : '');

        return $res;
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status): ResponseInterface
    {
        $res = $this->parent->getFactory()->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=UTF-8');
        $res->getBody()->write((string) json_encode($payload));

        return $res;
    }
}
