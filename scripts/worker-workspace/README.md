# worker-workspace (preservation copies)

Scripts that were authored inside the Codex worker environments
(/home/muse/codex-coproc/workerN/workspace/) during task execution,
preserved here per the Phase 1 hold-list resolution (2026-12-14,
Mori: register everything).

These are preservation copies, not the live files. The worker
workspaces themselves remain the live location. Files are grouped
by the worker that produced them:

- worker1: check.js / mux.js / film.js — media helpers written during
  the 2026-12-13 canned-coffee CM production (MOV inspection, audio
  synthesis/mux, software film rendering).
- worker2: render.js / movie.js / jpeg.js — media helpers from the
  same production (PNG decode/render, audio mixing, JPEG encode).

Note: the workers codex-home directories (Codex product files,
skills, plugin caches) are not custom scripts and are intentionally
not registered here.
