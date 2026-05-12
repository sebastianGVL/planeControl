.PHONY: up down logs ps fresh migrate test test-db test-unit test-feature test-acceptance gw-up gw-down

up:
	docker compose up -d postgres mock-ocpp-gateway
	@echo "Waiting for postgres..."
	@until docker compose exec -T postgres pg_isready -U control_plane -q 2>/dev/null; do sleep 1; done
	@echo "postgres ready"
	@echo "Waiting for mock-ocpp-gateway..."
	@until curl -s http://localhost:8081/up >/dev/null 2>&1; do sleep 1; done
	@echo "mock-ocpp-gateway ready"

gw-up:
	docker compose up -d mock-ocpp-gateway
	@until curl -s http://localhost:8081/up >/dev/null 2>&1; do sleep 1; done

gw-down:
	docker compose stop mock-ocpp-gateway

down:
	docker compose down

logs:
	docker compose logs -f

ps:
	docker compose ps

test-db: up
	@docker compose exec -T postgres psql -U control_plane -d control_plane \
	  -c "CREATE DATABASE control_plane_test" 2>&1 | grep -E '(CREATE|already)' || true

migrate: up
	cd control-plane && php artisan migrate

fresh: up
	cd control-plane && php artisan migrate:fresh

test: test-unit

test-unit:
	cd control-plane && vendor/bin/phpunit --testsuite=Unit

test-feature: test-db
	cd control-plane && vendor/bin/phpunit --testsuite=Feature

test-acceptance: test-db gw-up
	cd control-plane && vendor/bin/phpunit --testsuite=Acceptance
