<?php

namespace App\Console\Commands;

use App\Services\Installer\InstallationState;
use Illuminate\Console\Command;
use Throwable;

/**
 * One-shot installation of an already running stack: migrations, seeders, the
 * administrator account and the installation lock.
 *
 * This is the CLI counterpart of the web wizard. Both end up in the same place:
 * {@see InstallationState} owns the lock file, so the wizard and the installer
 * cannot disagree about whether the product is installed.
 *
 * Order matters: the seeders create roles, statuses and issue types; the site
 * administrator is created next; BoardSeeder then builds the demo board for that
 * administrator (it skips silently while no admin exists).
 */
class SetupCommand extends Command
{
    protected $signature = 'app:setup
        {--admin-email= : E-mail администратора (если не указан — аккаунт не создаётся)}
        {--admin-password= : Пароль администратора}
        {--admin-password-stdin : Прочитать пароль администратора из STDIN}
        {--admin-name= : Имя администратора}
        {--skip-seed : Не запускать DatabaseSeeder}
        {--force : Выполнить установку даже если лок уже стоит}
        {--dry-run : Показать план без изменений}';

    protected $description = 'Полная установка приложения: миграции, сиды, администратор, лок';

    public function handle(InstallationState $state): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $adminEmail = trim((string) $this->option('admin-email'));
        $steps = $this->plan($adminEmail);

        $this->info('План установки:');

        foreach ($steps as $step) {
            $this->line('  - ' . $step);
        }

        if ($dryRun) {
            $this->info('Dry run: изменения не применяются.');

            return self::SUCCESS;
        }

        if ($state->isInstalled() && ! $this->option('force')) {
            $this->info('Приложение уже установлено (' . $state->lockPath() . ').');
            $this->line('Повторная установка не требуется; используйте --force, чтобы пересоздать администратора и лок.');

            return self::SUCCESS;
        }

        try {
            $this->call('migrate', ['--force' => true]);

            if (! $this->option('skip-seed')) {
                $this->call('db:seed', ['--class' => 'Database\\Seeders\\DatabaseSeeder', '--force' => true]);
            }

            if ($adminEmail !== '') {
                $arguments = [
                    '--email' => $adminEmail,
                    '--name' => (string) ($this->option('admin-name') ?: 'Администратор'),
                ];

                if ($this->option('admin-password') !== null) {
                    $arguments['--password'] = (string) $this->option('admin-password');
                }

                if ($this->option('admin-password-stdin')) {
                    $arguments['--password-stdin'] = true;
                }

                $status = $this->call('app:create-admin', $arguments);

                if ($status !== self::SUCCESS) {
                    $this->error('Не удалось создать администратора; установка остановлена.');

                    return self::FAILURE;
                }

                // The demo board needs an administrator, so it is seeded again
                // after the account exists (updateOrCreate makes it idempotent).
                $this->call('db:seed', ['--class' => 'Database\\Seeders\\BoardSeeder', '--force' => true]);
            } else {
                $this->warn('Администратор не создан: не передан --admin-email.');
            }

            $state->lock();
        } catch (Throwable $e) {
            $this->error('Установка не завершена: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Установка завершена. Лок: ' . $state->lockPath());

        if ($adminEmail !== '' && $this->option('admin-password') !== null) {
            // The password came from a flag/env, i.e. it may sit in shell history:
            // rotating it is the operator's call, so only point at it.
            $this->line('Пароль администратора передан аргументом — при необходимости смените его в профиле.');
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function plan(string $adminEmail): array
    {
        $steps = ['migrate --force'];

        if (! $this->option('skip-seed')) {
            $steps[] = 'db:seed (роли, статусы, типы задач)';
        }

        if ($adminEmail !== '') {
            $steps[] = "app:create-admin {$adminEmail}";
            $steps[] = 'db:seed BoardSeeder (демо-доска)';
        } else {
            $steps[] = 'администратор не создаётся (--admin-email не задан)';
        }

        $steps[] = 'запись лока установки';

        return $steps;
    }
}
