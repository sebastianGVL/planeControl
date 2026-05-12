.PHONY: up down logs ps fresh migrate test test-db test-unit test-feature test-acceptance

up:
	docker compose up -d postgres
	@echo "Waiting for postgres..."
	@until docker compose exec -T postgres pg_isready -U control_plane -q 2>/dev/null; do sleep 1; done
	@echo "postgres ready"

down:
	docker compose down

logs:
	docker compose logs -f

ps:
	docker compose ps

migrate: up
	cd control-plane && php artisan migrate

fresh: up
	cd control-plane && php artisan migrate:fresh

test: test-unit

test-unit:
	cd control-plane && vendor/bin/phpunit --testsuite=Unit

test-db: up
	@docker compose exec -T postgres psql -U control_plane -d control_plane \
	  -c "CREATE DATABASE control_plane_test" 2>&1 | grep -E '(CREATE|already)' || true

test-feature: test-db
	cd control-plane && vendor/bin/phpunit --testsuite=Feature

test-acceptance: up
	cd control-plane && vendor/bin/phpunit --testsuite=Acceptance
