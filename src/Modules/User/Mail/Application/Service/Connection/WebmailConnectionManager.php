<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Connection;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService;
use App\Modules\Mail\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Mail\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Mail\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Mail\Domain\Exception\WebmailAuthException;
use App\Modules\Mail\Domain\Model\UserMailbox;
use App\Modules\Mail\Domain\Repository\MailRepositoryInterface;

/**
 * Concrete connection manager for resolving, decrypting and authenticating mail protocol drivers.
 */
final readonly class WebmailConnectionManager implements WebmailConnectionManagerInterface
{
    public function __construct(
        private MailRepositoryInterface $mailRepo,
        private EncryptionServiceInterface $encryption,
        private MailProtocolDriverRegistryInterface $driverRegistry,
        private ?WebmailOAuth2TokenService $oauthTokenService = null,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function connectDriver(UserMailbox $mailbox): MailProtocolDriverInterface
    {
        $server = $this->mailRepo->findMailServerById($mailbox->mailServerId);
        $driver = $this->driverRegistry->getDriver($mailbox->protocolType);

        if ($mailbox->isOAuth2()) {
            $tokenSvc = $this->oauthTokenService ?? new WebmailOAuth2TokenService($this->encryption);
            $secret = $tokenSvc->resolveAccessToken($mailbox, $server);
        } else {
            try {
                $prefix = (new TierPrefixResolver())->resolvePrefix();
                $secret = MailboxSecretCipher::decrypt($this->encryption, $mailbox->password, $prefix, $mailbox->id);
            } catch (EncryptionException $e) {
                throw new WebmailAuthException(
                    'Mailbox credentials could not be decrypted. Please re-enter password in settings.',
                    previous: $e
                );
            }
        }

        $activeMailbox = $mailbox->withDecryptedPassword($secret);
        $driver->connect($activeMailbox, $server);

        return $driver;
    }
}
