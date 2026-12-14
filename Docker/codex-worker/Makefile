.DEFAULT_GOAL := help

DOCKER ?= docker
IMAGE ?= codex-coproc:local
WORKER ?= 1
CONTAINER ?= codex-worker$(WORKER)
BASE ?= /var/magi/workers
WIKI ?= /usr/local/Auto/magi/wiki
HOST_PORT ?= $(shell expr 4500 + $(WORKER))

.PHONY: help build run restart start stop down logs ps status check

help:
	@echo "make build                  Build the worker image ($(IMAGE))"
	@echo "make run WORKER=1           Create and start codex-worker1 (127.0.0.1:4501)"
	@echo "make restart WORKER=1       Recreate codex-worker1 from the current image"
	@echo "make start WORKER=1         Start an existing container"
	@echo "make stop WORKER=1          Stop the container"
	@echo "make down WORKER=1          Stop and remove the container"
	@echo "make logs WORKER=1          Follow the container log"
	@echo "make ps|status|check WORKER=1"

build:
	$(DOCKER) build --tag "$(IMAGE)" .

define run_container
$(DOCKER) run -d --name "$(CONTAINER)" --restart unless-stopped \
  -e CODEX_HOME=/codex-home \
  -e RUST_LOG=error,codex_app_server_transport=warn \
  -p "127.0.0.1:$(HOST_PORT):4500" \
  --mount "type=bind,src=$(BASE)/worker$(WORKER)/codex-home,dst=/codex-home" \
  --mount "type=bind,src=$(WIKI),dst=/wiki" \
  --mount "type=bind,src=$(BASE)/worker$(WORKER)/workspace,dst=/workspace" \
  --mount "type=bind,src=$(BASE)/worker$(WORKER)/output,dst=/workspace/output" \
  --mount "type=bind,src=$(BASE)/worker$(WORKER)/ws-token,dst=/ws-token,readonly" \
  "$(IMAGE)" \
  codex app-server --listen ws://0.0.0.0:4500 --ws-auth capability-token --ws-token-file /ws-token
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
	@bash -c "exec 3<>/dev/tcp/127.0.0.1/$(HOST_PORT)" && echo "tcp 127.0.0.1:$(HOST_PORT) accepts connections" || { echo "no answer on port $(HOST_PORT)" >&2; exit 1; }
