.PHONY: install dev build sync rebuild lint docker-build docker-up docker-down k8s-deploy k8s-delete clean help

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
