# Docker

Container sources for MAGI, one folder per container, following the
per-unit layout of poc-llm (Dockerfile + Makefile per unit, variables
at the top of each Makefile, help/build/run/lifecycle targets).

| Folder | Image | Kind | Live container(s) |
|---|---|---|---|
| codex-worker/ | codex-coproc:local | local build | codex-worker1 .. codex-worker9 |
| mcp-server/ | magi-mcp:local | local build | magi-mcp-server |
| voicevox/ | voicevox/voicevox_engine:cpu-latest | upstream image, run-only | voicevox-engine |

## codex-worker

Nine identical workers; WORKER selects the instance. Instance N uses
host port 127.0.0.1:450N and the host paths under
/home/muse/codex-coproc/workerN/ (codex-home, workspace, output,
ws-token), plus the shared Wiki at /home/muse/codex-coproc/wiki
(a symlink into this repository). The run definition in
codex-worker/Makefile reproduces the live containers exactly
(verified against `docker inspect` on 2026-12-14).

Day-to-day start/stop of the live workers is done with plain
docker start/stop (e.g. by the daemon operations); the Makefile
run/restart targets are for (re)creating a container and refuse to
touch an existing one (run) or recreate only the named instance
(restart). They never recreate any other worker.

## mcp-server

MCP (Model Context Protocol) server scaffold in PHP. The server code
is canonical in `MCP/` at the repository root; the Dockerfile here
builds with the repository root as context and copies that code into
the image (PHP built-in server, container port 8080). The container
`magi-mcp-server` binds 127.0.0.1:4520 only and is reachable from
outside solely through the nginx vhost `mcp.mysacca.ai`.

Standalone scaffold: harmless template tools only (server_info /
now / echo), no authentication yet, and NOT connected to the MUGI
WebUI, the task queue, or any real data. See `MCP/README.md`.

## voicevox

VOICEVOX engine is an upstream image, so there is no build source:
`make build` in voicevox/ only pulls the image, and `make run`
reproduces the live voicevox-engine container
(127.0.0.1:50021, restart unless-stopped, no binds).
