<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Sieve;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailAuthException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Sieve\ManageSieveSocketClient;
use Closure;
use Exception;

/**
 * Application Service orchestrating ManageSieve (RFC 5804) script loading and synchronization.
 */
final readonly class WebmailManageSieveSynchronizer
{
    private WebmailSieveScriptBuilder $builder;

    /**
     * @param Closure(UserMailbox, MailServer): ManageSieveSocketClient|null $clientFactory
     */
    public function __construct(
        private ?EncryptionServiceInterface $encryption = null,
        private ?WebmailOAuth2TokenService $oauthTokenService = null,
        ?WebmailSieveScriptBuilder $builder = null,
        private ?Closure $clientFactory = null,
    ) {
        $this->builder = $builder ?? new WebmailSieveScriptBuilder();
    }

    /**
     * Loads current Ammonly ManageSieve rules, vacation state, and foreign-script status.
     *
     * @return array{rules: list<array<string, mixed>>, vacation: array<string, mixed>, has_foreign_active: bool}
     */
    public function loadState(UserMailbox $mailbox, ?MailServer $server): array
    {
        $empty = $this->builder->parseScript('') + ['has_foreign_active' => false];
        $canConnect = $this->encryption !== null || $this->clientFactory !== null;
        if ($server === null || !$server->sieveEnabled || !$canConnect) {
            return $empty;
        }
        try {
            $client = $this->openClient($mailbox, $server);
            try {
                $foreign = $this->hasForeignActiveScript($client);
                $raw = $client->getScript(WebmailSieveScriptBuilder::SCRIPT_NAME);
                return $this->builder->parseScript($raw) + ['has_foreign_active' => $foreign];
            } finally {
                $client->disconnect();
            }
        } catch (Exception) {
            return $empty;
        }
    }

    /**
     * Validates, compiles, and uploads ManageSieve filter rules and out-of-office auto-reply.
     *
     * @param array<string, mixed> $body
     * @return array{ok: bool, status: int, type: string, message: string}
     */
    public function synchronize(
        UserMailbox $mailbox,
        MailServer $server,
        array $body,
        bool $skipIdleForeignConflict = false,
    ): array {
        $vacation = $this->extractPostedVacation($body);
        if (!empty($vacation['enabled']) && SieveVacationBlockCompiler::hasInvalidDateRange($vacation)) {
            return [
                'ok'      => false,
                'status'  => 422,
                'type'    => 'warning',
                'message' => 'The absence end date must be later than or equal to the start date.',
            ];
        }

        $rules = $this->extractPostedRules($body);
        $hasActiveContent = $rules !== [] || !empty($vacation['enabled']);
        $client = $this->openClient($mailbox, $server);
        try {
            $supported = $client->getSupportedSieveExtensions();
            if ($this->lacksDateExtensionForScheduledVacation($vacation, $supported)) {
                $result = [
                    'ok'      => false,
                    'status'  => 422,
                    'type'    => 'warning',
                    'message' => 'This mail server does not support scheduled Sieve vacation dates (RFC 5260).',
                ];
            } elseif (empty($body['force_overwrite_sieve']) && $this->hasForeignActiveScript($client)) {
                $result = $this->resolveForeignScriptConflict($skipIdleForeignConflict, $hasActiveContent);
            } else {
                $script = $this->builder->buildScript($rules, $vacation, $mailbox->email, $supported);
                $client->putAndActivateScript(WebmailSieveScriptBuilder::SCRIPT_NAME, $script, $hasActiveContent);
                $result = [
                    'ok'      => true,
                    'status'  => 200,
                    'type'    => 'success',
                    'message' => 'ManageSieve filters and vacation auto-reply synchronized.',
                ];
            }

            return $result;
        } finally {
            $client->disconnect();
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return list<array<string, mixed>>
     */
    public function extractPostedRules(array $body): array
    {
        $headers = (array) ($body['rule_header'] ?? []);
        $operators = (array) ($body['rule_operator'] ?? []);
        $values = (array) ($body['rule_value'] ?? []);
        $actions = (array) ($body['rule_action'] ?? []);
        $targets = (array) ($body['rule_target'] ?? []);
        $names = (array) ($body['rule_name'] ?? []);
        $rules = [];
        foreach ($values as $idx => $val) {
            if (trim((string) $val) === '') {
                continue;
            }
            $rules[] = [
                'name'     => (string) ($names[$idx] ?? ('Rule #' . ($idx + 1))),
                'header'   => (string) ($headers[$idx] ?? 'Subject'),
                'operator' => (string) ($operators[$idx] ?? 'contains'),
                'value'    => (string) $val,
                'action'   => (string) ($actions[$idx] ?? 'fileinto'),
                'target'   => (string) ($targets[$idx] ?? ''),
                'enabled'  => true,
            ];
        }

        return $rules;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function extractPostedVacation(array $body): array
    {
        return [
            'enabled'   => !empty($body['vacation_enabled']),
            'days'      => (int) ($body['vacation_days'] ?? 7),
            'subject'   => (string) ($body['vacation_subject'] ?? ''),
            'body'      => (string) ($body['vacation_body'] ?? ''),
            'body_html' => (string) ($body['vacation_body_html'] ?? ''),
            'start_at'  => trim((string) ($body['vacation_start_at'] ?? '')),
            'end_at'    => trim((string) ($body['vacation_end_at'] ?? '')),
            'timezone'  => trim((string) ($body['vacation_timezone'] ?? (date_default_timezone_get() ?: 'UTC'))),
        ];
    }

    /**
     * @param array<string, mixed> $vacation
     * @param list<string>         $supported
     */
    private function lacksDateExtensionForScheduledVacation(array $vacation, array $supported): bool
    {
        if (empty($vacation['enabled']) || ($vacation['start_at'] === '' && $vacation['end_at'] === '')) {
            return false;
        }
        if ($supported === []) {
            return false;
        }

        return !in_array('date', $supported, true) || !in_array('relational', $supported, true);
    }

    /** @return array{ok: bool, status: int, type: string, message: string} */
    private function resolveForeignScriptConflict(bool $skipIdleForeignConflict, bool $hasActiveContent): array
    {
        if ($skipIdleForeignConflict && !$hasActiveContent) {
            return ['ok' => true, 'status' => 200, 'type' => 'success', 'message' => ''];
        }

        return [
            'ok'      => false,
            'status'  => 409,
            'type'    => 'warning',
            'message' => 'An external Sieve script is active on this server. Confirm overwrite to proceed.',
        ];
    }

    private function hasForeignActiveScript(ManageSieveSocketClient $client): bool
    {
        $foreign = false;
        try {
            $active = $client->listScripts()['active'];
            if ($active !== null && $active !== '') {
                $foreign = $active !== WebmailSieveScriptBuilder::SCRIPT_NAME
                    || !$this->builder->isAmmonlyManagedScript($client->getScript($active));
            }
        } catch (Exception $e) {
            error_log('[WebmailManageSieveSynchronizer] LISTSCRIPTS probe notice: ' . $e->getMessage());
        }

        return $foreign;
    }

    private function openClient(UserMailbox $mailbox, MailServer $server): ManageSieveSocketClient
    {
        if ($this->clientFactory !== null) {
            return ($this->clientFactory)($mailbox, $server);
        }
        if ($this->encryption === null) {
            throw new WebmailAuthException('Encryption service unavailable for ManageSieve.');
        }
        $host = $server->sieveHost ?? $server->imapHost;
        $enc = $this->resolveSieveEncryption($server);

        $client = new ManageSieveSocketClient();
        $client->connect($host, $server->sievePort, $enc, $server->allowSelfSigned, $server->requireTls);

        if ($mailbox->isOAuth2()) {
            $tokenSvc = $this->oauthTokenService ?? new WebmailOAuth2TokenService($this->encryption);
            $client->authenticateOAuth2($mailbox->username, $tokenSvc->resolveAccessToken($mailbox, $server));
        } else {
            $prefix = (new TierPrefixResolver())->resolvePrefix();
            $pass = MailboxSecretCipher::decrypt($this->encryption, $mailbox->password, $prefix, $mailbox->id);
            $client->authenticatePlain($mailbox->username, $pass);
        }

        return $client;
    }

    private function resolveSieveEncryption(MailServer $server): string
    {
        $sieveEnc = strtolower(trim($server->sieveEncryption));
        if (in_array($sieveEnc, ['ssl', 'starttls', 'tls', 'none'], true)) {
            return $sieveEnc;
        }

        return strtolower($server->imapEncryption) === 'none' ? 'none' : 'starttls';
    }
}
