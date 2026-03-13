DOCKER_RUN := docker compose run --rm php

.PHONY: help install update test phpstan infection qa

help: ## List available targets with descriptions
	@grep -E '^[a-zA-Z_-]+:.*##' $(MAKEFILE_LIST) | awk -F ':.*## ' '{printf "  \033[36m%-15s\033[0m %s\n", $$1, $$2}'

install: ## Install dependencies
	$(DOCKER_RUN) composer install

update: ## Update dependencies
	$(DOCKER_RUN) composer update

test: ## Run tests
	$(DOCKER_RUN) vendor/bin/phpunit

phpstan: ## Run static analysis
	$(DOCKER_RUN) vendor/bin/phpstan analyse

infection: ## Run mutation testing
	$(DOCKER_RUN) vendor/bin/infection --threads=max --min-msi=80 --min-covered-msi=80

qa: test phpstan infection ## Run all quality checks
