<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Modules\Shop\Chat\Application\Service\ShopProductChatService;
use App\Modules\Shop\Chat\Infrastructure\Repository\SqlShopProductChatRepository;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerRegistrationMailerService;
use App\Modules\Shop\Customer\Application\Service\ShopGuestCustomerProvisioner;
use App\Modules\Shop\Customer\Domain\Repository\ShopCustomerRepositoryInterface;
use PDO;

/**
 * Assembles the Tier 4 Shop inquiry/chat service with guest provisioning and transactional outbox relaying.
 *
 * @package App\Modules\Shop\Presentation\Dispatcher
 */
final readonly class ShopChatAssembler
{
    public static function createChatService(
        PDO $pdo,
        ShopCustomerRepositoryInterface $customerRepository,
        ?ShopCustomerRegistrationMailerService $registrationMailer = null
    ): ShopProductChatService {
        $provisioner = new ShopGuestCustomerProvisioner($customerRepository, $registrationMailer);
        $outbox = new ShopSyncOutboxService(new SqlShopSyncOutboxRepository($pdo), $pdo);

        return new ShopProductChatService(
            pdo: $pdo,
            repository: new SqlShopProductChatRepository($pdo),
            guestProvisioner: $provisioner,
            outboxService: $outbox,
            residencyPolicy: new TierResidencyPolicy($pdo)
        );
    }
}
