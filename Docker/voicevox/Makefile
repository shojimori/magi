.DEFAULT_GOAL := help

DOCKER ?= docker
IMAGE ?= voicevox/voicevox_engine:cpu-latest
CONTAINER ?= voicevox-engine
HOST_PORT ?= 50021

.PHONY: help build run restart start stop down logs ps status check

help:
	@echo "make build     Pull the upstream image (run-only: no local build)"
	@echo "make run       Create and start $(CONTAINER) (127.0.0.1:$(HOST_PORT))"
	@echo "make restart   Recreate the container from the image"
	@echo "make start|stop|down|logs|ps|status|check"

# VOICEVOX is an upstream image; "build" only pulls it.
build:
	$(DOCKER) pull "$(IMAGE)"

define run_container
$(DOCKER) run -d --name "$(CONTAINER)" --restart unless-stopped \
  -p "127.0.0.1:$(HOST_PORT):50021" \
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
	curl -fsS --max-time 5 "http://127.0.0.1:$(HOST_PORT)/version"
