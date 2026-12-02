#!/bin/sh
# Veltiq / Tasksbase installer: prepares configuration, starts the stack and
# creates the administrator.
#
#   ./install.sh --domain tasks.company.ru --admin-email admin@company.ru
#
# Idempotent: existing secrets are never regenerated, migrations apply only what
# is missing, the administrator is updated by e-mail. Safe to re-run after a
# failure. Works with POSIX sh; needs docker (or --install-docker as root),
# sha256sum, sed, openssl.
set -eu

# ─── defaults ────────────────────────────────────────────────────────────────
VERSION_FILE="VERSION"
COMPOSE_FILE="docker-compose.prod.yml"
ENFORCE_FILE="docker-compose.enforce.yml"
ENV_PROJECT=".env"
ENV_APP="backend/.env.production"
COMPOSE_PROJECT="${COMPOSE_PROJECT_NAME:-tasksbase}"

DOMAIN=""
ADMIN_EMAIL=""
ADMIN_PASSWORD=""
ADMIN_NAME="Администратор"
INSTALL_DOCKER=0
USE_ENFORCE=1
NON_INTERACTIVE=0
DRY_RUN=0
OVERLAYS=""
COMMAND="install"

log()  { printf '%s\n' "$*"; }
ok()   { printf '✔ %s\n' "$*"; }
warn() { printf '! %s\n' "$*" >&2; }
die()  { printf '✖ %s\n' "$*" >&2; exit 1; }

usage() {
  cat <<'USAGE'
Использование: ./install.sh [флаги]

  --domain <host>            публичный адрес (APP_URL, CORS, Sanctum)
  --admin-email <email>      создать/обновить администратора
  --admin-password <pass>    пароль администратора (лучше через ADMIN_PASSWORD)
  --admin-name <name>        имя администратора
  --compose <name>           подключить оверлей: onlyoffice|ollama|searxng|storage-smb|storage-nfs
                             (можно указывать несколько раз)
  --install-docker           установить Docker Engine + compose plugin (нужен root)
  --no-enforce               не подключать docker-compose.enforce.yml
  --non-interactive          не задавать вопросов, падать при нехватке данных
  --dry-run                  показать план, ничего не менять
  --logs | --status | --down эксплуатационные подкоманды
  -h, --help                 эта справка

Переменные окружения: ADMIN_PASSWORD, ADMIN_EMAIL, DOMAIN.
USAGE
}

# ─── arguments ───────────────────────────────────────────────────────────────
while [ $# -gt 0 ]; do
  case "$1" in
    --domain) DOMAIN="${2:?--domain требует значение}"; shift 2 ;;
    --admin-email) ADMIN_EMAIL="${2:?--admin-email требует значение}"; shift 2 ;;
    --admin-password) ADMIN_PASSWORD="${2:?--admin-password требует значение}"; shift 2 ;;
    --admin-name) ADMIN_NAME="${2:?--admin-name требует значение}"; shift 2 ;;
    --compose) OVERLAYS="$OVERLAYS ${2:?--compose требует значение}"; shift 2 ;;
    --install-docker) INSTALL_DOCKER=1; shift ;;
    --no-enforce) USE_ENFORCE=0; shift ;;
    --non-interactive) NON_INTERACTIVE=1; shift ;;
    --dry-run) DRY_RUN=1; shift ;;
    --logs) COMMAND="logs"; shift ;;
    --status) COMMAND="status"; shift ;;
    --down) COMMAND="down"; shift ;;
    -h|--help) usage; exit 0 ;;
    *) die "неизвестный флаг: $1 (см. --help)" ;;
  esac
done

ADMIN_EMAIL="${ADMIN_EMAIL:-$(printenv ADMIN_EMAIL 2>/dev/null || true)}"
ADMIN_PASSWORD="${ADMIN_PASSWORD:-$(printenv ADMIN_PASSWORD 2>/dev/null || true)}"
DOMAIN="${DOMAIN:-$(printenv DOMAIN 2>/dev/null || true)}"

# ─── helpers ─────────────────────────────────────────────────────────────────
random_hex() {
  bytes="${1:-24}"

  if command -v openssl >/dev/null 2>&1; then
    openssl rand -hex "$bytes"
  elif command -v od >/dev/null 2>&1; then
    od -An -tx1 -N "$bytes" /dev/urandom | tr -d ' \n'
  else
    die "нет ни openssl, ни od для генерации секретов"
  fi
}

random_app_key() {
  # base64 of 32 random bytes, prefixed the way Laravel expects it.
  if command -v openssl >/dev/null 2>&1; then
    printf 'base64:%s' "$(openssl rand -base64 32 | tr -d '\n')"
  elif command -v base64 >/dev/null 2>&1; then
    printf 'base64:%s' "$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
  else
    die "нет ни openssl, ни base64 для генерации APP_KEY"
  fi
}

random_uuid() {
  if [ -r /proc/sys/kernel/random/uuid ]; then
    cat /proc/sys/kernel/random/uuid
  else
    openssl rand -hex 16 | sed -E 's/(.{8})(.{4})(.{4})(.{4})(.{12})/\1-\2-\3-\4-\5/'
  fi
}

compose_files() {
  files="-f $COMPOSE_FILE"
  [ "$USE_ENFORCE" = "1" ] && [ -f "$ENFORCE_FILE" ] && files="$files -f $ENFORCE_FILE"

  for overlay in $OVERLAYS; do
    case "$overlay" in
      onlyoffice) f="docker-compose.onlyoffice.yml" ;;
      ollama) f="docker-compose.ollama.yml" ;;
      searxng) f="docker-compose.searxng.yml" ;;
      storage-smb) f="docker-compose.storage-smb.yml" ;;
      storage-nfs) f="docker-compose.storage-nfs.yml" ;;
      *) die "неизвестный оверлей: $overlay" ;;
    esac
    [ -f "$f" ] || die "оверлей не найден в бандле: $f"
    files="$files -f $f"
  done

  printf '%s' "$files"
}

dc() {
  # compose_files returns several ``-f file`` pairs on purpose (word splitting).
  # shellcheck disable=SC2046
  docker compose --env-file "$ENV_APP" $(compose_files) "$@"
}

# read KEY from an env file, empty when absent
env_get() {
  [ -f "$1" ] || return 0
  sed -n "s/^$2=//p" "$1" | head -1
}

# set KEY=VALUE in an env file, replacing the line or appending it
env_set() {
  file="$1"; key="$2"; value="$3"

  if [ -f "$file" ] && grep -q "^${key}=" "$file"; then
    # Rewrite via a temp file and rename: atomic, keeps permissions sensible.
    tmp="${file}.tmp.$$"
    KEY="$key" VALUE="$value" awk '
      BEGIN { key = ENVIRON["KEY"]; value = ENVIRON["VALUE"] }
      $0 ~ "^" key "=" { print key "=" value; next }
      { print }
    ' "$file" > "$tmp"
    mv "$tmp" "$file"
  else
    printf '%s=%s\n' "$key" "$value" >> "$file"
  fi
}

# Generate a secret only when the current value is empty or a CHANGE_ME_* stub.
ensure_secret() {
  file="$1"; key="$2"; generator="$3"
  current="$(env_get "$file" "$key")"

  case "$current" in
    ""|CHANGE_ME*)
      value="$($generator)"
      env_set "$file" "$key" "$value"
      ok "сгенерирован секрет: $key"
      ;;
    *)
      log "  секрет уже задан: $key"
      ;;
  esac
}

# ─── operational subcommands ─────────────────────────────────────────────────
case "$COMMAND" in
  logs)   dc logs -f --tail=200; exit 0 ;;
  status) dc ps; exit 0 ;;
  down)   dc down; exit 0 ;;
esac

# ─── 1. preflight ────────────────────────────────────────────────────────────
log "== Проверка окружения =="

[ -f "$COMPOSE_FILE" ] || die "запустите из корня бандла: $COMPOSE_FILE не найден"
[ -f "$ENV_APP.example" ] || [ -f "$ENV_APP" ] || die "нет $ENV_APP.example — бандл неполный"

if [ "$(uname -s)" != "Linux" ]; then
  warn "скрипт рассчитан на Linux; текущая ОС: $(uname -s)"
fi

if ! command -v docker >/dev/null 2>&1; then
  if [ "$INSTALL_DOCKER" = "1" ] && [ "$DRY_RUN" = "0" ]; then
    [ "$(id -u)" = "0" ] || die "для --install-docker нужен root"
    log "Docker не найден: устанавливаю (get.docker.com)"
    curl -fsSL https://get.docker.com | sh
    systemctl enable --now docker || true
  else
    die "docker не установлен. Запустите с --install-docker (нужен root) или установите Docker вручную"
  fi
fi

if ! docker compose version >/dev/null 2>&1; then
  die "нет docker compose plugin (v2). Установите docker-compose-plugin"
fi

compose_version="$(docker compose version --short 2>/dev/null || echo 0)"
case "$compose_version" in
  2.1[0-6]*|1.*|0) warn "Compose $compose_version: флаг --wait может не поддерживаться; используется fallback" ;;
esac

port_busy() {
  # POSIX sh has no /dev/tcp; use ss when present, else nc, else skip the check.
  if command -v ss >/dev/null 2>&1; then
    ss -ltn 2>/dev/null | awk '{print $4}' | grep -qE "[:.]$1\$"
  elif command -v nc >/dev/null 2>&1; then
    nc -z 127.0.0.1 "$1" >/dev/null 2>&1
  else
    return 1
  fi
}

if port_busy 80; then
  if dc ps --status running --services 2>/dev/null | grep -q '^nginx$'; then
    log "  порт 80 занят нашим nginx — продолжаю (повторная установка)"
  else
    die "порт 80 занят другим процессом. Освободите его или остановите конфликтующий сервис"
  fi
fi

ok "preflight пройден"

# ─── 2. bundle integrity ─────────────────────────────────────────────────────
log "== Проверка целостности бандла =="

if [ -f SHA256SUMS.txt ] && [ "$DRY_RUN" = "0" ]; then
  if sha256sum -c SHA256SUMS.txt --quiet 2>/dev/null; then
    ok "контрольные суммы совпадают"
  else
    warn "часть файлов не совпала с SHA256SUMS.txt — бандл изменён после сборки"
    [ "$NON_INTERACTIVE" = "1" ] && die "целостность нарушена (--non-interactive)"
  fi
elif [ -f SHA256SUMS.txt ]; then
  log "  (dry-run) проверка SHA256SUMS.txt пропущена"
else
  warn "SHA256SUMS.txt отсутствует — проверка целостности невозможна"
fi

if [ -f "$VERSION_FILE" ]; then
  ok "версия бандла: $(cat "$VERSION_FILE")"
fi

# ─── 3. interactive questions ────────────────────────────────────────────────
if [ "$NON_INTERACTIVE" = "0" ] && [ "$DRY_RUN" = "0" ]; then
  if [ -z "$DOMAIN" ]; then
    printf 'Домен или IP (Enter — оставить как есть): '
    read -r answer || true
    [ -n "${answer:-}" ] && DOMAIN="$answer"
  fi

  if [ -z "$ADMIN_EMAIL" ]; then
    printf 'E-mail администратора (Enter — не создавать): '
    read -r answer || true
    [ -n "${answer:-}" ] && ADMIN_EMAIL="$answer"
  fi

  if [ -n "$ADMIN_EMAIL" ] && [ -z "$ADMIN_PASSWORD" ]; then
    printf 'Пароль администратора (мин. 8 символов): '
    stty -echo 2>/dev/null || true
    read -r ADMIN_PASSWORD || true
    stty echo 2>/dev/null || true
    printf '\n'
  fi
fi

[ -n "$ADMIN_EMAIL" ] && [ -z "$ADMIN_PASSWORD" ] && [ "$NON_INTERACTIVE" = "1" ] \
  && die "передан --admin-email без пароля: используйте ADMIN_PASSWORD или --non-interactive с паролем"

if [ -n "$ADMIN_PASSWORD" ] && [ "${#ADMIN_PASSWORD}" -lt 8 ]; then
  die "пароль администратора короче 8 символов"
fi

# ─── 4. configuration ────────────────────────────────────────────────────────
log "== Конфигурация =="

if [ ! -f "$ENV_APP" ]; then
  if [ "$DRY_RUN" = "1" ]; then
    log "  (dry-run) будет создан $ENV_APP из .example"
  else
    cp "$ENV_APP.example" "$ENV_APP"
  fi
fi

if [ ! -f "$ENV_PROJECT" ] && [ -f .env.example ]; then
  if [ "$DRY_RUN" = "1" ]; then
    log "  (dry-run) будет создан $ENV_PROJECT из .env.example"
  else
    cp .env.example "$ENV_PROJECT"
  fi
fi

if [ "$DRY_RUN" = "0" ]; then
  ensure_secret "$ENV_APP" "APP_KEY" "random_app_key"

  # PostgreSQL password: the app and the server must agree.
  pg_password="$(env_get "$ENV_APP" POSTGRES_PASSWORD)"
  case "$pg_password" in
    ""|CHANGE_ME*) pg_password="$(random_hex 24)" ;;
  esac
  env_set "$ENV_APP" POSTGRES_PASSWORD "$pg_password"
  env_set "$ENV_APP" DB_PASSWORD "$pg_password"
  ok "пароль PostgreSQL задан (значение не печатается)"

  ensure_secret "$ENV_APP" "REVERB_APP_SECRET" "random_hex"
  ensure_secret "$ENV_APP" "MEILI_MASTER_KEY" "random_hex"
  ensure_secret "$ENV_APP" "CORE_TOKEN" "random_hex"
  ensure_secret "$ENV_APP" "ONLYOFFICE_JWT_SECRET" "random_hex"

  # Stable installation id: keeps the licence fingerprint from drifting even if
  # the hostname ever changes.
  if [ -z "$(env_get "$ENV_APP" CORE_INSTALL_ID)" ]; then
    env_set "$ENV_APP" CORE_INSTALL_ID "$(random_uuid)"
    ok "сгенерирован CORE_INSTALL_ID"
  fi

  # Reverb key is baked into the SPA at packaging time; keep them in sync.
  reverb_key="$(env_get "$ENV_APP" REVERB_APP_KEY)"
  [ -n "$reverb_key" ] && env_set "$ENV_PROJECT" REVERB_APP_KEY "$reverb_key"
  env_set "$ENV_PROJECT" COMPOSE_PROJECT_NAME "$COMPOSE_PROJECT"

  # Compose interpolates a few secrets from the project .env as well.
  onlyoffice_secret="$(env_get "$ENV_APP" ONLYOFFICE_JWT_SECRET)"
  [ -n "$onlyoffice_secret" ] && env_set "$ENV_PROJECT" ONLYOFFICE_JWT_SECRET "$onlyoffice_secret"

  if [ -n "$DOMAIN" ]; then
    case "$DOMAIN" in
      http://*|https://*) app_url="$DOMAIN" ;;
      *) app_url="https://$DOMAIN" ;;
    esac
    host="${app_url#*://}"; host="${host%%/*}"

    env_set "$ENV_APP" APP_URL "$app_url"
    env_set "$ENV_APP" SANCTUM_STATEFUL_DOMAINS "$host"
    env_set "$ENV_APP" CORS_ALLOWED_ORIGINS "$app_url"
    env_set "$ENV_APP" SESSION_DOMAIN "$host"
    ok "домен: $app_url"
  fi

  if [ -f "$VERSION_FILE" ]; then
    env_set "$ENV_PROJECT" APP_RELEASE "v$(cat "$VERSION_FILE")"
  fi

  chmod 640 "$ENV_APP" 2>/dev/null || true
  chmod 640 "$ENV_PROJECT" 2>/dev/null || true
fi

if [ "$DRY_RUN" = "0" ] && grep -q 'CHANGE_ME_' "$ENV_APP" "$ENV_PROJECT" 2>/dev/null; then
  warn "в конфигах остались значения CHANGE_ME_ (проверьте: grep -n CHANGE_ME_ $ENV_APP $ENV_PROJECT)"
else
  ok "секреты на месте, заглушек CHANGE_ME_ не осталось"
fi

# ─── 5. start the stack ──────────────────────────────────────────────────────
log "== Запуск стека =="

if [ "$DRY_RUN" = "1" ]; then
  log "  (dry-run) docker compose $(compose_files) up -d --wait"
  log "  (dry-run) docker compose exec app php artisan app:setup ..."
  ok "dry-run завершён, изменений нет"
  exit 0
fi

if dc up -d --wait; then
  ok "контейнеры запущены и прошли healthcheck"
else
  warn "--wait недоступен или сервис не стал healthy; пробую без ожидания"
  dc up -d
  sleep 10
fi

# ─── 6. application setup ────────────────────────────────────────────────────
log "== Установка приложения =="

# Seeders are idempotent, so they run on every install: the first run creates
# roles/statuses, later runs change nothing. BoardSeeder needs the admin, so
# app:setup seeds it again after the account exists.
if [ -n "$ADMIN_EMAIL" ] && [ -n "$ADMIN_PASSWORD" ]; then
  printf '%s' "$ADMIN_PASSWORD" \
    | dc exec -T app php artisan app:setup \
        --admin-email "$ADMIN_EMAIL" --admin-name "$ADMIN_NAME" --admin-password-stdin
elif [ -n "$ADMIN_EMAIL" ]; then
  dc exec -T app php artisan app:setup --admin-email "$ADMIN_EMAIL" --admin-name "$ADMIN_NAME"
else
  dc exec -T app php artisan app:setup
fi

dc exec -T app php artisan optimize >/dev/null 2>&1 || warn "optimize не выполнен (не критично)"

# ─── 7. summary ──────────────────────────────────────────────────────────────
log "== Итог =="

base_url="${app_url:-$(env_get "$ENV_APP" APP_URL)}"
base_url="${base_url:-http://localhost}"

# shellcheck disable=SC2046
health="$(docker compose --env-file "$ENV_APP" $(compose_files) exec -T nginx wget -qO- http://127.0.0.1/up 2>/dev/null || true)"
case "$health" in
  *"Application up"*) ok "GET /up → 200" ;;
  "") warn "не удалось проверить /up из контейнера nginx" ;;
  *) warn "ответ /up неожиданный: $(printf '%s' "$health" | head -c 120)" ;;
esac

printf '\n'
ok "Стек запущен:  $base_url"
[ -n "$ADMIN_EMAIL" ] && ok "Админ:         $base_url/admin/login ($ADMIN_EMAIL)"
ok "Логи:          ./install.sh --logs"
ok "Статус:        ./install.sh --status"
printf '\nУстановка завершена.\n'
