.DEFAULT_GOAL := help

DOCKER ?= docker
IMAGE ?= magi-mcp:local
CONTAINER ?= magi-mcp-server
HOST_PORT ?= 4520
CONTAINER_PORT ?= 8080
REPO_ROOT ?= $(abspath ../..)

.PHONY: help build run restart start stop down logs ps status check

help:
	@echo "make build     Build the MCP server image ($(IMAGE))"
	@echo "make run       Create and start $(CONTAINER) (127.0.0.1:$(HOST_PORT))"
	@echo "make restart   Recreate the container from the current image"
	@echo "make start|stop|down|logs|ps|status|check"

# Build context is the repository root: the Dockerfile copies the
# canonical server code from MCP/ at the top of the repository.
build:
	$(DOCKER) build -f Dockerfile --tag "$(IMAGE)" "$(REPO_ROOT)"

define run_container
$(DOCKER) run -d --name "$(CONTAINER)" --restart unless-stopped \
  -p "127.0.0.1:$(HOST_PORT):$(CONTAINER_PORT)" \
  --add-host=host.docker.internal:host-gateway \
  -v /etc/magi/mcp-link-secret:/run/secrets/mcp-link-secret:ro \
  -e MCP_API_URL=http://host.docker.internal:4521/ \
  "$(IMAGE)"
endef

run:
	@if [ -n "$$($(DOCKER) ps -aq --filter "name=^/$(CONTAINER)$$")" ]; then \
	  echo "$(CONTAINER) already exists. Use make restart, start, or down first." >&2; exit 1; \
	fi
	$(run_container)

restart:
	@set -e; \
	  id=$$($(DOCKER) ps -aq --no-trunc --filter "name=^/$(CONTAINER)$$"); \
	  if [ -n "$$id" ]; then $(DOCKER) stop "$$id"; $(DOCKER) rm "$$id"; fi
	$(run_container)

start:
	$(DOCKER) start "$(CONTAINER)"

stop:
	$(DOCKER) stop "$(CONTAINER)"

down: stop
	$(DOCKER) rm "$(CONTAINER)"

logs:
	$(DOCKER) logs --tail 100 -f "$(CONTAINER)"

ps:
	$(DOCKER) ps --filter "name=^/$(CONTAINER)$$"

status:
	$(DOCKER) inspect --format "{{.State.Status}}" "$(CONTAINER)"

check:
	@curl -fsS --max-time 5 -X POST "http://127.0.0.1:$(HOST_PORT)/" \
	  -H "Content-Type: application/json" \
	  -d '{"jsonrpc":"2.0","id":1,"method":"ping"}'
	@echo
