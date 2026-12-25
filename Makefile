# `make help` for a list. Needs docker, nothing else.

.DEFAULT_GOAL := help
.PHONY: help build up test lint crosscheck migrate logs shell psql

help: ## Show this help
	@awk 'BEGIN {FS = ":.*?## "} /^[a-zA-Z_-]+:.*?## / {printf "  %-12s %s\n", $$1, $$2}' $(MAKEFILE_LIST)

build: ## Build the image statio:latest
	docker compose build app

up: ## Build and start the app and the database
	docker compose up -d --build

test: ## The PHP tests on a throwaway database
	tests/run.sh

lint: ## php -l on every PHP file
	docker run --rm -v "$(CURDIR):/work:ro" -w /work --entrypoint sh statio:latest \
	  -c 'find core server public scripts dashboard landing tests -name "*.php" -not -path "*/node_modules/*" -print0 | xargs -0 -n1 php -l >/dev/null && echo "lint: OK"'

crosscheck: ## Compare the routes in the code with docs/api-reference.md
	bash scripts/spec-crosscheck.sh

migrate: ## Run pending migrations (also done at every start)
	docker compose exec app php scripts/migrate.php

logs: ## Follow the log of the app
	docker compose exec app tail -n 100 -f logs/app.log

shell: ## A shell in the app container
	docker compose exec app sh

psql: ## psql in the database
	docker compose exec postgres psql -U statio -d statio
