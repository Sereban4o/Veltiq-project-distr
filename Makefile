# Veltiq / Tasksbase — операционная обвязка.
#
# Держит длинные «docker compose -f …» в одном месте, чтобы в документации и в
# голове оператора был один короткий набор команд.
#
#   make install ARGS="--domain tasks.company.ru --admin-email admin@company.ru"
#   make up | down | ps | logs | migrate | horizon | backup | health
#
# Скрипт install.sh вызывается через `sh`, поэтому бит исполнения на бандле не
# важен: tar из Windows его не сохраняет.

SHELL := /bin/sh

COMPOSE_FILE      ?= docker-compose.prod.yml
ENFORCE_FILE      ?= docker-compose.enforce.yml
ENV_PROJECT       ?= .env
ENV_APP           ?= backend/.env.production
COMPOSE_PROJECT   ?= tasksbase
ARGS              ?=
TAIL              ?= 200

COMPOSE := docker compose --env-file $(ENV_APP) -f $(COMPOSE_FILE)
ifneq (,$(wildcard $(ENFORCE_FILE)))
COMPOSE := $(COMPOSE) -f $(ENFORCE_FILE)
endif

.DEFAULT_GOAL := help
.PHONY: help install up down ps logs migrate seed horizon backup health shell setup pull rebuild

help: ## Показать этот список
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) \
		| awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-12s\033[0m %s\n", $$1, $$2}'

install: ## Установка «с нуля»: ARGS="--domain … --admin-email …"
	sh ./install.sh $(ARGS)

setup: ## Только приложение: миграции, сиды, администратор, лок
	$(COMPOSE) exec -T app php artisan app:setup --admin-email "$(ADMIN_EMAIL)" $(SETUP_ARGS)

up: ## Поднять стек и дождаться healthcheck
	$(COMPOSE) up -d --wait

down: ## Остановить и удалить контейнеры (данные в томах сохраняются)
	$(COMPOSE) down

ps: ## Статус сервисов
	$(COMPOSE) ps

logs: ## Логи (SERVICE=app TAIL=200)
	$(COMPOSE) logs -f --tail=$(TAIL) $(SERVICE)

migrate: ## Применить миграции
	$(COMPOSE) exec -T app php artisan migrate --force

seed: ## Сиды продукта (идемпотентны)
	$(COMPOSE) exec -T app php artisan db:seed --force

horizon: ## Перезапустить воркеры на новом коде (после деплоя)
	$(COMPOSE) exec -T worker php artisan horizon:terminate

backup: ## Бэкап БД + storage + meilisearch через scripts/backup.sh
	sh ./scripts/backup.sh

health: ## Проверка /up и планировщика
	@curl -fsS http://localhost/up >/dev/null && echo "/up: OK" || echo "/up: FAIL"
	@$(COMPOSE) exec -T scheduler php artisan system:scheduler-health >/dev/null \
		&& echo "scheduler: OK" || echo "scheduler: FAIL"

shell: ## bash внутри контейнера app
	$(COMPOSE) exec app sh

pull: ## Подтянуть образы
	$(COMPOSE) pull

rebuild: ## Пересобрать образы из текущего кода и поднять
	$(COMPOSE) build --pull
	$(COMPOSE) up -d
