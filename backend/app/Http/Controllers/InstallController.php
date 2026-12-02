<?php

namespace App\Http\Controllers;

use App\Services\Installer\DatabaseProbe;
use App\Services\Installer\EnvOverrides;
use App\Services\Installer\EnvWriter;
use App\Services\Installer\InstallationState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\View\View;
use Throwable;

/**
 * Web installer (CMS-style): choose the database server, database and site
 * administrator, then migrate + seed and lock the installer.
 *
 * Available only while `storage/app/installed.lock` is absent.
 */
class InstallController extends Controller
{
    public function __construct(
        private readonly InstallationState $state,
        private readonly EnvWriter $env,
        private readonly DatabaseProbe $probe,
    ) {
    }

    public function show(): View|RedirectResponse
    {
        if ($this->state->isInstalled()) {
            return redirect('/');
        }

        return view('install.requirements', [
            'requirements' => $this->requirements(),
            'drivers' => $this->probe->supportedDrivers(),
        ]);
    }

    public function databaseForm(): View|RedirectResponse
    {
        if ($this->state->isInstalled()) {
            return redirect('/');
        }

        // Effective values: install-time overrides win over the container env.
        $overrides = EnvOverrides::parse();
        $effective = static fn (string $key, string $default = ''): string => (string) ($overrides[$key] ?? env($key, $default));

        return view('install.database', [
            'drivers' => $this->probe->supportedDrivers(),
            // In a Docker install compose injects DB_* through env_file, and
            // Dotenv never overrides real environment variables — the wizard
            // therefore writes storage/app/install.env, which wins instead.
            'managedByEnvironment' => $this->databaseManagedByEnvironment(),
            'current' => [
                'driver' => (string) config('database.default', 'pgsql'),
                'host' => (string) ($this->env->read('DB_HOST') ?? $effective('DB_HOST', '127.0.0.1')),
                'port' => (string) ($this->env->read('DB_PORT') ?? $effective('DB_PORT')),
                'database' => (string) ($this->env->read('DB_DATABASE') ?? $effective('DB_DATABASE')),
                'username' => (string) ($this->env->read('DB_USERNAME') ?? $effective('DB_USERNAME')),
            ],
        ]);
    }

    public function database(Request $request): RedirectResponse
    {
        if ($this->state->isInstalled()) {
            return redirect('/');
        }

        $data = $request->validate([
            'driver' => ['required', 'in:pgsql,mysql,sqlite'],
            'host' => ['nullable', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'between:1,65535'],
            'database' => ['required', 'string', 'max:255'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'create_database' => ['nullable', 'boolean'],
            'app_url' => ['nullable', 'url', 'max:255'],
        ]);

        $config = [
            'driver' => $data['driver'],
            'host' => $data['host'] ?? '127.0.0.1',
            'port' => $data['port'] ?? ($data['driver'] === 'pgsql' ? 5432 : 3306),
            'database' => $data['database'],
            'username' => $data['username'] ?? '',
            'password' => $data['password'] ?? '',
        ];

        try {
            if (($data['create_database'] ?? false) === true || ($data['create_database'] ?? '') === '1') {
                $this->probe->createDatabase($config);
            }

            $this->probe->assertConnectable($config);
        } catch (Throwable $e) {
            return back()->withErrors(['database' => $e->getMessage()])->withInput();
        }

        $appUrl = $data['app_url'] ?? $request->getSchemeAndHttpHost();

        $values = [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_KEY' => $this->ensureAppKey(),
            'APP_URL' => rtrim($appUrl, '/'),
            'DB_CONNECTION' => $config['driver'],
            'DB_HOST' => $config['driver'] === 'sqlite' ? '' : (string) $config['host'],
            'DB_PORT' => $config['driver'] === 'sqlite' ? '' : (string) $config['port'],
            'DB_DATABASE' => (string) $config['database'],
            'DB_USERNAME' => $config['driver'] === 'sqlite' ? '' : (string) $config['username'],
            'DB_PASSWORD' => $config['driver'] === 'sqlite' ? '' : (string) $config['password'],
            // Bare-metal install: work without Redis; switch to Redis in production.
            'SESSION_DRIVER' => 'file',
            'CACHE_STORE' => 'file',
            'QUEUE_CONNECTION' => 'sync',
        ];

        try {
            if ($this->databaseManagedByEnvironment()) {
                // Docker: env_file already owns the environment, so the wizard's
                // values go to install.env, which is applied before the config is
                // loaded and therefore wins (see EnvOverrides).
                EnvOverrides::write($values);
            } else {
                $this->env->write($values);
            }
        } catch (Throwable $e) {
            return back()->withErrors(['database' => $e->getMessage()])->withInput();
        }

        // The next request (admin step → migrations) must boot from the fresh
        // values, so a previously cached configuration has to go.
        Artisan::call('config:clear');

        return redirect()->route('install.admin');
    }

    public function adminForm(): View|RedirectResponse
    {
        if ($this->state->isInstalled()) {
            return redirect('/');
        }

        // The wizard writes the connection into `.env` (bare metal) or into the
        // install-time overrides (Docker); both make the admin step reachable.
        if (! $this->databaseConfigured()) {
            return redirect()->route('install.database')->withErrors([
                'database' => 'сначала укажите параметры базы данных',
            ]);
        }

        return view('install.admin');
    }

    public function finish(Request $request): RedirectResponse
    {
        if ($this->state->isInstalled()) {
            return redirect('/');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        try {
            // One code path with the CLI installer: app:setup owns migrations,
            // seeders, the administrator account, the demo board and the lock.
            $status = Artisan::call('app:setup', [
                '--admin-email' => $data['email'],
                '--admin-name' => $data['name'],
                '--admin-password' => $data['password'],
                '--force' => true,
            ]);

            if ($status !== 0) {
                throw new \RuntimeException(trim(Artisan::output()) ?: 'app:setup завершился с ошибкой');
            }
        } catch (Throwable $e) {
            return back()->withErrors([
                'install' => 'Установка не завершена: ' . $e->getMessage(),
            ])->withInput();
        }

        return redirect('/admin/login')->with('status', 'Установка завершена. Войдите под созданным администратором.');
    }

    /** Public status for the SPA and monitoring (no database access). */
    public function status(): JsonResponse
    {
        $requirements = $this->requirements();

        return response()->json([
            'installed' => $this->state->isInstalled(),
            'requirements_ok' => ! in_array(false, array_column($requirements, 'ok'), true),
            'drivers' => array_keys($this->probe->supportedDrivers()),
        ]);
    }

    /** @return array<int, array{label: string, ok: bool, hint: string}> */
    private function requirements(): array
    {
        $envWritable = is_writable(base_path())
            || (is_file(base_path('.env')) && is_writable(base_path('.env')));

        return [
            ['label' => 'PHP 8.3+', 'ok' => version_compare(PHP_VERSION, '8.3.0', '>='), 'hint' => 'текущая версия: ' . PHP_VERSION],
            ['label' => 'mbstring', 'ok' => extension_loaded('mbstring'), 'hint' => 'кодировки и строки'],
            ['label' => 'openssl', 'ok' => extension_loaded('openssl'), 'hint' => 'шифрование и HTTPS'],
            ['label' => 'fileinfo', 'ok' => extension_loaded('fileinfo'), 'hint' => 'типы файлов'],
            ['label' => 'PDO + драйвер БД', 'ok' => $this->probe->supportedDrivers() !== [], 'hint' => 'pdo_pgsql, pdo_mysql или pdo_sqlite'],
            ['label' => 'storage/ записываемый', 'ok' => is_writable(storage_path()), 'hint' => 'кэш, логи, сессии'],
            ['label' => 'bootstrap/cache/ записываемый', 'ok' => is_writable(base_path('bootstrap/cache')), 'hint' => 'кэш конфигурации'],
            ['label' => '.env записываемый', 'ok' => $envWritable, 'hint' => 'инсталлятор сохраняет настройки'],
        ];
    }

    /**
     * True when the connection comes from the container environment (compose
     * `env_file`) rather than from the `.env` the wizard writes. Set by compose;
     * see config/install.php and docs/16-install-automation.md (stage 5).
     */
    private function databaseManagedByEnvironment(): bool
    {
        return (bool) config('install.database_from_env', false);
    }

    /** A connection is configured when `.env`, the overrides or the container own it. */
    private function databaseConfigured(): bool
    {
        if ($this->databaseManagedByEnvironment() || EnvOverrides::exists()) {
            return true;
        }

        return $this->env->read('DB_CONNECTION') !== null || $this->env->read('DB_DATABASE') !== null;
    }

    private function ensureAppKey(): string
    {
        $existing = (string) ($this->env->read('APP_KEY') ?? config('app.key', ''));

        if ($existing !== '') {
            return $existing;
        }

        return 'base64:' . base64_encode(random_bytes(32));
    }
}
