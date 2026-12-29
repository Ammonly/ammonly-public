<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Twig\Attribute\AsTwigFunction;
use Yiisoft\Session\SessionInterface;

/**
 * Twig Permission Extension.
 *
 * Exposes the 5 binary authorization questions to Twig templates:
 * - can_view(view, module)
 * - can_tool(tool)
 * - can_field(module, field, mode)
 * - can_action(action, module)
 * - can_record(record, operation)
 * - can(type, target, subject)
 *
 * Eliminates hardcoded role/superuser checks in presentation templates.
 *
 * @package App\Core\Security\Twig
 */
final class TwigPermissionExtension extends AbstractAttributeTwigExtension implements RequestMemoryResettableInterface
{
    private const string LOOPBACK_IP = '127.0.0.1';
    private ?PermissionContext $requestContext = null;

    /**
     * TwigPermissionExtension constructor.
     *
     * @param PermissionGuard       $guard   Central permission guard.
     * @param SessionInterface|null $session Optional session service for resolving actor context.
     */
    public function __construct(
        private PermissionGuard            $guard,
        private readonly ?SessionInterface $session = null,
    ) {
    }

    /**
     * Updates or replaces the permission guard instance dynamically.
     *
     * @param PermissionGuard $guard New permission guard instance.
     * @return void
     */
    public function setPermissionGuard(PermissionGuard $guard): void
    {
        $this->guard = $guard;
    }

    /**
     * Binds the active request PermissionContext produced by PermissionContextFactory.
     */
    public function setRequestContext(?PermissionContext $context): void
    {
        $this->requestContext = $context;
    }

    /** {@inheritdoc} */
    public function resetRequestMemory(): void
    {
        $this->requestContext = null;
    }

    /**
     * Checks if current user has access to a view.
     *
     * @param string      $view   Target view identifier.
     * @param string|null $module Optional module machine name.
     * @return bool True if view access is permitted.
     */
    #[AsTwigFunction('can_view')]
    public function canView(string $view, ?string $module = null): bool
    {
        return $this->guard->canView($this->resolveContext(), $view, $module);
    }

    /**
     * Checks if current user has access to a system tool.
     *
     * @param string $tool Tool identifier.
     * @return bool True if tool access is permitted.
     */
    #[AsTwigFunction('can_tool')]
    public function canTool(string $tool): bool
    {
        return $this->guard->canTool($this->resolveContext(), $tool);
    }

    /**
     * Checks if current user has access to a field.
     *
     * @param string $module Target module machine name.
     * @param string $field  Target field machine key.
     * @param string $mode   Access mode ('read' or 'write').
     * @return bool True if field access is permitted.
     */
    #[AsTwigFunction('can_field')]
    public function canField(string $module, string $field, string $mode = 'read'): bool
    {
        return $this->guard->canField($this->resolveContext(), $module, $field, $mode);
    }

    /**
     * Checks if current user can perform an action.
     *
     * @param string      $action Action identifier.
     * @param string|null $module Optional module machine name.
     * @return bool True if action is permitted.
     */
    #[AsTwigFunction('can_action')]
    public function canAction(string $action, ?string $module = null): bool
    {
        return $this->guard->canAction($this->resolveContext(), $action, $module);
    }

    /**
     * Checks if current user can access an entity record.
     *
     * @param object|array $record    Record entity or dictionary.
     * @param string       $operation Operation ('read', 'edit', 'delete').
     * @return bool True if record access is permitted.
     */
    #[AsTwigFunction('can_record')]
    public function canRecord(object|array $record, string $operation = 'read'): bool
    {
        return $this->guard->canRecord($this->resolveContext(), $record, $operation);
    }

    /**
     * Universal capability dispatcher.
     *
     * @param string $type    Dimension ('view', 'tool', 'field', 'action', 'record').
     * @param string $target  Target name.
     * @param mixed  $subject Optional subject parameter.
     * @return bool True if permitted.
     */
    #[AsTwigFunction('can')]
    public function can(string $type, string $target, mixed $subject = null): bool
    {
        return $this->guard->can($this->resolveContext(), $type, $target, $subject);
    }

    /**
     * Resolves the current actor permission context from session.
     *
     * @return PermissionContext Current actor context or anonymous.
     */
    private function resolveContext(): PermissionContext
    {
        if ($this->requestContext !== null) {
            return $this->requestContext;
        }

        return $this->resolveOperatorSessionContext()
            ?? $this->resolveCmsCustomerSessionContext()
            ?? PermissionContext::anonymous(self::LOOPBACK_IP);
    }

    private function resolveOperatorSessionContext(): ?PermissionContext
    {
        if ($this->session === null || !$this->session->has('user')) {
            return null;
        }
        $user = $this->session->get('user');
        if (!is_array($user)) {
            return null;
        }
        $impersonator = $this->session->has('impersonator_user')
            ? $this->session->get('impersonator_user')
            : null;
        $structureIds = $this->extractActorStructureIds($user);
        $ownerScopeEnabled = array_key_exists('owner_scope_enabled', $user)
            ? (bool) $user['owner_scope_enabled']
            : $structureIds !== [];

        return PermissionContext::fromSession(
            $user,
            self::LOOPBACK_IP,
            $ownerScopeEnabled,
            null,
            $structureIds,
            is_array($impersonator) ? $impersonator : null
        );
    }

    private function resolveCmsCustomerSessionContext(): ?PermissionContext
    {
        if ($this->session === null) {
            return null;
        }
        $cust = $this->session->get('cms_customer');
        $fallbackId = (int) ($this->session->get('cms_customer_id') ?? 0);
        $custId = is_array($cust) && !empty($cust['id']) ? (int) $cust['id'] : $fallbackId;
        if ($custId <= 0) {
            return null;
        }

        $profileId = match (true) {
            is_array($cust) && !empty($cust['profile_id']) => (int) $cust['profile_id'],
            is_object($cust) && isset($cust->profileId) && (int) $cust->profileId > 0 => (int) $cust->profileId,
            default => 0,
        };
        $accessId = match (true) {
            is_array($cust) && !empty($cust['access_id']) => (int) $cust['access_id'],
            is_object($cust) && isset($cust->accessId) && (int) $cust->accessId > 0 => (int) $cust->accessId,
            default => 0,
        };
        $cmsTierId = \App\Core\Tier\Domain\Model\AppTier::cms()->tierId();

        return PermissionContext::fromSession([
            'id'           => $custId,
            'is_superuser' => false,
            'profile_id'   => $profileId,
            'access_id'    => $accessId,
            'tier_id'      => $cmsTierId,
        ], self::LOOPBACK_IP, true, null, [], null, $cmsTierId);
    }

    /**
     * @param array<string, mixed> $user
     * @return list<int>
     */
    private function extractActorStructureIds(array $user): array
    {
        $ids = [];
        if (isset($user['structure_ids']) && is_array($user['structure_ids'])) {
            foreach ($user['structure_ids'] as $rawId) {
                $id = (int) $rawId;
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }
        $primaryStructureId = (int) ($user['structure_id'] ?? 0);
        if ($primaryStructureId > 0) {
            $ids[] = $primaryStructureId;
        }

        return array_values(array_unique($ids));
    }
}
