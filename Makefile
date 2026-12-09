COMPOSE ?= docker compose
PHP     := $(COMPOSE) --progress quiet run --rm php

.PHONY: help build install up down reset shell test unit component integration feature security coverage lint format analyse quality ci dev-install dev-test

help:
	@echo "Targets: build install up down reset shell test unit component integration feature security coverage lint format analyse quality ci dev-install dev-test"

build:
	$(COMPOSE) build

install: build
	$(PHP) composer install

up:
	$(COMPOSE) up -d mysql app

down:
	$(COMPOSE) down

reset:
	$(COMPOSE) down -v

shell:
	$(COMPOSE) run --rm php bash

test:
	$(PHP) vendor/bin/phpunit $(ARGS)

unit:
	$(PHP) vendor/bin/phpunit --testsuite Unit $(ARGS)

component:
	$(PHP) vendor/bin/phpunit --testsuite Component $(ARGS)

integration:
	$(PHP) vendor/bin/phpunit --testsuite Integration $(ARGS)

feature:
	$(PHP) vendor/bin/phpunit --testsuite Feature $(ARGS)

security:
	$(PHP) vendor/bin/phpunit --testsuite Security $(ARGS)

coverage:
	$(PHP) composer test:coverage

lint:
	$(PHP) composer lint

format:
	$(PHP) composer format

analyse:
	$(PHP) composer analyse

quality:
	$(PHP) composer quality

ci:
	$(PHP) composer ci

dev-install:
	$(PHP) composer dev:install

dev-test:
	$(PHP) composer dev:test
