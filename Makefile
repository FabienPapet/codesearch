.PHONY: install dev build sync rebuild lint test docs-install docs-dev docs-build docker-build docker-up docker-down k8s-deploy k8s-delete clean release release-notes help

help: ## Affiche cette aide
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-16s\033[0m %s\n", $$1, $$2}'

install: ## Installe les dépendances PHP
	composer install --no-interaction

dev: ## Lance l'app + zoekt-webserver en local (127.0.0.1:8080)
	php bin/console app:serve

build: ## Construit l'index Zoekt (incrémental) depuis config/repos.php
	php bin/console app:build

sync: ## Synchronise les dépôts (fetch + re-indexation incrémentale)
	php bin/console app:sync

rebuild: ## Reconstruit l'index de zéro (efface data/, sans cache)
	php bin/console app:build --fresh

lint: ## Vérifie la syntaxe PHP
	@find src public -name '*.php' -exec php -l {} \; | grep -v "No syntax errors" || true
	@php bin/console lint:twig templates
	@php bin/console lint:container --no-interaction | tail -1

test: ## Lance les tests unitaires + fonctionnels (PHPUnit)
	vendor/bin/phpunit

test-unit: ## Lance uniquement les tests unitaires
	vendor/bin/phpunit --testsuite unit

test-functional: ## Lance uniquement les tests fonctionnels
	vendor/bin/phpunit --testsuite functional

docs-install: ## Installe les dépendances npm du site de docs (VitePress)
	npm install

docs-dev: ## Lance le site de docs en dev (VitePress, http://localhost:5173)
	npx vitepress dev docs

docs-build: ## Construit le site de docs en statique (docs/.vitepress/dist)
	npx vitepress build docs

release: ## Release semver : make release V=0.2.0 (tag + push, la CI publie)
	@test -n "$(V)" || { echo "usage: make release V=x.y.z"; exit 1; }
	@git rev-parse v$(V) >/dev/null 2>&1 && { echo "le tag v$(V) existe déjà"; exit 1; } || true
	@git diff --quiet HEAD || { echo "arbres de travail sales : committe avant de tagger"; exit 1; }
	@git tag -a v$(V) -m "v$(V)"
	@git push origin main --tags
	@echo "tag v$(V) poussé : la CI GitHub publie l'image GHCR + la GitHub Release"

docker-build: ## Construit l'image Docker (multi-stage : go + php)
	docker build -t codesearch:latest .

docker-up: ## Lance la stack Docker (compose)
	docker compose up --build -d

docker-down: ## Arrête la stack Docker
	docker compose down

k8s-deploy: ## Déploie sur Kubernetes (pattern sidecar)
	kubectl apply -f deploy/k8s/

k8s-delete: |
	kubectl delete -f deploy/k8s/ --ignore-not-found

clean: |
	rm -rf data var/cache
