<?php

namespace App\Extensions\Mail\Jobs;

use App\Extensions\Mail\Services\MailSyncService;
use App\Models\MailAccount;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Walks a whole server mailbox. A first-time import of a large mailbox takes
 * minutes, which no browser request survives, so the "load everything" action
 * and the console command dispatch this job instead of syncing inline.
 */
class SyncMailAccount implements ShouldQueue
{
    use Queueable;

    /** One slow server must not hold a worker forever. */
    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(
        public int $accountId,
        public bool $full = true,
    ) {
    }

    public function handle(MailSyncService $sync): void
    {
        $account = MailAccount::find($this->accountId);

        if ($account === null) {
            return;
        }

        try {
            $sync->sync($account, $this->full);
        } catch (Throwable $e) {
            // The error stays visible on the mail settings screen instead of
            // only in the failed-jobs table.
            $account->forceFill(['last_sync_error' => $e->getMessage()])->save();

            throw $e;
        }
    }
}
