<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Twig\Attribute\AsTwigFunction;

/**
 * Twig Extension for accessing Instance Context in UI layouts and headers.
 *
 * @package App\Core\Instance\Presentation\Twig
 */
final class TwigInstanceContextExtension extends AbstractAttributeTwigExtension
{
    public function __construct(
        private readonly InstanceContextManagerInterface $contextManager
    ) {
    }

    #[AsTwigFunction('active_instance')]
    public function getActiveInstance(): ?UserInstance
    {
        return $this->contextManager->getActiveInstance();
    }

    #[AsTwigFunction('active_instance_id')]
    public function getActiveInstanceId(): int
    {
        return $this->contextManager->getActiveInstanceId() ?? 0;
    }

    /**
     * @return list<UserInstance>
     */
    #[AsTwigFunction('all_active_instances')]
    public function getAllActiveInstances(): array
    {
        return $this->contextManager->getAllActiveInstances();
    }

    #[AsTwigFunction('is_remote_instance')]
    public function isRemoteInstance(): bool
    {
        return $this->contextManager->isRemote();
    }
}
