# ================================================
# Dev Environment Makefile
# ================================================

-include .env

SHELL := bash
DC    := docker compose

.DEFAULT_GOAL := help

# ------------------------------------------------
# Help
# ------------------------------------------------

.PHONY: help
help: ## Show this help
	@awk 'BEGIN {FS = ":.*##"}; /^[a-zA-Z0-9_-]+:.*##/ {printf "\033[36m%-18s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)

# ------------------------------------------------
# Lifecycle
# ------------------------------------------------

.PHONY: up down restart ps logs build

up: ## Start base services (traefik, db, adminer, web)
	$(DC) up -d

down: ## Stop and remove all services
	$(DC) down

restart: ## Restart all running services
	$(DC) restart

ps: ## Show running containers
	$(DC) ps

logs: ## Tail logs from all services
	$(DC) logs -f --tail=50

build: ## Build the web image
	$(DC) build web

# ------------------------------------------------
# Profiles
# ------------------------------------------------

.PHONY: dev observability testing monitoring full

dev: ## Start base + dev profile (mailhog)
	$(DC) --profile dev up -d

observability: ## Start base + observability (ES, Kibana, APM, Filebeat, Grafana)
	$(DC) --profile observability up -d

testing: ## Start base + testing (selenium, chromeheadless)
	$(DC) --profile testing up -d

monitoring: ## Start base + monitoring (portainer, netdata)
	$(DC) --profile monitoring up -d

full: ## Start all profiles
	$(DC) --profile dev --profile observability --profile testing --profile monitoring --profile caching --profile messaging --profile tools up -d

# ------------------------------------------------
# PHP / Web
# ------------------------------------------------

.PHONY: shell xon xoff mysql vhosts

shell: ## Open a bash shell in the web container
	$(DC) exec web bash

xon: ## Enable Xdebug
	$(DC) exec web xdebug-on
	@echo "Xdebug enabled"

xoff: ## Disable Xdebug
	$(DC) exec web xdebug-off
	@echo "Xdebug disabled"

mysql: ## Open a MySQL client shell in the web container
	$(DC) exec web mysql -h$${MARIADB_HOST:-db} -u$${MARIADB_USER:-root} -p$${MARIADB_PASSWORD:-rootpass}

vhosts: ## List Apache vhosts
	@$(DC) exec -u root web apachectl -t -D DUMP_VHOSTS 2>/dev/null \
		| awk '/namevhost/ {print $$4}' | sort | awk '{print "$${SCHEME:-http}://"$$1}'

# ------------------------------------------------
# Projects
# ------------------------------------------------

.PHONY: clone laravel

clone: ## Clone & bootstrap a project
	@bash ./scripts/project/clone-project.sh

laravel: ## Create a new Laravel 12 project
	@bash ./scripts/project/create-laravel12.sh

# ------------------------------------------------
# Database
# ------------------------------------------------

.PHONY: save-db restore-db

save-db: ## Snapshot the database volume
	@bash ./scripts/db/savedb.sh

restore-db: ## Restore a database snapshot
	@bash ./scripts/db/restoredb.sh

# ------------------------------------------------
# Destruction
# ------------------------------------------------

.PHONY: destroy destroy-hard clean

destroy: ## Remove all containers, networks, and volumes
	$(DC) down -v --remove-orphans

destroy-hard: ## Full wipe (containers + volumes + images)
	$(DC) down -v --remove-orphans
	docker image prune -a -f

clean: ## Docker system prune (remove unused data)
	docker system prune -af
	docker volume prune -f
