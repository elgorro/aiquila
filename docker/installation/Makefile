.PHONY: help check-buildx build-tarball build up up-tools up-office down restart logs logs-nc logs-mcp logs-follow status shell shell-mcp shell-db nc-log test test-mcp test-integration test-e2e clean reset standalone-up standalone-down standalone-logs standalone-test

SCRIPTS_DIR := ../scripts
COMPOSE := docker compose

# Default target
help:
	@echo "AIquila Docker Development Environment"
	@echo ""
	@echo "Workflow:"
	@echo "  make build-tarball  - Build aiquila.tar.gz from source (runs on host)"
	@echo "  make build          - Build Docker image (embeds tarball)"
	@echo "  make up             - Start all services (pulls base image, builds tarball + image if needed)"
	@echo "  make up-tools       - Start all services plus Adminer (tools profile)"
	@echo "  make up-office      - Start all services plus Collabora, and connect Nextcloud to it"
	@echo "  make down           - Stop all services"
	@echo "  make restart        - Restart all services"
	@echo "  make clean          - Stop services, remove volumes, delete tarball"
	@echo "  make reset          - Full reset (rebuild tarball + image from scratch)"
	@echo ""
	@echo "Logs:"
	@echo "  make logs           - Show logs (last 100 lines)"
	@echo "  make logs-follow    - Follow all logs in real time"
	@echo "  make logs-nc        - Follow Nextcloud logs"
	@echo "  make logs-mcp       - Follow MCP server logs"
	@echo ""
	@echo "Shells:"
	@echo "  make shell          - Open shell in Nextcloud container"
	@echo "  make shell-mcp      - Open shell in MCP server container"
	@echo "  make shell-db       - Open PostgreSQL shell"
	@echo ""
	@echo "Testing:"
	@echo "  make test           - Run full test suite (NC checks + MCP tools)"
	@echo "  make test-mcp       - Run MCP server tests"
	@echo "  make test-integration - Run the PHP integration suite against this stack's database"
	@echo "  make test-e2e       - Run the Playwright E2E suite of the Vue frontend (starts mock-llm)"
	@echo "  make nc-log         - Show Nextcloud application log"
	@echo ""
	@echo "Standalone MCP server (external Nextcloud):"
	@echo "  make standalone-up      - Start MCP server only"
	@echo "  make standalone-down    - Stop standalone MCP server"
	@echo "  make standalone-logs    - Follow standalone MCP logs"
	@echo "  make standalone-test    - Test standalone MCP connectivity"
	@echo ""
	@echo "Access points (HTTPS via Caddy):"
	@echo "  Nextcloud:  https://localhost"
	@echo "  MCP Server: https://localhost:3340/mcp"
	@echo "  Mailpit:    http://localhost:8025"
	@echo "  Adminer:    http://localhost:8081  (make up-tools)"
	@echo ""
	@echo "Direct HTTP (no TLS, localhost only):"
	@echo "  Nextcloud:  http://localhost:8080"
	@echo "  MCP Server: http://localhost:3339/mcp"

# Image builds need BuildKit. Without the buildx plugin, `docker compose build`
# silently falls back to the deprecated legacy builder, which ignores
# RUN --mount cache mounts and is going away.
check-buildx:
	@docker buildx version >/dev/null 2>&1 || { \
		echo "ERROR: the Docker buildx plugin is not installed."; \
		echo "Image builds need BuildKit via buildx. Install it, then re-run:"; \
		echo "  Arch:          pacman -S docker-buildx"; \
		echo "  Debian/Ubuntu: apt install docker-buildx-plugin  (Docker's apt repo)"; \
		echo "  Fedora/RHEL:   dnf install docker-buildx-plugin  (Docker's dnf repo)"; \
		echo "  macOS/Windows: Docker Desktop ships buildx"; \
		echo "See https://docs.docker.com/go/buildx/"; \
		exit 1; \
	}

# Build tarball from source
build-tarball:
	@echo "=== Building aiquila.tar.gz ==="
	@bash $(SCRIPTS_DIR)/build-tarball.sh

# Build Docker image (requires tarball)
build: check-buildx aiquila.tar.gz
	@echo "=== Building Docker image ==="
	$(COMPOSE) build --pull --no-cache

# Ensure tarball exists
aiquila.tar.gz:
	@$(MAKE) build-tarball

# Start everything (builds if needed)
# --pull re-checks the base images so upstream security rebuilds land. It does
# not update the local base tag, so don't add --build to the `up` that follows:
# that second build would use the local tag and could put back an older base.
up: check-buildx aiquila.tar.gz
	$(COMPOSE) build --pull
	$(COMPOSE) up -d --remove-orphans
	@echo ""
	@echo "=== Starting... ==="
	@echo "Follow logs:  make logs-follow"
	@echo "Nextcloud:    http://localhost:8080"
	@echo "MCP Server:   http://localhost:3339"
	@echo "Mailpit:      http://localhost:8025"
	@echo "Adminer:      make up-tools"

# Start everything plus the opt-in tools (Adminer)
up-tools: check-buildx aiquila.tar.gz
	$(COMPOSE) build --pull
	$(COMPOSE) --profile tools up -d --remove-orphans
	@echo "Adminer:      http://localhost:8081"

# Start everything plus Collabora, and connect Nextcloud to it
up-office: check-buildx aiquila.tar.gz
	$(COMPOSE) build --pull
	$(COMPOSE) --profile office up -d --remove-orphans
	./scripts/connect-collabora.sh

# Stop all services (including opt-in ones)
down:
	$(COMPOSE) --profile tools --profile office --profile e2e down

# Restart all services
restart:
	$(COMPOSE) restart

# Show recent logs
logs:
	$(COMPOSE) logs --tail=100

# Follow all logs in real time
logs-follow:
	$(COMPOSE) logs -f

# Follow Nextcloud logs
logs-nc:
	$(COMPOSE) logs -f nextcloud

# Follow MCP server logs
logs-mcp:
	$(COMPOSE) logs -f mcp-server

# Show service status
status:
	$(COMPOSE) ps

# Open shell in Nextcloud container
shell:
	$(COMPOSE) exec nextcloud bash

# Open shell in MCP server container
shell-mcp:
	$(COMPOSE) exec mcp-server sh

# Open PostgreSQL shell
shell-db:
	$(COMPOSE) exec db psql -U nextcloud -d nextcloud

# Show Nextcloud application log
nc-log:
	$(COMPOSE) exec nextcloud tail -100 /var/www/html/data/nextcloud.log 2>/dev/null || echo "(no log file yet)"

# Full test suite (NC checks + MCP tools)
test:
	@bash scripts/test.sh

# Run MCP server tests
test-mcp:
	$(COMPOSE) exec mcp-server npm test

# PHP integration suite (nextcloud-app/tests/Integration) against this stack's
# database. Needs the working tree's app installed: make build-tarball && make up,
# then the post-install hook (see docs/dev/testing.md#integration-tests).
test-integration:
	cd ../../nextcloud-app && composer test:integration

# Playwright E2E suite (nextcloud-app/tests/e2e) against this stack, with the
# mock model of the e2e profile. Tests the installed app: make build-tarball &&
# make up first (see docs/dev/testing.md#frontend-e2e-tests). Pass Playwright
# arguments with ARGS, e.g. make test-e2e ARGS="chat-streaming --headed".
test-e2e:
	$(COMPOSE) --profile e2e up -d --wait mock-llm
	cd ../../nextcloud-app && npx playwright install firefox && npm run test:e2e -- $(ARGS)

# Clean up (stop + remove volumes + delete tarball)
clean:
	$(COMPOSE) --profile tools --profile office --profile e2e down -v --remove-orphans
	rm -f aiquila.tar.gz
	@echo "Cleaned up."

# Full reset: rebuild everything from scratch
reset: check-buildx clean build-tarball
	$(COMPOSE) build --pull
	$(COMPOSE) up -d --remove-orphans
	@echo ""
	@echo "Full reset complete. Follow logs: make logs-follow"

# Standalone MCP server (connects to external Nextcloud)
standalone-up:
	$(MAKE) -C ../standalone up

standalone-down:
	$(MAKE) -C ../standalone down

standalone-logs:
	$(MAKE) -C ../standalone logs-follow

standalone-test:
	$(MAKE) -C ../standalone test
