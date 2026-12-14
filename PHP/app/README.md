# Codex coprocessor orchestration

- Daemon: systemd `codex-coproc` (PHP CLI, Restart=always, enabled)
- Queue DB: `/home/muse/codex-coproc/queue.sqlite3` (SQLite WAL; no local PostgreSQL server on PC0007)
- Workers: `ws://127.0.0.1:4501` (worker1), `ws://127.0.0.1:4502` (worker2), capability-token auth
- Client WS: `ws://127.0.0.1:4510` — events `task.queued` / `task.started` / `task.done` / `task.failed`; send `{"type":"enqueue","priority":10,"prompt":"..."}` to enqueue
- CLI: `php app/enqueue.php [--priority=N] "prompt" | --list | --show=ID`
- Priority: `ORDER BY priority DESC, created_at ASC, id ASC`; claim under `BEGIN IMMEDIATE` (SQLite equivalent of SKIP LOCKED for a single daemon)
