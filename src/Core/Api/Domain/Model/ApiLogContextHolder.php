<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Request-scoped mutable holder capturing post-authentication actor metadata for ApiLoggingMiddleware.
 *
 * Bridges PSR-7 request immutability so outer ApiLoggingMiddleware records both early pre-auth
 * rejections (400/413/415/426/429) AND post-auth `user_id`, `api_key_id`, `api_plane`,
 * `actor_tier_id`, and `route_pattern` populated by inner authentication/gateway middlewares.
 *
 * @package App\Core\Api\Domain\Model
 */
final class ApiLogContextHolder
{
    public const string ATTRIBUTE_NAME = 'api_log_context_holder';

    public ?int $userId = null;
    public ?int $apiKeyId = null;
    public ?int $actorTierId = null;
    public ?int $clientInstanceId = null;
    public string $apiPlane = 'user';
    public ?string $routePattern = null;

    /**
     * Enriches log context fields from an authenticated or gateway-validated PSR-7 request.
     */
    public function enrichFromRequest(\Psr\Http\Message\ServerRequestInterface $request): void
    {
        $uid = $request->getAttribute('user_id') ?? $request->getAttribute('actor_user_id');
        if (is_numeric($uid) && (int) $uid > 0) {
            $this->userId = (int) $uid;
        }

        $keyId = $request->getAttribute('api_key_id');
        if (is_numeric($keyId) && (int) $keyId > 0) {
            $this->apiKeyId = (int) $keyId;
        } else {
            $apiKey = $request->getAttribute('api_key');
            if ($apiKey instanceof ApiKey && $apiKey->id > 0) {
                $this->apiKeyId = $apiKey->id;
            }
        }

        $tierId = $request->getAttribute('actor_tier_id') ?? $request->getAttribute('tier_id');
        if (is_numeric($tierId) && (int) $tierId > 0) {
            $this->actorTierId = (int) $tierId;
        }

        $planeAttr = $request->getAttribute('api_plane');
        if ($planeAttr instanceof ApiPlane) {
            $this->apiPlane = $planeAttr->value;
        } elseif (is_string($planeAttr) && $planeAttr !== '') {
            $this->apiPlane = $planeAttr;
        }

        $pattern = $request->getAttribute('route_pattern') ?? $request->getAttribute('tier_normalized_path');
        if (is_string($pattern) && $pattern !== '') {
            $this->routePattern = $pattern;
        }
    }
}
