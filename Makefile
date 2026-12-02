# watchdog — lightweight monitoring tool
#
# Usage:
#   make help          — list all targets
#   make stage-update  — rebuild image + restart stage (the normal deploy command)
#   make live-update   — rebuild image + restart live without downtime
#   make local-up      — start local dev containers (compose.yml, with code mount)

SHELL := /bin/bash

# If compose.override.yml exists locally, merge it into every compose invocation.
# This file is gitignored — use it to add host-specific volume mounts (e.g. for
# FileAgeCheck paths) without touching tracked files or breaking updates.
OVERRIDE_FILE  := $(wildcard compose.override.yml)
OVERRIDE_FLAG  := $(if $(OVERRIDE_FILE),-f compose.override.yml,)

# docker_exec opt-in (issue #135). By default the Docker socket proxy is read-only and the
# docker_exec check is off. Set DOCKER_EXEC=1 to merge the overlay that lets the proxy forward the
# exec endpoints (arbitrary command execution in the target container): make live-up DOCKER_EXEC=1
# Only targets that recreate docker-proxy (*-up, *-restart) apply it; the *-update targets use
# --no-deps and leave the proxy untouched. Pass the flag on every up/restart, or (stage/live only;
# the local targets do not merge compose.override.yml) persist it in compose.override.yml
# (see docs/docker-best-practices.md).
DOCKER_EXEC_FLAG := $(if $(filter 1 true yes on,$(DOCKER_EXEC)),-f compose.docker-exec.yml,)

DC       := docker compose -f compose.stage.yml $(DOCKER_EXEC_FLAG) $(OVERRIDE_FLAG)
DC_LIVE  := docker compose -f compose.live.yml $(DOCKER_EXEC_FLAG) $(OVERRIDE_FLAG)
DC_LOCAL := docker compose -f compose.yml $(DOCKER_EXEC_FLAG)

EXEC_APP  := $(DC) exec --user www-data app
EXEC_LIVE := $(DC_LIVE) exec --user www-data app

.DEFAULT_GOAL := help

.PHONY: help
help: ## Show this help
	@awk 'BEGIN {FS = ":.*##"; printf "\nUsage:\n  make \033[36m<target>\033[0m\n\nTargets:\n"} /^[a-zA-Z_-]+:.*?##/ { printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2 }' $(MAKEFILE_LIST)

## -- Setup --------------------------------------------------------------------

.PHONY: setup
setup: ## Copy *.dist/.example files for first-time install
	@[ -f templates/legal/impressum.html.twig ] || { cp templates/legal/impressum.html.twig.dist templates/legal/impressum.html.twig; echo "  created templates/legal/impressum.html.twig"; }
	@[ -f templates/legal/datenschutz.html.twig ] || { cp templates/legal/datenschutz.html.twig.dist templates/legal/datenschutz.html.twig; echo "  created templates/legal/datenschutz.html.twig"; }
	@[ -f compose.override.yml ] || { cp compose.override.yml.example compose.override.yml; echo "  created compose.override.yml (add your volume mounts here)"; }
	@echo "Setup done."

## -- Stage containers ---------------------------------------------------------

.PHONY: stage-deploy-code
stage-deploy-code: ## Sync PHP/template/config changes, recompile assets, no image rebuild
	$(DC) cp src/. app:/app/src
	$(DC) cp templates/. app:/app/templates
	$(DC) cp config/. app:/app/config
	$(DC) cp migrations/. app:/app/migrations
	$(EXEC_APP) php bin/console tailwind:build --minify
	$(EXEC_APP) php bin/console asset-map:compile
	$(DC) exec --user root app php bin/console cache:clear --no-warmup
	$(DC) exec --user root app php bin/console cache:warmup
	$(DC) exec --user root worker php bin/console cache:clear --no-warmup
	$(DC) exec --user root worker php bin/console cache:warmup
	$(DC) exec --user root scheduler php bin/console cache:clear --no-warmup
	$(DC) exec --user root scheduler php bin/console cache:warmup
	$(EXEC_APP) php bin/console doctrine:migrations:migrate --no-interaction
	$(DC) restart worker scheduler
	@echo "Stage code deployed."

.PHONY: stage-update
stage-update: ## Rebuild image + restart stage (normal deploy: git pull && make stage-update)
	$(DC) build app agent
	$(DC) up -d --no-deps app worker scheduler agent
	$(EXEC_APP) sh -c 'i=0; until php bin/console about > /dev/null 2>&1; do sleep 1; i=$$((i+1)); [ $$i -ge 60 ] && echo "App did not start" && exit 1; done'
	$(DC) exec --user root app sh -c 'touch /app/var/data.db && chown www-data:www-data /app/var/data.db'
	$(EXEC_APP) php bin/console cache:clear --no-warmup
	$(EXEC_APP) php bin/console cache:warmup
	$(DC) exec --user root worker php bin/console cache:clear --no-warmup
	$(DC) exec --user root worker php bin/console cache:warmup
	$(DC) exec --user root scheduler php bin/console cache:clear --no-warmup
	$(DC) exec --user root scheduler php bin/console cache:warmup
	$(EXEC_APP) php bin/console doctrine:migrations:migrate --no-interaction
	$(DC) restart worker scheduler agent
	@echo "Stage updated → http://localhost:8087"

.PHONY: stage-up
stage-up: ## Start stage containers (does NOT rebuild — use stage-update for deploys)
	$(DC) up -d
	$(EXEC_APP) php bin/console doctrine:migrations:migrate --no-interaction
	@echo "App     → http://localhost:8087"
	@echo "Mailpit → http://localhost:8128"

.PHONY: stage-down
stage-down: ## Stop stage containers
	$(DC) down

.PHONY: stage-restart
stage-restart: stage-down stage-up ## Restart stage containers

.PHONY: stage-logs
stage-logs: ## Tail all stage container logs
	$(DC) logs -f

.PHONY: stage-app-logs
stage-app-logs: ## Tail stage app container logs only
	$(DC) logs -f app

.PHONY: stage-shell
stage-shell: ## Open shell in stage app container
	$(EXEC_APP) sh

.PHONY: stage-checks-off
stage-checks-off: ## Disable all checks on stage (pause automated monitoring)
	$(EXEC_APP) php bin/console dbal:run-sql "UPDATE site_checks SET is_active = 0"
	@echo "All stage checks disabled."

.PHONY: stage-checks-on
stage-checks-on: ## Enable all checks on stage (resume automated monitoring)
	$(EXEC_APP) php bin/console dbal:run-sql "UPDATE site_checks SET is_active = 1"
	@echo "All stage checks enabled."

.PHONY: stage-clients-off
stage-clients-off: ## Deactivate all clients on stage
	$(EXEC_APP) php bin/console dbal:run-sql "UPDATE clients SET is_active = 0"
	@echo "All stage clients deactivated."

.PHONY: stage-clients-on
stage-clients-on: ## Activate all clients on stage
	$(EXEC_APP) php bin/console dbal:run-sql "UPDATE clients SET is_active = 1"
	@echo "All stage clients activated."

.PHONY: stage-build
stage-build: ## Rebuild stage image (no cache) — use stage-update for normal deploys
	$(DC) build --no-cache app agent

## -- Local dev (compose.yml, code mount) --------------------------------

.PHONY: local-build
local-build: ## First-time local setup: build image, start containers, run migrations
	$(DC_LOCAL) build app
	$(DC_LOCAL) up -d
	$(DC_LOCAL) exec app sh -c 'i=0; until php bin/console about > /dev/null 2>&1; do sleep 1; i=$$((i+1)); [ $$i -ge 60 ] && echo "App did not start in time" && exit 1; done'
	$(DC_LOCAL) exec app php bin/console doctrine:migrations:migrate --no-interaction
	@echo "Local dev ready → http://localhost:8087 | Mailpit → http://localhost:8128"

.PHONY: local-up
local-up: ## Start local dev containers (code mount, Mailpit)
	$(DC_LOCAL) up -d
	@echo "App     → http://localhost:8087"
	@echo "Mailpit → http://localhost:8128"

.PHONY: local-down
local-down: ## Stop local dev containers
	$(DC_LOCAL) down

.PHONY: local-restart
local-restart: local-down local-up ## Restart local dev containers

.PHONY: local-logs
local-logs: ## Tail all local dev container logs
	$(DC_LOCAL) logs -f

.PHONY: local-shell
local-shell: ## Open shell in local app container
	$(DC_LOCAL) exec app sh

## -- Live containers ----------------------------------------------------------

.PHONY: live-up
live-up: ## Start live containers (does NOT rebuild — use live-update for deploys)
	$(DC_LIVE) up -d
	$(EXEC_LIVE) php bin/console doctrine:migrations:migrate --no-interaction
	@echo "Live app → http://127.0.0.1:8086"

.PHONY: live-down
live-down: ## Stop live containers
	$(DC_LIVE) down

.PHONY: live-deploy-code
live-deploy-code: ## Sync PHP/template/config changes, recompile assets, no image rebuild
	$(DC_LIVE) cp src/. app:/app/src
	$(DC_LIVE) cp templates/. app:/app/templates
	$(DC_LIVE) cp config/. app:/app/config
	$(DC_LIVE) cp migrations/. app:/app/migrations
	$(EXEC_LIVE) php bin/console tailwind:build --minify
	$(DC_LIVE) exec --user root app chown -R www-data:www-data /app/var/cache
	$(EXEC_LIVE) php bin/console asset-map:compile
	$(DC_LIVE) exec --user root app php bin/console cache:clear --no-warmup
	$(DC_LIVE) exec --user root app php bin/console cache:warmup
	$(EXEC_LIVE) php bin/console doctrine:migrations:migrate --no-interaction
	$(DC_LIVE) exec --user root worker php bin/console cache:clear --no-warmup
	$(DC_LIVE) exec --user root worker php bin/console cache:warmup
	$(DC_LIVE) exec --user root scheduler php bin/console cache:clear --no-warmup
	$(DC_LIVE) exec --user root scheduler php bin/console cache:warmup
	$(DC_LIVE) restart worker scheduler
	@echo "Live code deployed."

.PHONY: live-update
live-update: ## Rebuild + redeploy live without downtime, then migrate
	$(DC_LIVE) build app agent
	$(DC_LIVE) up -d --no-deps app
	$(EXEC_LIVE) sh -c 'i=0; until php bin/console about > /dev/null 2>&1; do sleep 1; i=$$((i+1)); [ $$i -ge 60 ] && echo "App did not start" && exit 1; done'
	$(DC_LIVE) exec --user root app chown -R www-data:www-data /app/var/cache
	$(EXEC_LIVE) php bin/console cache:clear --no-warmup
	$(EXEC_LIVE) php bin/console cache:warmup
	$(EXEC_LIVE) php bin/console doctrine:migrations:migrate --no-interaction
	$(DC_LIVE) up -d --no-deps worker scheduler agent
	$(DC_LIVE) exec --user root worker sh -c 'i=0; until php bin/console about > /dev/null 2>&1; do sleep 1; i=$$((i+1)); [ $$i -ge 60 ] && echo "Worker did not start" && exit 1; done'
	$(DC_LIVE) exec --user root scheduler sh -c 'i=0; until php bin/console about > /dev/null 2>&1; do sleep 1; i=$$((i+1)); [ $$i -ge 60 ] && echo "Scheduler did not start" && exit 1; done'
	$(DC_LIVE) exec --user root worker php bin/console cache:clear --no-warmup
	$(DC_LIVE) exec --user root worker php bin/console cache:warmup
	$(DC_LIVE) exec --user root scheduler php bin/console cache:clear --no-warmup
	$(DC_LIVE) exec --user root scheduler php bin/console cache:warmup
	@echo "Live updated."

.PHONY: live-restart
live-restart: live-down live-up ## Restart live containers

.PHONY: live-build
live-build: ## Rebuild live image (no cache) — use live-update for normal deploys
	$(DC_LIVE) build --no-cache app agent

.PHONY: live-logs
live-logs: ## Tail live container logs
	$(DC_LIVE) logs -f

.PHONY: live-shell
live-shell: ## Open shell in live app container
	$(EXEC_LIVE) sh

.PHONY: live-checks-off
live-checks-off: ## Disable all checks on live (pause automated monitoring)
	$(EXEC_LIVE) php bin/console dbal:run-sql "UPDATE site_checks SET is_active = 0"
	@echo "All live checks disabled."

.PHONY: live-checks-on
live-checks-on: ## Enable all checks on live (resume automated monitoring)
	$(EXEC_LIVE) php bin/console dbal:run-sql "UPDATE site_checks SET is_active = 1"
	@echo "All live checks enabled."

.PHONY: live-clients-off
live-clients-off: ## Deactivate all clients on live
	$(EXEC_LIVE) php bin/console dbal:run-sql "UPDATE clients SET is_active = 0"
	@echo "All live clients deactivated."

.PHONY: live-clients-on
live-clients-on: ## Activate all clients on live
	$(EXEC_LIVE) php bin/console dbal:run-sql "UPDATE clients SET is_active = 1"
	@echo "All live clients activated."

## -- Symfony ------------------------------------------------------------------

.PHONY: migrate
migrate: ## Run Doctrine migrations (stage)
	$(EXEC_APP) php bin/console doctrine:migrations:migrate --no-interaction

.PHONY: cc
cc: ## Clear Symfony cache (stage)
	$(EXEC_APP) php bin/console cache:clear

## -- Ownership migration (epic #127 / issue #133) -----------------------------
# One-time fix for installations created before worker/scheduler ran as the non-root
# user (1001:82). Make the persistent /app/var volume writable for the www-data group
# (GID 82) so the shared SQLite DB, cache and log stay writable. Run before (or with)
# the first deploy that carries the non-root change. Idempotent — safe to re-run.

.PHONY: stage-fix-var-perms
stage-fix-var-perms: ## Fix /app/var ownership on the stage volume for non-root consumers (issue #133)
	$(DC) run --rm --no-deps --user 0:0 app sh -c 'chown -R 82:82 /app/var && chmod -R g+rwX /app/var && find /app/var -type d -exec chmod g+s {} +'

.PHONY: live-fix-var-perms
live-fix-var-perms: ## Fix /app/var ownership on the live volume for non-root consumers (issue #133)
	$(DC_LIVE) run --rm --no-deps --user 0:0 app sh -c 'chown -R 82:82 /app/var && chmod -R g+rwX /app/var && find /app/var -type d -exec chmod g+s {} +'

## -- Code quality -------------------------------------------------------------

.PHONY: lint
lint: ## Run container + twig lint
	$(EXEC_APP) php bin/console lint:container
	$(EXEC_APP) php bin/console lint:twig templates/ --env=prod
	$(EXEC_APP) composer validate --no-check-publish

.PHONY: stan
stan: ## Run PHPStan (level 9)
	$(EXEC_APP) vendor/bin/phpstan analyse --no-progress --memory-limit=512M

.PHONY: cs
cs: ## Check code style (dry-run)
	$(EXEC_APP) vendor/bin/php-cs-fixer fix --dry-run --diff

.PHONY: fix
fix: ## Fix code style
	$(EXEC_APP) vendor/bin/php-cs-fixer fix

.PHONY: test
test: ## Run PHPUnit
	$(EXEC_APP) php bin/phpunit

.PHONY: smoke
smoke: ## Run all smoke tests
	$(EXEC_APP) php bin/console lint:container
	$(EXEC_APP) php bin/console lint:twig templates/ --env=prod
	$(EXEC_APP) php bin/console doctrine:schema:validate --skip-sync
	$(EXEC_APP) composer validate --no-check-publish
