<?php

namespace App\Extensions\Mail;

use App\Extensions\ExtensionServiceProvider;
use App\Extensions\Mail\Console\SyncMailCommand;
use App\Services\Extensions\ExtensionRegistry;
use Illuminate\Support\Facades\Schedule;

/**
 * Mail module: IMAP/POP3/SMTP integration, folders, rules, contacts, signatures,
 * templates, messages, drafts, threads and attachments. Data models stay in
 * App\Models because CRM and notifications reference them.
 */
class MailModuleProvider extends ExtensionServiceProvider
{
    public function register(): void
    {
        $this->commands([SyncMailCommand::class]);
    }

    public function boot(): void
    {
        parent::boot();

        if (! $this->app->runningInConsole()) {
            return;
        }

        // Background sync: new mail and server-side deletions are picked up
        // without the user pressing "sync". The module owns its schedule
        // (docs/11-extensions.md) and stays quiet while it is switched off.
        Schedule::command('mail:sync')
            ->everyTenMinutes()
            ->withoutOverlapping(15)
            ->when(fn () => $this->app->make(ExtensionRegistry::class)->isEnabled('mail'));
    }
}
