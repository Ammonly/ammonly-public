<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use Psr\Http\Message\ServerRequestInterface;
use Stringable;
use Yiisoft\Access\AccessCheckerInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Yii3 AccessCheckerInterface adapter bridging CurrentUser::can() to Ammonly CBAC PermissionGuard.
 *
 * Supports prefixed permission descriptors (`view:Contacts`, `action:export`, `tool:import`,
 * `field:email`, `record:edit`) as well as explicit `type` and `subject` parameters.
 *
 * @package App\Core\Access\Application\Service
 */
final readonly class YiiCapabilityAccessChecker implements AccessCheckerInterface
{
    /**
     * Supported capability type prefixes in permission strings.
     */
    private const array SUPPORTED_TYPES = [
        'view',
        'module',
        'tool',
        'field',
        'action',
        'record',
    ];

    /**
     * @param PermissionGuard               $permissionGuard Central CBAC permission evaluator.
     * @param PermissionContextFactory|null $contextFactory  Optional factory to hydrate context from request/session.
     * @param SessionInterface|null         $session         Optional session to resolve active user data.
     */
    public function __construct(
        private PermissionGuard $permissionGuard,
        private ?PermissionContextFactory $contextFactory = null,
        private ?SessionInterface $session = null,
    ) {
    }

    /**
     * Checks whether the given user has the specified capability permission.
     *
     * @param int|string|Stringable|null $userId         Unique user identifier (null for guest).
     * @param string                     $permissionName Permission descriptor (e.g. "view:Leads", "action:delete").
     * @param array<string, mixed>       $parameters     Contextual parameters (`context`, `request`, `module`, etc.).
     * @return bool True if access is granted by PermissionGuard, false otherwise (fail-close).
     */
    public function userHasPermission(
        int|string|Stringable|null $userId,
        string $permissionName,
        array $parameters = []
    ): bool {
        $normalizedUserId = $this->normalizeUserId($userId);
        $trimmedPermission = trim($permissionName);

        if ($normalizedUserId <= 0 || $trimmedPermission === '') {
            return false;
        }

        [$type, $target] = $this->parsePermissionDescriptor($trimmedPermission, $parameters);
        $context = $target !== '' ? $this->resolvePermissionContext($normalizedUserId, $parameters) : null;
        if ($context === null) {
            return false;
        }

        $subject = $this->resolveSubject($type, $parameters);

        return $this->permissionGuard->can($context, $type, $target, $subject);
    }

    /**
     * Normalizes a user ID from int, string, or Stringable into a positive integer (0 if invalid/guest).
     *
     * @param int|string|Stringable|null $userId Raw user ID.
     * @return int Normalized integer user ID.
     */
    private function normalizeUserId(int|string|Stringable|null $userId): int
    {
        if (is_int($userId)) {
            return max(0, $userId);
        }

        $raw = $userId !== null ? (string) $userId : '';

        return ($raw !== '' && ctype_digit($raw)) ? (int) $raw : 0;
    }

    /**
     * Parses a permission name and parameter bag into a CBAC `[type, target]` pair.
     *
     * @param string               $permissionName Trimmed permission name.
     * @param array<string, mixed> $parameters     Optional parameters.
     * @return array{0: string, 1: string}
     */
    private function parsePermissionDescriptor(string $permissionName, array $parameters): array
    {
        $explicitType = isset($parameters['type']) && is_string($parameters['type'])
            ? strtolower(trim($parameters['type']))
            : null;

        if (str_contains($permissionName, ':')) {
            [$prefix, $rest] = explode(':', $permissionName, 2);
            $normalizedPrefix = strtolower(trim($prefix));
            if (in_array($normalizedPrefix, self::SUPPORTED_TYPES, true)) {
                return [
                    $normalizedPrefix === 'module' ? 'view' : $normalizedPrefix,
                    trim($rest),
                ];
            }
        }

        $resolvedType = 'action';
        if ($explicitType !== null && in_array($explicitType, self::SUPPORTED_TYPES, true)) {
            $resolvedType = $explicitType === 'module' ? 'view' : $explicitType;
        }

        $target = isset($parameters['target']) && (is_string($parameters['target']) || is_int($parameters['target']))
            ? trim((string) $parameters['target'])
            : $permissionName;

        return [$resolvedType, $target];
    }

    /**
     * Resolves or constructs a PermissionContext for the given user ID and parameter bag.
     *
     * Fails closed (returns null) when an explicit PermissionContext belongs to a different actor.
     *
     * @param int                  $userId     Normalized positive user ID.
     * @param array<string, mixed> $parameters Optional parameters.
     * @return PermissionContext|null
     */
    private function resolvePermissionContext(int $userId, array $parameters): ?PermissionContext
    {
        if (isset($parameters['context']) && $parameters['context'] instanceof PermissionContext) {
            return $parameters['context']->actorUserId === $userId
                ? $parameters['context']
                : null;
        }

        $module = isset($parameters['module']) && $parameters['module'] instanceof ModuleMetadata
            ? $parameters['module']
            : null;

        if (
            isset($parameters['request'])
            && $parameters['request'] instanceof ServerRequestInterface
            && $this->contextFactory !== null
        ) {
            $requestContext = $this->contextFactory->createFromRequest($parameters['request'], $module);
            if ($requestContext->actorUserId === $userId) {
                return $requestContext;
            }
        }

        $sessionUser = $this->resolveSessionUserArray($userId, $parameters);
        $ipAddress = isset($parameters['ip']) && is_string($parameters['ip']) && $parameters['ip'] !== ''
            ? $parameters['ip']
            : '127.0.0.1';
        $ownerScoped = $module !== null && $module->hasOwnerScope();

        return PermissionContext::fromSession($sessionUser, $ipAddress, $ownerScoped);
    }

    /**
     * Resolves session user payload matching the target user ID.
     *
     * @param int                  $userId     Target user ID.
     * @param array<string, mixed> $parameters Optional parameters.
     * @return array<string, mixed>
     */
    private function resolveSessionUserArray(int $userId, array $parameters): array
    {
        if (isset($parameters['session_user']) && is_array($parameters['session_user'])) {
            $customUser = $parameters['session_user'];
            $customUser['id'] = $userId;
            return $customUser;
        }

        if ($this->session !== null && $this->session->has('user')) {
            $activeUser = $this->session->get('user');
            if (is_array($activeUser) && (int) ($activeUser['id'] ?? 0) === $userId) {
                return $activeUser;
            }
        }

        return ['id' => $userId];
    }

    /**
     * Resolves the optional subject argument for PermissionGuard::can().
     *
     * @param string               $type       Resolved capability type.
     * @param array<string, mixed> $parameters Parameter bag.
     * @return mixed
     */
    private function resolveSubject(string $type, array $parameters): mixed
    {
        if (array_key_exists('subject', $parameters)) {
            $subject = $parameters['subject'];
            return $subject instanceof ModuleMetadata ? $subject->name : $subject;
        }

        if (
            $type === 'record'
            && isset($parameters['record'])
            && (is_array($parameters['record']) || is_object($parameters['record']))
        ) {
            return $parameters['record'];
        }

        return $this->extractModuleName($parameters['module'] ?? null);
    }

    private function extractModuleName(mixed $module): ?string
    {
        if ($module instanceof ModuleMetadata) {
            return $module->name;
        }

        return is_string($module) ? $module : null;
    }
}
