CREATE TABLE IF NOT EXISTS tasks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    priority INTEGER NOT NULL DEFAULT 0,
    prompt TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'queued',
    worker TEXT,
    thread_id TEXT,
    turn_id TEXT,
    result TEXT,
    error TEXT,
    created_at TEXT NOT NULL,
    started_at TEXT,
    finished_at TEXT,
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 3,
    finish_kind TEXT,
    last_error TEXT,
    next_retry_at TEXT,
    mode TEXT NOT NULL DEFAULT 'open'
);
CREATE INDEX IF NOT EXISTS tasks_queue_idx ON tasks (status, priority DESC, created_at ASC, id ASC);
CREATE TABLE IF NOT EXISTS credit_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    recorded_at TEXT NOT NULL,
    provider TEXT NOT NULL DEFAULT 'codex',
    model TEXT,
    credits_balance REAL,
    credits_delta REAL,
    credits_consumed REAL,
    used_percent REAL,
    remaining_percent REAL,
    reset_credits_available INTEGER,
    source TEXT,
    task_id INTEGER
);
CREATE INDEX IF NOT EXISTS credit_log_time_idx ON credit_log (recorded_at, provider);
