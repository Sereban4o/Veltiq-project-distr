<?php

namespace App\Extensions\Mail\Console;

use App\Extensions\Mail\Services\MailSyncService;
use App\Models\MailAccount;
use App\Services\Extensions\ExtensionRegistry;
use Illuminate\Console\Command;
use Throwable;

/**
 * Pulls new mail for every configured mailbox. Runs from the scheduler (see the
 * module provider) so the mailbox is fresh even when nobody presses "sync".
 */
class SyncMailCommand extends Command
{
    protected $signature = 'mail:sync
        {--account= : Sync a single mailbox by id}
        {--full : Walk the whole server mailbox instead of the newest messages}';

    protected $description = 'Синхронизирует входящую почту всех настроенных ящиков';

    public function handle(MailSyncService $sync, ExtensionRegistry $registry): int
    {
        if (! $registry->isEnabled('mail')) {
            $this->info('Модуль mail выключен: синхронизация пропущена');

            return self::SUCCESS;
        }

        $accounts = $this->accounts();

        if ($accounts->isEmpty()) {
            $this->info('Нет настроенных ящиков');

            return self::SUCCESS;
        }

        $full = (bool) $this->option('full');
        $stored = 0;
        $removed = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($accounts as $account) {
            try {
                $result = $sync->sync($account, $full);
                $stored += $result['stored'];
                $removed += $result['removed'];
                $skipped += $result['failed'];

                $this->line(sprintf(
                    '  %s: загружено %d, удалено на сервере %d, пропущено %d',
                    $account->email,
                    $result['stored'],
                    $result['removed'],
                    $result['failed'],
                ));
            } catch (Throwable $e) {
                // One broken mailbox must not stop the others. The error stays
                // visible in the mail settings and is cleared by the next success.
                $failed++;
                $account->forceFill(['last_sync_error' => $e->getMessage()])->save();

                $this->warn(sprintf('  %s: ошибка — %s', $account->email, $e->getMessage()));
            }
        }

        $this->info(sprintf(
            'Синхронизация завершена: писем %d, удалено %d, пропущено %d, ошибок %d',
            $stored,
            $removed,
            $skipped,
            $failed,
        ));

        return $failed > 0 && $stored === 0 && $removed === 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Active mailboxes that actually have an incoming server configured.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, MailAccount>
     */
    private function accounts()
    {
        $query = MailAccount::query()
            ->where('is_active', true)
            ->orderBy('id');

        $id = (int) $this->option('account');
        if ($id > 0) {
            $query->whereKey($id);
        }

        return $query->get()->filter(
            static fn (MailAccount $account): bool => ! empty($account->incomingHost()),
        )->values();
    }
}
