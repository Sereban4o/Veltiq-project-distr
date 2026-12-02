<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * Creates or updates an administrator account without the web wizard.
 *
 * The installer script calls this after `migrate`/`db:seed`, so the account is
 * created by the same code path as the wizard ({@see \App\Http\Controllers\InstallController::finish()}):
 * same fields, same password hashing, same "admin" role lookup. Repeated runs
 * update the password instead of creating duplicates, which keeps install.sh
 * idempotent.
 *
 * The password is read from --password, --password-stdin or an interactive
 * hidden prompt, and is never echoed, logged or written to a file.
 */
class CreateAdminCommand extends Command
{
    protected $signature = 'app:create-admin
        {--email= : Administrator e-mail (required)}
        {--password= : Password (prefer --password-stdin in scripts)}
        {--password-stdin : Read the password from STDIN}
        {--name= : Display name, defaults to "Администратор"}
        {--role=admin : Role name to assign}';

    protected $description = 'Создать или обновить администратора (идемпотентно)';

    public function handle(): int
    {
        $email = trim((string) $this->option('email'));

        if ($email === '') {
            $this->error('Не указан --email.');

            return self::FAILURE;
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Некорректный e-mail: ' . $email);

            return self::FAILURE;
        }

        $password = $this->resolvePassword();

        if ($password === null) {
            return self::FAILURE;
        }

        if (mb_strlen($password) < 8) {
            $this->error('Пароль должен быть не короче 8 символов.');

            return self::FAILURE;
        }

        $roleName = (string) ($this->option('role') ?: 'admin');
        $role = Role::query()->where('name', $roleName)->first();

        if ($role === null) {
            $available = Role::query()->orderBy('name')->pluck('name')->implode(', ');
            $this->error("Роль «{$roleName}» не найдена. Доступны: {$available}");

            return self::FAILURE;
        }

        $name = trim((string) ($this->option('name') ?: 'Администратор'));

        $user = User::query()->updateOrCreate(
            ['email' => $email],
            [
                'first_name' => $name,
                'last_name' => '',
                'password' => Hash::make($password),
                'status' => 'active',
                'role_id' => $role->id,
                'email_verified_at' => now(),
            ],
        );

        $this->info(sprintf(
            '%s: %s (роль %s)',
            $user->wasRecentlyCreated ? 'Администратор создан' : 'Администратор обновлён',
            $email,
            $roleName,
        ));

        return self::SUCCESS;
    }

    /** Password from the option, STDIN, or an interactive hidden prompt. */
    private function resolvePassword(): ?string
    {
        $password = (string) $this->option('password');

        if ($password !== '') {
            return $password;
        }

        if ($this->option('password-stdin')) {
            $input = stream_get_contents(STDIN);
            $password = is_string($input) ? rtrim($input, "\r\n") : '';

            if ($password === '') {
                $this->error('STDIN пуст: пароль не передан.');

                return null;
            }

            return $password;
        }

        // Interactive terminal: ask without echoing. In a non-interactive run
        // (CI, install.sh without a TTY) this throws, so callers must pass one of
        // the options above.
        $password = (string) $this->secret('Пароль администратора');

        if ($password === '') {
            $this->error('Пароль не введён. Используйте --password или --password-stdin.');

            return null;
        }

        return $password;
    }
}
