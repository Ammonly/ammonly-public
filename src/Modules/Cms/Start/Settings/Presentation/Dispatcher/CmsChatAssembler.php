<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Modules\Cms\Ecommerce\Inquiries\Application\Service\CmsProductChatService;
use App\Modules\Cms\Ecommerce\Inquiries\Infrastructure\Repository\SqlCmsProductChatRepository;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerRegistrationMailerService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsGuestCustomerProvisioner;
use App\Modules\Cms\Ecommerce\Customer\Domain\Repository\CmsCustomerRepositoryInterface;
use PDO;

/**
 * Assembles the Tier 4 Shop inquiry/chat service with guest provisioning and transactional outbox relaying.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Dispatcher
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
            repository: new SqlCmsProductChatRepository($pdo),
            guestProvisioner: $provisioner,
            outboxService: $outbox,
            residencyPolicy: new TierResidencyPolicy($pdo)
        );
    }
}
