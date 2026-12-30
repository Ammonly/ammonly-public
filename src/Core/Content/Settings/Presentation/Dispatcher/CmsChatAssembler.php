<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Portal\Inquiries\Application\Service\CmsProductChatService;
use App\Core\Portal\Inquiries\Infrastructure\Repository\SqlTierProductChatRepository;
use App\Core\Portal\Account\Application\Service\CmsCustomerRegistrationMailerService;
use App\Core\Portal\Account\Application\Service\CmsGuestCustomerProvisioner;
use App\Core\Portal\Account\Domain\Repository\CmsCustomerRepositoryInterface;
use PDO;

/**
 * Assembles the Tier 4 Shop inquiry/chat service with guest provisioning and transactional outbox relaying.
 *
 * @package App\Core\Content\Settings\Presentation\Dispatcher
 */
final readonly class CmsChatAssembler
{
    public static function createChatService(
        PDO $pdo,
        CmsCustomerRepositoryInterface $customerRepository,
        ?CmsCustomerRegistrationMailerService $registrationMailer = null
    ): CmsProductChatService {
        $provisioner = new CmsGuestCustomerProvisioner($customerRepository, $registrationMailer);
        $outbox = new CmsSyncOutboxService(null, $pdo);

        return new CmsProductChatService(
            pdo: $pdo,
            repository: new SqlTierProductChatRepository($pdo),
            guestProvisioner: $provisioner,
            outboxService: $outbox,
            residencyPolicy: new TierResidencyPolicy($pdo)
        );
    }
}
