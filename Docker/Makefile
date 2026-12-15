.DEFAULT_GOAL := help

DOCKER ?= docker

.PHONY: help build build-worker build-mcp pull-voicevox

help:
	@echo "make build          Build all locally built images (codex-worker, mcp-server)"
	@echo "make build-worker   Build the Codex worker image (codex-coproc:local)"
	@echo "make build-mcp      Build the MCP server image (magi-mcp:local)"
	@echo "make pull-voicevox  Pull the VOICEVOX engine image (run-only, upstream)"
	@echo "Run / stop / logs are per container:"
	@echo "  make -C codex-worker run WORKER=1"
	@echo "  make -C mcp-server run"
	@echo "  make -C voicevox run"

build: build-worker build-mcp

build-worker:
	$(MAKE) -C codex-worker build DOCKER="$(DOCKER)"

build-mcp:
	$(MAKE) -C mcp-server build DOCKER="$(DOCKER)"

pull-voicevox:
	$(MAKE) -C voicevox build DOCKER="$(DOCKER)"
