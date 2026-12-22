<?php

namespace App\Support\Upgrade;

use App\Console\Commands\UpgradeCommand;
use App\Services\Restore\OlderBundleCorrections;

/**
 * Every data correction our releases make, in the order they run. Two things
 * read this list:
 *
 *  - `app:upgrade` ({@see UpgradeCommand}) runs all of it after the migrations,
 *    for the organizations on the installation;
 *  - a restore ({@see OlderBundleCorrections}) runs the steps its backup
 *    predates, for the organization it made. `app:upgrade` had nothing to
 *    correct in that data when it ran here, because the data wasn't here.
 *
 * **Append a new step here**, with the release that introduces it as
 * `restoreBelow`, or null and the reason a restore can do without it.
 */
final class DataSteps
{
    /**
     * @return list<DataStep>
     */
    public static function all(): array
    {
        return [
            new DataStep(
                title: 'Bank line memos',
                command: 'banking:backfill-line-memos',
                restoreBelow: '1.1.0',
                why: 'The bank register would read "Deposit" where it should read "Deposit: August rent".',
            ),
            new DataStep(
                title: 'Reconciliation stamps',
                command: 'banking:backfill-reconciliation-stamps',
                restoreBelow: '1.1.0',
                why: 'The register\'s cleared balance would count charges a completed reconciliation left out.',
            ),
            // Organizations restored before restores encrypted SINs hold them
            // unencrypted; this encrypts them in place (see EncryptedColumnRepairer).
            new DataStep(
                title: 'Encrypted columns',
                command: 'backup:repair-encrypted-columns',
                restoreBelow: null,
                why: 'A restore encrypts these columns itself, as it writes each row.',
            ),
            new DataStep(
                title: 'Reversal currency memos',
                command: 'currency:backfill-reversal-memos',
                restoreBelow: '1.4.0',
                why: 'A voided foreign document would leave its foreign units on the books, and the next Home Currency Adjustment would post a gain or loss on them.',
            ),
            // Give every organization its predefined roles and convert members
            // still on the original roles (nobody's access changes).
            new DataStep(
                title: 'Users and roles',
                command: 'access:sync-roles',
                restoreBelow: null,
                why: 'A restore gives every copy its roles before it lets anyone in.',
            ),
            // Finish the deletes earlier releases only hid (soft delete): purge
            // drafts and unused list records, restore used ones as inactive.
            new DataStep(
                title: 'Soft-deleted records',
                command: 'deletions:purge-soft-deleted',
                restoreBelow: '1.5.0',
                why: 'A document naming a customer, account or item deleted back then would not open.',
                fitsTransaction: false,
            ),
            // The account employee reimbursements are owed on used to be found by
            // its name, and payroll's by their numbers; this marks them, and adds
            // the ones an organization that needs them never got.
            new DataStep(
                title: 'System account roles',
                command: 'accounts:mark-system-roles',
                restoreBelow: '1.6.0',
                why: 'No reimbursement could be posted or paid: the backup doesn\'t say which account they are owed on. Payroll would lose its accounts when they are renumbered.',
            ),
            // Balances a manual entry, an expense or a change of customer left
            // behind before the ledger core kept them. Last, so that it sees the
            // ledger as the steps above leave it.
            new DataStep(
                title: 'Customer and vendor balances',
                command: 'contacts:recompute-balances',
                restoreBelow: null,
                why: 'A restore works these balances out again from the ledger it restored.',
            ),
        ];
    }
}
