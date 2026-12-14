# One-command local setup and day-to-day shortcuts. Only Docker is required on the host.
SAIL := ./vendor/bin/sail
.DEFAULT_GOAL := help

.PHONY: help setup up down reset test lint lint-fix stan audit ci worker schedule logs shell

help: ## List available targets
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-10s\033[0m %s\n", $$1, $$2}'

setup: ## Install, start, migrate and seed (safe to re-run: never drops data)
	@[ -f .env ] || cp .env.example .env
	@if [ ! -d vendor ]; then \
		docker run --rm -u "$$(id -u):$$(id -g)" -v "$$(pwd):/var/www/html" -w /var/www/html \
			composer:2 composer install --no-interaction --ignore-platform-reqs; \
	fi
	@if ! grep -qE '^PAYMENT_WEBHOOK_SECRET=.+' .env; then \
		sed -i "s|^PAYMENT_WEBHOOK_SECRET=.*|PAYMENT_WEBHOOK_SECRET=$$(openssl rand -hex 32)|" .env; \
		echo "Generated PAYMENT_WEBHOOK_SECRET"; \
	fi
	$(SAIL) up -d
	@echo "Waiting for MySQL..."
	@# TCP, not the socket: on first boot MySQL runs a socket-only init server before the real one.
	@until $(SAIL) exec -T mysql mysqladmin ping -h 127.0.0.1 --protocol=tcp -ppassword --silent >/dev/null 2>&1; do sleep 2; done
	@if ! grep -qE '^APP_KEY=.+' .env; then $(SAIL) artisan key:generate --no-interaction; fi
	$(SAIL) artisan app:check-env
	$(SAIL) artisan migrate --force
	$(SAIL) artisan db:seed --force
	@echo ""
	@echo "Ready: $$(grep '^APP_URL=' .env | cut -d= -f2)   Mailpit: http://localhost:8025"
	@echo "Run in separate terminals:  make worker   and   make schedule"

up: ## Start containers
	$(SAIL) up -d

down: ## Stop containers (data volumes are kept)
	$(SAIL) down

reset: ## DESTRUCTIVE: drop all tables, re-migrate and re-seed
	@read -p "This drops ALL data. Type 'yes' to continue: " ans && [ "$$ans" = "yes" ]
	$(SAIL) artisan migrate:fresh --seed --force

test: ## Run the whole test suite (MySQL), including multi-process concurrency tests
	$(SAIL) artisan test

test-fast: ## Run tests without the multi-process concurrency group
	$(SAIL) artisan test --exclude-group=concurrency

stampede: ## Demo: 50 concurrent processes race for 5 seats
	$(SAIL) artisan demo:stampede --seats=5 --concurrency=50

lint: ## Check formatting
	$(SAIL) bin pint --test

lint-fix: ## Fix formatting
	$(SAIL) bin pint

stan: ## Static analysis (Larastan)
	$(SAIL) bin phpstan analyse --memory-limit=1G

audit: ## Check dependencies for known vulnerabilities
	$(SAIL) composer audit

ci: lint stan audit test ## Run the full CI pipeline locally

worker: ## Run the queue worker
	$(SAIL) artisan queue:work --tries=3 --backoff=5

schedule: ## Run the scheduler
	$(SAIL) artisan schedule:work

logs: ## Tail application logs
	$(SAIL) artisan pail

shell: ## Shell into the app container
	$(SAIL) shell
