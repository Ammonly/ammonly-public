<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Deduplicates Knowledge Base helpfulness votes per `(tier_prefix, article_id, actor_user_id)`.
 *
 * Uses PSR-7 request `SessionInterface` when present and falls back to a bounded,
 * worker-resettable in-memory LRU map (`BoundedLruMap`) for stateless/test requests.
 *
 * @package App\Core\Engine\Presentation\Web\Support
 */
final class KbVoteDeduplicator implements ResettableCacheInterface
{
    private const string SESSION_KEY = 'kb_voted_articles';
    private const int MAX_SESSION_ENTRIES = 256;
    private const int MAX_MEMORY_ENTRIES = 1024;

    /** @var array<string, bool> */
    private static array $inMemoryVotes = [];

    /**
     * Attempts to claim a unique vote slot for the actor and article.
     *
     * @return bool True when this is the first vote (slot claimed); false when already voted.
     */
    public function claimVote(
        ServerRequestInterface $request,
        string $tierPrefix,
        int $articleId,
        int $actorUserId,
    ): bool {
        if ($articleId <= 0 || $actorUserId <= 0) {
            return false;
        }
        $voteKey = sprintf('%s:%d:%d', $tierPrefix, $articleId, $actorUserId);
        $session = $request->getAttribute('session');
        if ($session instanceof SessionInterface) {
            return $this->claimInSession($session, $voteKey);
        }

        return $this->claimInMemory($voteKey);
    }

    public static function resetMemoryState(): void
    {
        self::$inMemoryVotes = [];
    }

    private function claimInSession(SessionInterface $session, string $voteKey): bool
    {
        $raw = $session->get(self::SESSION_KEY);
        $votes = is_array($raw) ? $raw : [];
        if (!empty($votes[$voteKey])) {
            return false;
        }
        $votes[$voteKey] = true;
        if (count($votes) > self::MAX_SESSION_ENTRIES) {
            $votes = array_slice($votes, -self::MAX_SESSION_ENTRIES, null, true);
        }
        $session->set(self::SESSION_KEY, $votes);

        return true;
    }

    private function claimInMemory(string $voteKey): bool
    {
        if (BoundedLruMap::has(self::$inMemoryVotes, $voteKey)) {
            return false;
        }
        BoundedLruMap::put(self::$inMemoryVotes, $voteKey, true, self::MAX_MEMORY_ENTRIES, self::class);

        return true;
    }
}
