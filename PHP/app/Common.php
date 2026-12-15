<?php

require_once dirname(__DIR__) . '/paths.php';

class Common
{
    public const base_dir = MAGI_WORKERS_DIR;
    public const client_port = 4510;
    public const client_secret_path = MAGI_CLIENT_SECRET;
    public const db_path = MAGI_QUEUE_DB;
    public const finish_completed = 'completed';
    public const finish_daemon_restart = 'daemon_restart';
    public const finish_empty_result = 'empty_result';
    public const finish_permanent_error = 'permanent_error';
    public const finish_rpc_error = 'rpc_error';
    public const finish_timeout = 'timeout';
    public const finish_turn_failed = 'turn_failed';
    public const finish_worker_disconnected = 'worker_disconnected';
    public const max_attempts_default = 3;
    public const rate_limit_check_interval_sec = 300;
    public const rate_limit_config_path = MAGI_RATE_LIMIT_CONFIG;
    public const rate_limit_report_start_used_percent_default = 90;
    public const rate_limit_report_step_percent_default = 1;
    public const rate_limit_resume_credits_balance_default = 12000;
    public const rate_limit_state_path = MAGI_RATE_LIMIT_STATE;
    public const rate_limit_threshold_credits_balance_default = 10000;
    public const retry_backoff_base_sec = 10;
    public const schema_path = MAGI_PHP_DIR . '/app/schema.sql';
    public const slack_channel_id = 'C0CRZDH74PL';
    public const slack_token_path = '/home/muse/.slack-bot-token';
    public const status_done = 'done';
    public const status_failed = 'failed';
    public const status_queued = 'queued';
    public const status_running = 'running';
    public const task_timeout_sec = 1800;
    public const worker_cwd = '/workspace';
    public const __end = null;

    public $db;
    public $logger;

    public function __construct()
    {
        $this->logger = new class {
            public function debug($message)
            {
                if (!is_string($message)) {
                    $enc = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); $message = is_string($enc) ? $enc : ''; /* commonLoggerStrict */
                }
                openlog('codex-coproc', LOG_PID, LOG_LOCAL3);
                syslog(LOG_DEBUG, $message);
                closelog();
                fwrite(STDERR, date('Y-m-d H:i:s') . ' ' . $message . "\n");
            }
        };
        if (is_link(self::db_path)) { /* commonDbLinkSafe: planted symlink must not redirect queue DB writes */ throw new RuntimeException('db link: ' . self::db_path); }
        $this->db = new PDO('sqlite:' . self::db_path);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec('PRAGMA busy_timeout=5000');
        /* commonSchemaSafe: missing/oversize schema is an explicit failure */
        $schema = is_link(self::schema_path) ? false : @file_get_contents(self::schema_path, false, null, 0, 1048577); /*commonSchemaLinkSafe: schema must not be redirected by a symlink*/
        if ($schema === false || strlen($schema) > 1048576 || trim($schema) === '') {
            throw new RuntimeException('schema unreadable: ' . self::schema_path);
        }
        $this->db->exec($schema);
        $this->migrate();
    }

    public function migrate()
    {
        $cols = [];
        foreach ($this->db->query('PRAGMA table_info(tasks)')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cols[$r['name']] = true;
        }
        $adds = [
            'attempts' => 'ALTER TABLE tasks ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0',
            'finish_kind' => 'ALTER TABLE tasks ADD COLUMN finish_kind TEXT',
            'last_error' => 'ALTER TABLE tasks ADD COLUMN last_error TEXT',
            'max_attempts' => 'ALTER TABLE tasks ADD COLUMN max_attempts INTEGER NOT NULL DEFAULT ' . self::max_attempts_default,
            'next_retry_at' => 'ALTER TABLE tasks ADD COLUMN next_retry_at TEXT',
            // Domain mode: 'open' tasks go to the Codex workers; 'closed' tasks
            // go only to the closed local worker and are excluded from every
            // outward record sync (Sheets etc.) by this flag.
            'mode' => 'ALTER TABLE tasks ADD COLUMN mode TEXT NOT NULL DEFAULT \'open\'',
            // Provider/model-agnostic consumption record (Codex, FAL, ...).
            'provider' => 'ALTER TABLE tasks ADD COLUMN provider TEXT',
            'model' => 'ALTER TABLE tasks ADD COLUMN model TEXT',
            // Requested model constraint for open tasks (enqueue --model):
            // NULL means any worker model may claim the task. Distinct from
            // 'model' above, which records the model that actually ran
            // (written at claim time on both the local and Codex paths).
            'model_req' => 'ALTER TABLE tasks ADD COLUMN model_req TEXT',
            'credits_balance_start' => 'ALTER TABLE tasks ADD COLUMN credits_balance_start REAL',
            'credits_balance_end' => 'ALTER TABLE tasks ADD COLUMN credits_balance_end REAL',
            'credits_consumed' => 'ALTER TABLE tasks ADD COLUMN credits_consumed REAL',
        ];
        foreach ($adds as $name => $sql) {
            if (!isset($cols[$name])) {
                $this->db->exec($sql);
                $this->logger->debug('migrated tasks add column ' . $name);
            }
        }
        $this->db->exec("CREATE TABLE IF NOT EXISTS credit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, recorded_at TEXT NOT NULL, provider TEXT NOT NULL DEFAULT 'codex', model TEXT, credits_balance REAL, credits_delta REAL, credits_consumed REAL, used_percent REAL, remaining_percent REAL, reset_credits_available INTEGER, source TEXT, task_id INTEGER)");
        $this->db->exec("CREATE INDEX IF NOT EXISTS credit_log_time_idx ON credit_log (recorded_at, provider)");
    }

    public static function strictIntValue($v, $d = 0) /* commonStrictHelpers */
    {
        if (is_int($v)) return $v;
        if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= 9007199254740991) return (int) $v;
        if (is_string($v) && preg_match('/^-?[0-9]{1,15}$/', trim($v))) return (int) trim($v);
        return $d;
    }

    public static function strictStringValue($v) /* commonStrictHelpers */
    {
        return is_scalar($v) ? (string) $v : '';
    }

    public function JSON_DECODE($text)
    {
        /* commonSchemaSafe: non-string input must not TypeError */
        if (!is_string($text)) {
            return null;
        }
        return json_decode($text, true);
    }

    public function JSON_ENCODE($value)
    {
        /* commonJsonEncodeSubstitute: invalid UTF-8 must not yield false */
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function now()
    {
        return date('Y-m-d H:i:s');
    }

    public function nowPlus($sec)
    {
        return date('Y-m-d H:i:s', time() + $sec);
    }
}
