<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Application\Service\RuntimeMemoryCleaner;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Inbound DAV Pull Delta-Sync Worker CRON Task.
 *
 * Isolates per-account errors without aborting remaining accounts, caps retained error strings,
 * and reclaims static/heap memory after every synchronized account.
 */
final readonly class PullDavSyncTask extends AbstractDavTask
{
    private const int MAX_RETAINED_ERRORS = 200;

    /** {@inheritdoc} */
    public function run(): string
    {
        $tier = AppTier::tryFromPrefix($this->tablePrefix);
        if ($tier !== null && !$tier->hasCapability('dav')) {
            return 'DAV pull sync skipped: Module is only active for the CRM tier.';
        }

        $pdo = $this->resolvePdo();
        $calendarSync = $this->resolveCalendarSync($pdo);
        $contactSync = $this->resolveContactSync($pdo);
        $accountResolver = $this->resolveAccountResolver($pdo);

        $accounts = $accountResolver->listActiveAccounts();
        if ($accounts === []) {
            return 'DAV pull sync: No active users with DAV accounts configured.';
        }

        $accountCount = count($accounts);
        $calCreated = 0;
        $calUpdated = 0;
        $conCreated = 0;
        $conUpdated = 0;
        $errorCount = 0;
        $errors = [];

        foreach ($accounts as $account) {
            $calRes = $calendarSync->pullUserCalendar($account);
            $calCreated += $calRes->createdCount;
            $calUpdated += $calRes->updatedCount;
            if ($calRes->errors !== []) {
                $errorCount += count($calRes->errors);
                $this->appendBoundedErrors($errors, $calRes->errors);
            }
            unset($calRes);

            $conRes = $contactSync->pullUserContacts($account);
            $conCreated += $conRes->createdCount;
            $conUpdated += $conRes->updatedCount;
            if ($conRes->errors !== []) {
                $errorCount += count($conRes->errors);
                $this->appendBoundedErrors($errors, $conRes->errors);
            }
            unset($conRes);

            RuntimeMemoryCleaner::collectAndReset(true);
        }
        if ($errors !== []) {
            error_log('[PullDavSyncTask] DAV pull errors: ' . implode(' | ', $errors));
        }
        unset($accounts, $errors);

        return sprintf(
            'DAV pull sync completed for %d accounts. Calendar: (+%d, ~%d), Contacts: (+%d, ~%d). Errors: %d.',
            $accountCount,
            $calCreated,
            $calUpdated,
            $conCreated,
            $conUpdated,
            $errorCount
        );
    }

    /**
     * @param list<string> $target
     * @param list<string> $incoming
     */
    private function appendBoundedErrors(array &$target, array $incoming): void
    {
        foreach ($incoming as $err) {
            if (count($target) >= self::MAX_RETAINED_ERRORS) {
                return;
            }
            $target[] = $err;
        }
    }
}
