<?php

require_once __DIR__ . '/Common.php';
require_once __DIR__ . '/ClientDiag.php';

class Daemon extends Common
{
    public const event_done = 'task.done';
    public const event_failed = 'task.failed';
    public const event_queued = 'task.queued';
    public const event_retry = 'task.retry';
    public const event_started = 'task.started';
    public const event_webui_reload = 'webui.reload';
    public const event_kaori_updated = 'inbox.updated';
    public const event_inbox_health = 'inbox.health';
    public const method_account_rate_limits_read = 'account/rateLimits/read';
    public const method_initialize = 'initialize';
    public const method_item_completed = 'item/completed';
    public const method_thread_start = 'thread/start';
    public const method_turn_completed = 'turn/completed';
    public const method_turn_start = 'turn/start';
    public const opt_name = 'name';
    public const opt_port = 'port';
    public const opt_prompt = 'prompt';
    public const opt_priority = 'priority';
    public const opt_token_path = 'token_path';
    public const opt_mode = 'mode';
    /* localWorker: the closed local workers join through a daemon-side
       HTTP adapter, not the Codex app-server WebSocket protocol. Two
       slots ('local' = PC0025, 'local2' = PC0024) run the same model in
       the same quantization so closed work parallelizes. local2 first
       carried UD-Q6_K (Mori, 2026-12-15: vary one slot), but measured
       on PC0024 it generated at ~1-2 tok/s (most tensors stayed
       CPU-mapped) against ~46 tok/s for UD-Q4_K_M on PC0025, and its
       load could exceed the 5-minute ollama load timeout; Mori then
       ruled out the quantization step-up (2026-12-16), so local2 fell
       back to UD-Q4_K_M like local1. Record:
       workspace/codex-coproc/local-worker-2.md. */
    public const local_worker_name = 'local';
    public const local2_worker_name = 'local2';
    public const local_worker_kind = 'local';
    public const local_provider = 'ollama';
    public const local_model = 'qwen4:35b-a3b-ud-q4-k-m';
    public const local2_model = 'qwen4:35b-a3b-ud-q4-k-m';
    public const local_resp_cap = 8388608;
    public const local_down_retry_sec = 15;
    public const spa_version_file = MAGI_WWW_DIR . '/VERSION';
    public const __end = null;

    public $clients;
    public $lastReportedPercent;
    public $nextRateCheck;
    public $rateConfig;
    public $rateConfigMtime;
    public $rateState;
    public $safeStop;
    public $safeStopNotified;
    public $nextSpaCheck;
    public $server;
    public $spaVersion;
    public $viewpointCache;
    public $itemFilterSeen;
    public $nonTextFrameSeen;
    public $clientNonTextFrameSeen;
    public $rateFieldInvalidSeen;
    public $taskRowFallbackSeen;
    public $wsControlFrameSeen;
    public $wsRsvSeen;
    public $wsMaskRuleSeen;
    public $wsNonMinimalLengthSeen;
    public $workerFragAnomalySeen;
    public $clientFragAnomalySeen;
    public $clientHandshakeSeen;
    public $workerHandshakeSeen;
    public $lastReloadAt;
    public $lastKaoriAt;
    public $lastInboxHealthAt;
    public $recoverFallbackSeen;
    public $unknownMethodSeen;
    public $claimIdSkipSeen;
    public $spaVersionUnreadable;
    public $selectFailSeen;
    public $localClaimRaceSeen;
    public $workerStateSig;
    public $workers;
    public $diagStore;
    public $diagConn;
    public $diagRate;

    public function __construct()
    {
        parent::__construct();
        $this->clients = [];
        $this->viewpointCache = [];
        $this->itemFilterSeen = [];
        $this->nonTextFrameSeen = [];
        $this->clientNonTextFrameSeen = [];
        $this->rateFieldInvalidSeen = [];
        $this->taskRowFallbackSeen = [];
        $this->wsControlFrameSeen = [];
        $this->wsRsvSeen = [];
        $this->wsMaskRuleSeen = [];
        $this->wsNonMinimalLengthSeen = [];
        $this->workerFragAnomalySeen = [];
        $this->clientFragAnomalySeen = [];
        $this->clientHandshakeSeen = [];
        $this->workerHandshakeSeen = [];
        $this->lastReloadAt = 0; /* daemonClientReloadLimitLog: epoch of the last accepted webui.reload broadcast */
        $this->lastKaoriAt = 0; /* daemonKaoriLimitLog: epoch of the last accepted kaori.updated broadcast */
        $this->lastInboxHealthAt = 0; /* daemonInboxHealthLimitLog: epoch of the last accepted inbox.health broadcast */
        $this->recoverFallbackSeen = [];
        $this->unknownMethodSeen = [];
        $this->claimIdSkipSeen = [];
        $this->spaVersionUnreadable = false;
        $this->selectFailSeen = false;
        $this->localClaimRaceSeen = false;
        $this->workerStateSig = null;
        $this->spaVersion = $this->readSpaVersion();
        $this->nextSpaCheck = 0;
        $this->nextRateCheck = 0;
        $this->rateConfig = $this->loadRateConfig();
        $this->rateConfigMtime = @filemtime(self::rate_limit_config_path) ?: 0;
        $this->rateState = null;
        $this->safeStop = false;
        $this->safeStopNotified = false;
        $this->lastReportedPercent = null;
        /* daemonBoundedReads: never decode an unbounded state file */
        /* daemonRateStateAtomic: symlinked state file is not trusted input */
        $prevRaw = is_link(self::rate_limit_state_path) ? false : @file_get_contents(self::rate_limit_state_path, false, null, 0, 1048577);
        $prevState = ($prevRaw === false || strlen($prevRaw) > 1048576) ? null : $this->JSON_DECODE($prevRaw);
        if (is_string($prevRaw) && strlen($prevRaw) > 1048576) {
            $this->logger->debug('rate limit state restore skipped: previous state too large (' . __LINE__ . ')'); /* daemonPrevStateDecodeLog: an oversized previous state silently reset lastReportedPercent */
        } elseif (is_string($prevRaw) && !is_array($prevState)) {
            $this->logger->debug('rate limit state restore skipped: previous state undecodable (' . __LINE__ . ')'); /* daemonPrevStateDecodeLog: a corrupt previous state silently reset lastReportedPercent */
        } elseif ($prevRaw === false && (is_link(self::rate_limit_state_path) || file_exists(self::rate_limit_state_path))) {
            $this->logger->debug('rate limit state restore skipped: previous state unreadable (' . __LINE__ . ')'); /* daemonPrevStateDecodeLog: an unreadable previous state silently reset lastReportedPercent */
        }
        if (is_array($prevState) && is_numeric($prevState['last_reported_percent'] ?? null) && is_finite((float) $prevState['last_reported_percent'])) { /* daemonBoolFiniteSafe: (int)INF last-reported is undefined */
            $this->lastReportedPercent = (int) max(0.0, min(100.0, (float) $prevState['last_reported_percent'])); /* daemonRateCastOverflowSafe */
        } elseif (is_array($prevState) && array_key_exists('last_reported_percent', $prevState) && $prevState['last_reported_percent'] !== null) {
            $this->logger->debug('rate limit state restore skipped: last_reported_percent unusable (' . __LINE__ . ')'); /* daemonPrevStateDecodeLog: a present-but-unusable last_reported_percent silently reset the reported baseline */
        }
        $this->diagStore = null;
        $this->diagConn = [];
        $this->diagRate = null;
        $this->workers = [];
        foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9] as $i) {
            $this->workers['worker' . $i] = [
                self::opt_name => 'worker' . $i,
                self::opt_port => 4500 + $i,
                self::opt_token_path => self::base_dir . '/worker' . $i . '/ws-token',
                'sock' => null,
                'buf' => '',
                'frag' => '',
                'ready' => false,
                'task_id' => null,
                'thread_id' => null,
                'result_parts' => [],
                'next_retry' => 0,
                'task_started_epoch' => null,
                'rpc_id' => 0,
                'pending' => [],
                'model' => null,
                'model_stamp' => '',
            ];
        }
        /* localWorkerSlots: each closed local worker slot carries its own
           endpoint ('host'/'port') and model ('model'); 'sock' holds only
           the in-flight HTTP response socket (null while idle); 'ready'
           stays true because endpoint reachability is probed with the
           real connection at claim time */
        foreach (self::localWorkerSlots() as $slot) {
            $this->workers[$slot['name']] = [
                self::opt_name => $slot['name'],
                self::opt_port => $slot['port'],
                self::opt_token_path => null,
                'kind' => self::local_worker_kind,
                'host' => $slot['host'],
                'model' => $slot['model'],
                'sock' => null,
                'buf' => '',
                'frag' => '',
                'ready' => true,
                'task_id' => null,
                'thread_id' => null,
                'result_parts' => [],
                'next_retry' => 0,
                'task_started_epoch' => null,
                'rpc_id' => 0,
                'pending' => [],
                'local_read_error_seen' => false,
            ];
        }
    }

    /* localWorkerSlots: the closed local worker fleet (name, endpoint,
       model). Both slots are equal claim targets for mode='closed'
       tasks; each slot probes its own endpoint at claim time, so a down
       slot never consumes a task attempt and the fleet keeps running on
       the surviving slot alone. */
    public static function localWorkerSlots()
    {
        return [
            ['name' => self::local_worker_name, 'host' => MAGI_LOCAL_WORKER_HOST, 'port' => MAGI_LOCAL_WORKER_PORT, 'model' => self::local_model],
            ['name' => self::local2_worker_name, 'host' => MAGI_LOCAL_WORKER2_HOST, 'port' => MAGI_LOCAL_WORKER2_PORT, 'model' => self::local2_model],
        ];
    }

    public function run()
    {
        $this->server = stream_socket_server('tcp://127.0.0.1:' . self::client_port, $errno, $errstr);
        if ($this->server === false) {
            $this->logger->debug('client server failed: ' . $errstr . ' (' . __LINE__ . ')');
            return 1;
        }
        stream_set_blocking($this->server, false);
        $this->recoverRunningTasks();
        $this->logger->debug('daemon started, client ws on 127.0.0.1:' . self::client_port);
        while (true) {
            $read = [$this->server];
            foreach ($this->workers as $w) {
                if ($w['sock'] !== null) {
                    $read[] = $w['sock'];
                }
            }
            foreach ($this->clients as $c) {
                $read[] = $c['sock'];
            }
            $write = null;
            $except = null;
            $n = stream_select($read, $write, $except, 0, 200000);
            if ($n === false && !$this->selectFailSeen) {
                $this->selectFailSeen = true;
                $this->logger->debug('stream_select failed; event loop continuing without socket readiness (' . __LINE__ . ')'); /* daemonSelectFailLog: a failed stream_select was silently retried forever, so a broken event loop was indistinguishable from an idle daemon */
            }
            if ($n !== false && $n > 0) {
                foreach ($read as $sock) {
                    if ($sock === $this->server) {
                        $this->acceptClient();
                        continue;
                    }
                    $handled = false;
                    foreach (array_keys($this->workers) as $name) {
                        if ($this->workers[$name]['sock'] === $sock) {
                            if (($this->workers[$name]['kind'] ?? '') === self::local_worker_kind) {
                                $this->readLocalWorker($name);
                            } else {
                                $this->readWorker($name);
                            }
                            $handled = true;
                            break;
                        }
                    }
                    if (!$handled) {
                        foreach (array_keys($this->clients) as $cid) {
                            if (isset($this->clients[$cid]) && $this->clients[$cid]['sock'] === $sock) {
                                $this->readClient($cid);
                                break;
                            }
                        }
                    }
                }
            }
            foreach (array_keys($this->workers) as $name) {
                if (($this->workers[$name]['kind'] ?? '') === self::local_worker_kind) {
                    continue; /* localWorkerNoWs: the local worker has no persistent connection to (re)establish */
                }
                if ($this->workers[$name]['sock'] === null && time() >= $this->workers[$name]['next_retry']) {
                    $this->connectWorker($name);
                }
            }
            $this->checkTaskTimeouts();
            $this->checkRateLimit();
            $this->updateSafeStopPhase();
            $this->assignTasks();
            $this->broadcastWorkerStateIfChanged();
            $this->checkSpaVersion();
        }
    }

    public function connectWorker($name)
    {
        $w = &$this->workers[$name];
        /* daemonWorkerHandshakeSafe: token must not inject headers */
        $tokenRaw = is_link($w[self::opt_token_path]) ? false : @file_get_contents($w[self::opt_token_path], false, null, 0, 8193); /*daemonTokenLinkSafe*/ /* daemonTokenSlackSafe: oversize must not truncate into a valid-looking token */
        if ($tokenRaw === false && is_link($w[self::opt_token_path])) $this->logger->debug($name . ' ws token file is a link (' . __LINE__ . ')'); /* daemonWorkerTokenLinkLog: a symlinked worker token file was rejected by the link guard and surfaced only as 'ws token invalid' */
        if ($tokenRaw === false && !is_link($w[self::opt_token_path])) $this->logger->debug($name . ' ws token file unreadable (' . __LINE__ . ')'); /* daemonWorkerTokenUnreadableLog: a missing or unreadable worker token file surfaced only as 'ws token invalid' */
        if ($tokenRaw !== false && strlen($tokenRaw) > 8192) $this->logger->debug($name . ' ws token file too large (' . __LINE__ . ')'); /* daemonWorkerTokenOversizeLog: an oversized worker token file was blanked and surfaced only as 'ws token invalid' */
        $token = ($tokenRaw === false || strlen($tokenRaw) > 8192) ? '' : trim($tokenRaw);
        if ($token === '' && $tokenRaw !== false && strlen($tokenRaw) <= 8192 && trim($tokenRaw) === '') $this->logger->debug($name . ' ws token file empty (' . __LINE__ . ')'); /* daemonWorkerTokenEmptyLog: an existing but empty (whitespace-only) worker token file surfaced only as 'ws token invalid' */
        if ($token !== '' && strlen($token) <= 4096 && !preg_match('#^[A-Za-z0-9._~+/=:-]+$#', $token)) $this->logger->debug($name . ' ws token has invalid characters (' . __LINE__ . ')'); /* daemonWorkerTokenInvalidLog: a readable worker token whose content has invalid characters surfaced only as 'ws token invalid' */
        if ($token !== '' && strlen($token) > 4096 && preg_match('#^[A-Za-z0-9._~+/=:-]+$#', $token)) $this->logger->debug($name . ' ws token too long (' . __LINE__ . ')'); /* daemonWorkerTokenTooLongLog: a readable worker token over the length bound surfaced only as 'ws token invalid' */
        if (!preg_match('#^[A-Za-z0-9._~+/=:-]{1,4096}$#', $token)) {
            $w['next_retry'] = time() + 5;
            $this->logger->debug($name . ' ws token invalid');
            return;
        }
        $sock = @stream_socket_client('tcp://127.0.0.1:' . $w[self::opt_port], $errno, $errstr, 3);
        if ($sock === false) {
            $w['next_retry'] = time() + 5;
            $this->logger->debug($name . ' connect errno=' . $errno . ' (' . __LINE__ . ')'); /* daemonConnectErrnoLog: 'connect failed' carried only the errstr text, which alone could not reliably distinguish a refused connection (errno 111) from a timeout (errno 110); record the errno as its own trace */
            $this->logger->debug($name . ' connect failed: ' . $errstr);
            return;
        }
        stream_set_timeout($sock, 3);
        $key = base64_encode(random_bytes(16));
        $req = "GET / HTTP/1.1\r\nHost: 127.0.0.1:" . $w[self::opt_port] . "\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: " . $key . "\r\nSec-WebSocket-Version: 13\r\nAuthorization: Bearer " . $token . "\r\n\r\n";
        $sent = 0;
        while ($sent < strlen($req)) {
            $n = @fwrite($sock, substr($req, $sent));
            if ($n === false || $n === 0) {
                break;
            }
            $sent += $n;
        }
        if ($sent < strlen($req)) {
            $this->logger->debug($name . ' ws handshake request write incomplete sent=' . $sent . '/' . strlen($req) . ' (' . __LINE__ . ')'); /* daemonWorkerHandshakeWriteLog: a partial handshake request write surfaced only as a generic handshake failure */
        }
        $resp = '';
        while ($sent === strlen($req) && strpos($resp, "\r\n\r\n") === false && strlen($resp) <= 65536) {
            $chunk = fread($sock, 4096);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $resp .= $chunk;
        }
        if (!preg_match('#^HTTP/\S+ 101\b#', $resp)) {
            if (strpos($resp, "\r\n\r\n") === false) {
                $this->logger->debug($name . ' ws handshake response read failed len=' . strlen($resp) . ' (' . __LINE__ . ')'); /* daemonWorkerHandshakeReadLog: a response that never completed surfaced only as a generic handshake failure */
                $this->logger->debug($name . ' ws handshake response read reason=' . (strlen($resp) > 65536 ? 'too_large' : (feof($sock) ? 'eof' : ((stream_get_meta_data($sock)['timed_out'] ?? false) ? 'timed_out' : 'no_data'))) . ' (' . __LINE__ . ')'); /* daemonWorkerHandshakeReadReasonLog: the read-failure trace recorded only the length, so a peer close, a read timeout and an oversized header block were indistinguishable */
            }
            if (strpos($resp, "\r\n\r\n") !== false) {
                $this->logger->debug($name . ' ws handshake rejected: ' . mb_substr(strstr($resp, "\r\n", true) ?: '', 0, 120) . ' (' . __LINE__ . ')'); /* daemonWorkerHandshakeRejectedLog: a complete non-101 handshake response (such as an auth rejection) surfaced only as the generic handshake-failure line, its status line nowhere recorded */
            }
            fclose($sock);
            $w['next_retry'] = time() + 5;
            $this->logger->debug($name . ' ws handshake failed');
            return;
        }
        /* daemonWorkerHandshakeAcceptLog: a 101 response was once trusted on its status line alone; the Sec-WebSocket-Accept value is now compared with the key that was sent, the response's own Upgrade/Connection headers are checked, and an extension or subprotocol the daemon never offered fails verification. Each violation is still traced (first occurrence per worker and reason), and any violation rejects the response: the socket is closed and the worker retried later instead of being used. Header values are logged only when short printable tokens, otherwise as lengths; the sent key itself is never logged. */
        $hsHead = substr($resp, 0, strpos($resp, "\r\n\r\n"));
        $hsViol = []; /* daemonWorkerHandshakeRejectLog: per-attempt violation list for this handshake */
        $hsFire = function ($hsReason, $hsMsg) use ($name, &$hsViol) {
            $hsViol[] = $hsReason;
            $hsSeenKey = $name . ':' . $hsReason;
            if (!isset($this->workerHandshakeSeen[$hsSeenKey])) {
                $this->workerHandshakeSeen[$hsSeenKey] = true;
                $this->logger->debug($hsMsg);
            }
        };
        $hsVal = function ($hsV) {
            $hsV = trim($hsV);
            return preg_match('/^[\x21-\x7E ]{0,64}$/', $hsV) ? $hsV : 'len=' . strlen($hsV);
        };
        $hsTokens = function ($hsV) {
            return array_map(function ($hsT) { return strtolower(trim($hsT)); }, explode(',', $hsV));
        };
        $hsExpectedAccept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (!preg_match('/^Sec-WebSocket-Accept:[ \t]*(.*)$/mi', $hsHead, $hsM)) {
            $hsFire('accept_missing', $name . ' ws handshake rejected: missing Sec-WebSocket-Accept header (' . __LINE__ . ')'); /* daemonWorkerAcceptMissingLog: RFC 6455 requires the 101 response to prove possession of the sent key via Sec-WebSocket-Accept; its absence was accepted with no trace */
        } elseif (trim($hsM[1]) !== $hsExpectedAccept) {
            $hsFire('accept_mismatch', $name . ' ws handshake rejected: Sec-WebSocket-Accept value does not match the sent key value=' . $hsVal($hsM[1]) . ' (' . __LINE__ . ')'); /* daemonWorkerAcceptMismatchLog: an accept value computed for a different key (or by a peer that never saw the key) was accepted with no trace (the sent key itself is never logged) */
        }
        if (!preg_match('/^Upgrade:[ \t]*(.*)$/mi', $hsHead, $hsM)) {
            $hsFire('upgrade_missing', $name . ' ws handshake rejected: missing Upgrade response header (' . __LINE__ . ')'); /* daemonWorkerHandshakeUpgradeLog: RFC 6455 requires "Upgrade: websocket" in the 101 response; its absence was accepted with no trace */
        } elseif (!in_array('websocket', $hsTokens($hsM[1]), true)) {
            $hsFire('upgrade_invalid', $name . ' ws handshake rejected: Upgrade response value lacking the websocket token value=' . $hsVal($hsM[1]) . ' (' . __LINE__ . ')'); /* daemonWorkerHandshakeUpgradeLog: a 101 response naming another protocol in Upgrade was accepted as a WebSocket connection with no trace */
        }
        if (!preg_match('/^Connection:[ \t]*(.*)$/mi', $hsHead, $hsM)) {
            $hsFire('connection_missing', $name . ' ws handshake rejected: missing Connection response header (' . __LINE__ . ')'); /* daemonWorkerHandshakeConnectionLog: RFC 6455 requires "Connection: Upgrade" in the 101 response; its absence was accepted with no trace */
        } elseif (!in_array('upgrade', $hsTokens($hsM[1]), true)) {
            $hsFire('connection_invalid', $name . ' ws handshake rejected: Connection response value lacking the upgrade token value=' . $hsVal($hsM[1]) . ' (' . __LINE__ . ')'); /* daemonWorkerHandshakeConnectionLog: a 101 response whose Connection header lacks the upgrade token was accepted as a WebSocket connection with no trace */
        }
        if (preg_match('/^Sec-WebSocket-Extensions:[ \t]*(.*)$/mi', $hsHead, $hsM)) {
            $hsFire('extensions_unoffered', $name . ' ws handshake rejected: unoffered Sec-WebSocket-Extensions response value=' . $hsVal($hsM[1]) . ' (' . __LINE__ . ')'); /* daemonWorkerHandshakeExtensionsLog: the daemon never offers an extension, so any extension named in the 101 response was never negotiated; it was accepted with no trace */
        }
        if (preg_match('/^Sec-WebSocket-Protocol:[ \t]*(.*)$/mi', $hsHead, $hsM)) {
            $hsFire('protocol_unoffered', $name . ' ws handshake rejected: unoffered Sec-WebSocket-Protocol response value=' . $hsVal($hsM[1]) . ' (' . __LINE__ . ')'); /* daemonWorkerHandshakeProtocolLog: the daemon never offers a subprotocol, so any subprotocol named in the 101 response was never negotiated; it was accepted with no trace */
        }
        if ($hsViol !== []) {
            fclose($sock);
            $w['next_retry'] = time() + 5;
            $this->logger->debug($name . ' ws handshake rejected reasons=' . implode(',', $hsViol) . ' (' . __LINE__ . ')'); /* daemonWorkerHandshakeRejectLog: a 101 response that fails verification (accept missing/mismatched, upgrade/connection missing or invalid, unoffered extension or protocol) is now refused instead of used; the per-reason traces above remain first-occurrence per worker, this line fires on every rejection and names every reason that fired for this attempt */
            $this->logger->debug($name . ' ws handshake failed');
            return;
        }
        $rest = substr($resp, strpos($resp, "\r\n\r\n") + 4);
        stream_set_blocking($sock, false);
        $w['sock'] = $sock;
        $w['buf'] = $rest === false ? '' : $rest;
        $w['frag'] = '';
        $w['ready'] = false;
        $this->rpc($name, [
            'method' => self::method_initialize,
            'params' => ['clientInfo' => ['name' => 'kaori-coproc', 'version' => '1.0']],
            'on_result' => 'onInitialized',
            'task_id' => null,
        ]);
        $this->logger->debug($name . ' connected');
    }

    public function onInitialized($opt)
    {
        $this->workers[$opt['worker']]['ready'] = true;
        $this->logger->debug($opt['worker'] . ' initialized');
    }

    public function rpc($worker, $opt)
    {
        $w = &$this->workers[$worker];
        $w['rpc_id']++;
        $id = $w['rpc_id'];
        $w['pending'][$id] = $opt;
        $msg = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $opt['method'], 'params' => $opt['params']];
        $payload = $this->JSON_ENCODE($msg);
        if (!is_string($payload)) {
            $this->logger->debug('rpc encode failed worker=' . $worker . ' id=' . $id . ' (' . __LINE__ . ')'); /* daemonRpcEncodeLog: a failed encode was framed as an empty payload and the RPC was lost with no trace */
        }
        $this->wsSend($w['sock'], $payload, true);
        return $id;
    }

    public function notify($event, $task)
    {
        $msg = $this->JSON_ENCODE(['event' => $event, 'task' => $task, 'spa_version' => $this->spaVersion]);
        if (!is_string($msg)) {
            $this->logger->debug('notify encode failed event=' . $event . ' (' . __LINE__ . ')'); /* daemonNotifyEncodeLog: a failed encode was broadcast as empty frames with no trace */
        }
        foreach ($this->clients as $c) {
            if ($c['handshaken']) {
                $this->wsSend($c['sock'], $msg, false);
            }
        }
        $this->logger->debug($event . ' task=' . $task['id'] . ' worker=' . ($task['worker'] ?? '-'));
    }

    public function taskRow($id)
    {
        $st = $this->db->prepare('SELECT id, priority, prompt, status, worker, thread_id, turn_id, result, error, created_at, started_at, finished_at, attempts, max_attempts, finish_kind, last_error, next_retry_at, model_req, model FROM tasks WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            /* daemonTaskRowStrictInt: tampered text '1e999'/'1.9' must not cast to 1; ranges clamped */
            $si = function ($v, $d) { if (is_int($v)) return $v; if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= 9007199254740991) return (int) $v; if (is_string($v) && preg_match('/^-?[0-9]{1,15}$/', trim($v))) return (int) trim($v); return $d; };
            $rawId = $row['id'];
            $rawPri = $row['priority'];
            $rawAtt = $row['attempts'];
            $rawMax = $row['max_attempts'];
            $idSi = $si($rawId, 0);
            $priSi = $si($rawPri, 0);
            $attSi = $si($rawAtt, 0);
            $maxSi = $si($rawMax, 3);
            $row['id'] = $idSi;
            $row['priority'] = max(0, min(10, $priSi));
            $row['attempts'] = max(0, $attSi);
            $row['max_attempts'] = max(1, $maxSi);
            $fb = function ($field, $v, $siVal, $used) {
                $clean = is_int($v) || (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= 9007199254740991) || (is_string($v) && preg_match('/^-?[0-9]{1,15}$/', trim($v)));
                if ($clean && $siVal === $used) {
                    return;
                }
                $reason = $clean ? 'clamped' : 'invalid';
                $key = $field . ':' . $reason . ':' . gettype($v) . ':' . (is_scalar($v) ? substr((string) $v, 0, 32) : '');
                if (!isset($this->taskRowFallbackSeen[$key])) {
                    $this->taskRowFallbackSeen[$key] = true;
                    $this->logger->debug('task row value fell back field=' . $field . ' reason=' . $reason . ' raw=' . gettype($v) . ':' . (is_scalar($v) ? substr((string) $v, 0, 32) : '') . ' used=' . $used . ' (first occurrence per field/value) (' . __LINE__ . ')'); /* daemonTaskRowFallbackLog: a stored task value that failed the strict conversion was silently replaced with a default, and an out-of-range value was silently clamped, so a tampered or corrupt row quietly changed downstream judgements (retry limits, notifications, worker state) with no trace of the original value */
                }
            };
            $fb('id', $rawId, $idSi, $row['id']);
            $fb('priority', $rawPri, $priSi, $row['priority']);
            $fb('attempts', $rawAtt, $attSi, $row['attempts']);
            $fb('max_attempts', $rawMax, $maxSi, $row['max_attempts']);
        }
        return $row;
    }

    /* daemonWorkerModelResolve: a Codex worker's effective model is read
       mechanically from its own codex-home config.toml (the file the
       worker process itself starts with), cached per worker and refreshed
       when the file's mtime/ctime stamp changes. An unreadable or
       unparsable config yields null; a null-model worker may claim only
       tasks without a model requirement, so model-specified tasks fail
       closed (they wait) instead of drifting to a wrong-model worker. */
    public function refreshWorkerModel($name)
    {
        $w = &$this->workers[$name];
        if (($w['kind'] ?? '') === self::local_worker_kind) {
            return $w['model'] ?? self::local_model;
        }
        $path = self::base_dir . '/' . $name . '/codex-home/config.toml';
        if (is_link($path)) {
            $stamp = 'link';
            $raw = false;
        } else {
            clearstatcache(true, $path);
            $stamp = (@filemtime($path) ?: 0) . '/' . (@filectime($path) ?: 0);
            $raw = null;
        }
        if ($stamp === ($w['model_stamp'] ?? '') && array_key_exists('model', $w)) {
            return $w['model'];
        }
        $model = null;
        if ($raw === null) {
            $raw = @file_get_contents($path, false, null, 0, 65537);
        }
        if (is_string($raw) && strlen($raw) <= 65536 && preg_match('/^model\s*=\s*"([^"]{1,128})"/m', $raw, $m) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-]*$/', $m[1])) {
            $model = $m[1];
        }
        if ($model !== ($w['model'] ?? null)) {
            $this->logger->debug('worker model resolved ' . $name . ' = ' . ($model ?? '(unknown)') . ' (' . __LINE__ . ')'); /* daemonWorkerModelLog: a silently stale or missing model resolution would misroute model-specified tasks with no trace */
        }
        $w['model'] = $model;
        $w['model_stamp'] = $stamp;
        return $model;
    }

    public function assignTasks()
    {
        /* localWorkerAssignFirst: closed tasks are claimed by the local
           workers independently of the Codex credit safe stop — the local
           workers consume no credits and are the fallback while the cloud
           side is stopped. Every local slot is offered the queue head in
           turn; a slot whose endpoint is down skips without consuming an
           attempt, so one surviving slot keeps the closed route alive. */
        foreach (array_keys($this->workers) as $name) {
            if (($this->workers[$name]['kind'] ?? '') === self::local_worker_kind) {
                $this->assignLocalTask($name);
            }
        }
        if ($this->safeStop) {
            return;
        }
        foreach (array_keys($this->workers) as $name) {
            $w = &$this->workers[$name];
            if (($w['kind'] ?? '') === self::local_worker_kind) {
                continue;
            }
            if ($w['sock'] === null || !$w['ready'] || $w['task_id'] !== null) {
                continue;
            }
            $workerModel = $this->refreshWorkerModel($name);
            $this->db->exec('BEGIN IMMEDIATE');
            /* daemonClaimOpenOnly: closed tasks are never claimed by a Codex worker */
            /* daemonClaimModelMatch: a task with model_req set is claimed
               only by a worker whose effective model equals it; while that
               model group is fully busy the task waits (no cross-group
               fallback — the specification is the point of the request).
               Priority and registration order apply within the tasks this
               worker may take. A worker whose model is unknown (null) is
               bound '' here, which no stored model_req can equal. */
            $st = $this->db->prepare("SELECT id FROM tasks WHERE status = 'queued' AND COALESCE(mode, 'open') != 'closed' AND (next_retry_at IS NULL OR next_retry_at <= ?) AND (model_req IS NULL OR model_req = ?) ORDER BY priority DESC, created_at ASC, id ASC LIMIT 1");
            $st->execute([$this->now(), $workerModel ?? '']);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                $this->db->exec('COMMIT');
                continue;
            }
            /* daemonClaimIdStrict: tampered '1.9' must not claim task 1 */
            $id = (is_int($row['id']) || (is_string($row['id']) && preg_match('/^[0-9]{1,15}$/', trim($row['id'])))) ? (int) $row['id'] : 0;
            if ($id <= 0) {
                $claimKey = gettype($row['id']) . ':' . (is_scalar($row['id']) ? substr((string) $row['id'], 0, 32) : '');
                if (!isset($this->claimIdSkipSeen[$claimKey])) {
                    $this->claimIdSkipSeen[$claimKey] = true;
                    $this->logger->debug('queued task with unusable id skipped id=' . $claimKey . ' (first occurrence; row stays queued and blocks the queue head) (' . __LINE__ . ')'); /* daemonClaimIdInvalidLog: a queued row whose id failed the strict check was silently re-selected and skipped on every pass, blocking the queue head with no trace */
                }
                $this->db->exec('COMMIT');
                continue;
            }
            /* daemonClaimRecordModel: 'model' records the model that
               actually ran the task (same semantics as the local claim
               path); the request constraint stays in model_req */
            $up = $this->db->prepare("UPDATE tasks SET status = 'running', worker = ?, started_at = ?, attempts = attempts + 1, next_retry_at = NULL, finished_at = NULL, model = ? WHERE id = ? AND status = 'queued'");
            $up->execute([$name, $this->now(), $workerModel, $id]);
            $this->db->exec('COMMIT');
            if ($up->rowCount() === 0) {
                $this->logger->debug('task=' . $id . ' claim update matched no row; row left queued (' . __LINE__ . ')'); /* daemonAssignClaimLostLog: a claim whose UPDATE matched no row after the SELECT had picked it was silently skipped, so the queued row stalled with no hint why it was never dispatched */
                continue;
            }
            $w['task_id'] = $id;
            $w['task_started_epoch'] = time();
            $w['result_parts'] = [];
            $task = $this->taskRow($id);
            $this->notify(self::event_started, $task);
            $this->rpc($name, [
                'method' => self::method_thread_start,
                'params' => ['cwd' => self::worker_cwd, 'approvalPolicy' => 'never', 'sandbox' => 'workspace-write'],
                'on_result' => 'onThreadStarted',
                'task_id' => $id,
            ]);
        }
    }

    /* localWorkerAdapter: single-shot provider for the closed local worker.
       A closed task is claimed only after the tunnel endpoint (paths.php
       MAGI_LOCAL_WORKER_*) accepts a connection, so a down endpoint never
       consumes a task attempt; the request then runs asynchronously on the
       same select loop as the Codex WebSocket workers. */
    public function assignLocalTask($name)
    {
        $w = &$this->workers[$name];
        if ($w['sock'] !== null || $w['task_id'] !== null || time() < $w['next_retry']) {
            return;
        }
        $peek = $this->db->prepare("SELECT id FROM tasks WHERE status = 'queued' AND mode = 'closed' AND (next_retry_at IS NULL OR next_retry_at <= ?) ORDER BY priority DESC, created_at ASC, id ASC LIMIT 1");
        $peek->execute([$this->now()]);
        if ($peek->fetch(PDO::FETCH_ASSOC) === false) {
            return;
        }
        $sock = @stream_socket_client('tcp://' . $w['host'] . ':' . $w['port'], $errno, $errstr, 3);
        if ($sock === false) {
            $w['next_retry'] = time() + self::local_down_retry_sec;
            $this->logger->debug($name . ' endpoint unreachable errno=' . $errno . ' (' . __LINE__ . ')'); /* daemonLocalUnreachableLog: a down tunnel/endpoint would otherwise leave closed tasks queued forever with no trace */
            return;
        }
        $this->db->exec('BEGIN IMMEDIATE');
        $st = $this->db->prepare("SELECT id FROM tasks WHERE status = 'queued' AND mode = 'closed' AND (next_retry_at IS NULL OR next_retry_at <= ?) ORDER BY priority DESC, created_at ASC, id ASC LIMIT 1");
        $st->execute([$this->now()]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $id = $row === false ? 0 : ((is_int($row['id']) || (is_string($row['id']) && preg_match('/^[0-9]{1,15}$/', trim($row['id'])))) ? (int) $row['id'] : 0);
        if ($id <= 0) {
            if (!$this->localClaimRaceSeen) {
                $this->localClaimRaceSeen = true;
                $this->logger->debug('local claim recheck found no claimable row after a successful peek; connected socket closed without a claim (' . __LINE__ . ')'); /* daemonLocalClaimRaceLog: the peek/claim race discarded a connected endpoint with no trace, so a closed task vanishing between the two selects (cancelled or finished via another path) was invisible */
            }
            $this->db->exec('COMMIT');
            fclose($sock);
            return;
        }
        $up = $this->db->prepare("UPDATE tasks SET status = 'running', worker = ?, started_at = ?, attempts = attempts + 1, next_retry_at = NULL, finished_at = NULL, provider = ?, model = ? WHERE id = ? AND status = 'queued'");
        $up->execute([$name, $this->now(), self::local_provider, $w['model'], $id]);
        $this->db->exec('COMMIT');
        if ($up->rowCount() === 0) {
            fclose($sock);
            $this->logger->debug('task=' . $id . ' local claim update matched no row; row left queued (' . __LINE__ . ')'); /* daemonLocalClaimLostLog: same trace as the Codex claim path */
            return;
        }
        $w['task_id'] = $id;
        $w['task_started_epoch'] = time();
        $w['result_parts'] = [];
        $w['buf'] = '';
        $w['local_read_error_seen'] = false;
        $task = $this->taskRow($id);
        if ($task === false) {
            $this->logger->debug('task=' . $id . ' local claimed row vanished before request build; request sent with an empty prompt (' . __LINE__ . ')'); /* daemonLocalTaskRowLostLog: a claimed closed task whose row could no longer be read was sent to the local worker with an empty prompt and no trace */
        }
        $this->notify(self::event_started, $task);
        $body = $this->JSON_ENCODE([
            'model' => $w['model'],
            'stream' => false,
            'keep_alive' => '30m',
            'messages' => [['role' => 'user', 'content' => $task === false ? '' : $task['prompt']]],
        ]);
        if (!is_string($body)) {
            $this->finishTask(['worker' => $name, 'ok' => false, 'kind' => self::finish_rpc_error, 'error' => 'local worker request encode failed (' . __LINE__ . ')']);
            fclose($sock);
            return;
        }
        $req = 'POST /api/chat HTTP/1.1' . "\r\n"
            . 'Host: ' . $w['host'] . ':' . $w['port'] . "\r\n"
            . 'Content-Type: application/json' . "\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n"
            . 'Connection: close' . "\r\n\r\n" . $body;
        stream_set_timeout($sock, 5);
        $sent = 0;
        while ($sent < strlen($req)) {
            $n = @fwrite($sock, substr($req, $sent));
            if ($n === false || $n === 0) {
                break;
            }
            $sent += $n;
        }
        if ($sent < strlen($req)) {
            $this->finishTask(['worker' => $name, 'ok' => false, 'kind' => self::finish_rpc_error, 'error' => 'local worker request write incomplete sent=' . $sent . '/' . strlen($req) . ' (' . __LINE__ . ')']);
            fclose($sock);
            return;
        }
        stream_set_blocking($sock, false);
        $w['sock'] = $sock;
    }

    public function readLocalWorker($name)
    {
        $w = &$this->workers[$name];
        if ($w['sock'] === null) {
            return;
        }
        $chunk = @fread($w['sock'], 8192);
        if ($chunk === false) {
            if (empty($w['local_read_error_seen'])) {
                $w['local_read_error_seen'] = true;
                $this->logger->debug($name . ' local response read error task=' . $w['task_id'] . '; treated as no data until eof/timeout (' . __LINE__ . ')'); /* daemonLocalReadErrorLog: an fread failure on the local response stream collapsed into the same empty read as 'no data yet', so a broken stream surfaced only as a generic task timeout long afterwards */
            }
            $chunk = '';
        }
        if ($chunk !== '') {
            $w['buf'] .= $chunk;
            if (strlen($w['buf']) > self::local_resp_cap) {
                fclose($w['sock']);
                $w['sock'] = null;
                $w['buf'] = '';
                $this->finishTask(['worker' => $name, 'ok' => false, 'kind' => self::finish_rpc_error, 'error' => 'local worker response exceeded ' . self::local_resp_cap . ' bytes (' . __LINE__ . ')']);
            }
            return;
        }
        if (!feof($w['sock'])) {
            return;
        }
        $raw = $w['buf'];
        fclose($w['sock']);
        $w['sock'] = null;
        $w['buf'] = '';
        $parsed = $this->parseLocalResponse($raw);
        if ($parsed['ok']) {
            $w['result_parts'] = [$parsed['content']];
            $this->finishTask(['worker' => $name, 'ok' => true]);
            return;
        }
        $this->finishTask(['worker' => $name, 'ok' => false, 'kind' => self::finish_rpc_error, 'error' => $parsed['error']]);
    }

    public function parseLocalResponse($raw)
    {
        $fail = function ($error) {
            return ['ok' => false, 'content' => null, 'error' => $error];
        };
        if (!is_string($raw) || $raw === '') {
            return $fail('local worker returned no data (' . __LINE__ . ')');
        }
        $split = strpos($raw, "\r\n\r\n");
        if ($split === false) {
            return $fail('local worker response missing header terminator (' . __LINE__ . ')');
        }
        $head = substr($raw, 0, $split);
        $body = substr($raw, $split + 4);
        $lines = explode("\r\n", $head);
        $statusLine = array_shift($lines);
        if (!is_string($statusLine) || !preg_match('#^HTTP/[0-9.]+ ([0-9]{3})#', $statusLine, $m)) {
            return $fail('local worker response has no http status (' . __LINE__ . ')');
        }
        $status = (int) $m[1];
        $headers = [];
        foreach ($lines as $line) {
            $p = strpos($line, ':');
            if ($p !== false) {
                $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            }
        }
        if (isset($headers['transfer-encoding']) && stripos($headers['transfer-encoding'], 'chunked') !== false) {
            $body = $this->httpDechunk($body);
            if ($body === null) {
                return $fail('local worker chunked body undecodable (' . __LINE__ . ')');
            }
        } elseif (isset($headers['content-length']) && is_numeric($headers['content-length'])) {
            $body = substr($body, 0, max(0, (int) $headers['content-length']));
        }
        $json = $this->JSON_DECODE($body);
        if ($status !== 200) {
            $detail = is_array($json) && is_string($json['error'] ?? null) ? substr($json['error'], 0, 500) : 'no detail';
            return $fail('local worker http ' . $status . ': ' . $detail . ' (' . __LINE__ . ')');
        }
        if (!is_array($json)) {
            return $fail('local worker response is not json (' . __LINE__ . ')');
        }
        $content = $json['message']['content'] ?? null;
        if (!is_string($content)) {
            return $fail('local worker response has no message content (' . __LINE__ . ')');
        }
        return ['ok' => true, 'content' => $content, 'error' => null];
    }

    public function httpDechunk($body)
    {
        $out = '';
        $rest = $body;
        while (true) {
            $eol = strpos($rest, "\r\n");
            if ($eol === false) {
                return null;
            }
            $sizeText = trim(substr($rest, 0, $eol));
            $semi = strpos($sizeText, ';');
            if ($semi !== false) {
                $sizeText = trim(substr($sizeText, 0, $semi));
            }
            if ($sizeText === '' || !ctype_xdigit($sizeText)) {
                return null;
            }
            $size = hexdec($sizeText);
            $rest = substr($rest, $eol + 2);
            if ($size === 0) {
                return $out;
            }
            if (strlen($rest) < $size + 2) {
                return null;
            }
            $out .= substr($rest, 0, $size);
            $rest = substr($rest, $size);
            if (substr($rest, 0, 2) !== "\r\n") {
                return null;
            }
            $rest = substr($rest, 2);
            if (strlen($out) > self::local_resp_cap) {
                return null;
            }
        }
    }

    public function onThreadStarted($opt)
    {
        $name = $opt['worker'];
        $task = $this->taskRow($opt['task_id']);
        if ($task === false) {
            $this->logger->debug($name . ' thread/start result for unknown task task=' . $opt['task_id'] . '; turn never started (' . __LINE__ . ')'); /* daemonThreadStartedNoTaskLog: a thread/start result for a task row that no longer exists was dropped with no trace, leaving the claimed task running until timeout */
            return;
        }
        $threadId = $opt['result']['thread']['id'] ?? null;
        if (!is_string($threadId) || $threadId === '') {
            $this->logger->debug($name . ' thread/start result without usable thread id task=' . $opt['task_id'] . ' thread_id=' . gettype($threadId) . ' (' . __LINE__ . ')'); /* daemonThreadIdMissingLog: a thread/start result without a thread id silently propagated a null thread id into the task row and the turn/start request */
        }
        $this->workers[$name]['thread_id'] = $threadId;
        $model = $this->captureModel($opt['result'] ?? null);
        if ($model === null) {
            $this->logger->debug($name . ' thread/start result without model task=' . $opt['task_id'] . '; model left unrecorded (' . __LINE__ . ')'); /* daemonThreadModelMissingLog: a thread/start result carrying no model name silently left the task model unrecorded, so a payload shape change would stop model recording with no trace */
        }
        $up = $this->db->prepare('UPDATE tasks SET thread_id = ?, provider = ?, model = COALESCE(?, model), credits_balance_start = ? WHERE id = ?');
        $up->execute([$threadId, 'codex', $model, $this->rateState['credits_balance'] ?? null, $opt['task_id']]);
        $this->rpc($name, [
            'method' => self::method_turn_start,
            'params' => [
                'threadId' => $threadId,
                'cwd' => self::worker_cwd,
                'approvalPolicy' => 'never',
                'input' => [['type' => 'text', 'text' => $task['prompt']]],
            ],
            'on_result' => 'onTurnStarted',
            'task_id' => $opt['task_id'],
        ]);
    }

    public function onTurnStarted($opt)
    {
        $turnId = $opt['result']['turn']['id'] ?? null;
        if (!is_string($turnId) || $turnId === '') {
            $this->logger->debug($opt['worker'] . ' turn/start result without usable turn id task=' . $opt['task_id'] . ' turn_id=' . gettype($turnId) . ' (' . __LINE__ . ')'); /* daemonTurnIdMissingLog: a turn/start result without a turn id silently wrote a null turn id to the task row */
        }
        $model = $this->captureModel($opt['result'] ?? null);
        $up = $this->db->prepare('UPDATE tasks SET turn_id = ?, model = COALESCE(?, model) WHERE id = ?');
        $up->execute([$turnId, $model, $opt['task_id']]);
    }

    public function isPermanentError($error)
    {
        $patterns = [
            'content_policy', 'content policy', 'policy violation', 'safety policy',
            'invalid_request', 'invalid request', 'invalid prompt', 'prompt is too long',
            'context_length', 'context length', 'model_not_found', 'model not found',
            'unauthorized', 'authentication', 'permission denied', 'not supported',
            'unsupported', 'invalid api key', 'quota exceeded for',
        ];
        $lower = strtolower((string) $error);
        foreach ($patterns as $pat) {
            if (strpos($lower, $pat) !== false) {
                return true;
            }
        }
        return false;
    }

    public function finishTask($opt)
    {
        /* daemonFinishTaskSafe: unknown workers must not pollute the worker table (workerStates would break) */
        $name = is_array($opt) && is_string($opt['worker'] ?? null) ? $opt['worker'] : '';
        if (!isset($this->workers[$name])) {
            $this->logger->debug($name . ' finish requested for unregistered worker kind=' . (is_array($opt) && is_string($opt['kind'] ?? null) ? $opt['kind'] : 'default') . ' (' . __LINE__ . ')'); /* daemonFinishTaskUnknownWorkerLog: a finish request naming a worker with no registered connection state was discarded with no trace, unlike the no-active-task case which leaves a trace */
            return;
        }
        $w = &$this->workers[$name];
        $id = $w['task_id'] ?? null;
        if ($id === null) {
            $this->logger->debug($name . ' finish requested with no active task kind=' . (is_string($opt['kind'] ?? null) ? $opt['kind'] : 'default') . ' (' . __LINE__ . ')'); /* daemonFinishTaskNoTaskLog: a finish for a worker with no active task (such as a stray or duplicate turn/completed) was discarded with no trace */
            return;
        }
        $opt['ok'] = ($opt['ok'] ?? false) === true;
        $opt['error'] = isset($opt['error']) && is_scalar($opt['error']) ? (string) $opt['error'] : null;
        if ($this->rateState === null || time() - $this->rateState['checked_epoch'] >= 60) {
            $this->nextRateCheck = min($this->nextRateCheck === 0 ? time() + 5 : $this->nextRateCheck, time() + 5);
        }
        $result = trim(implode("\n", $w['result_parts']));
        $kind = $opt['kind'] ?? ($opt['ok'] ? self::finish_completed : self::finish_turn_failed);
        $error = $opt['error'];
        if ($opt['ok'] && $result === '') {
            $opt['ok'] = false;
            $kind = self::finish_empty_result;
            $error = 'turn completed but result is empty (' . __LINE__ . ')';
        }
        $w['task_id'] = null;
        $w['task_started_epoch'] = null;
        $w['thread_id'] = null;
        $w['result_parts'] = [];
        if ($opt['ok']) {
            $balEnd = $this->rateState['credits_balance'] ?? null;
            $up = $this->db->prepare('UPDATE tasks SET status = ?, result = ?, error = NULL, finish_kind = ?, finished_at = ?, next_retry_at = NULL, provider = COALESCE(provider, ?), credits_balance_end = ?, credits_consumed = CASE WHEN credits_balance_start IS NOT NULL AND ? IS NOT NULL AND credits_balance_start > ? THEN credits_balance_start - ? WHEN credits_balance_start IS NOT NULL AND ? IS NOT NULL THEN 0 ELSE credits_consumed END WHERE id = ?');
            $up->execute([self::status_done, $result, self::finish_completed, $this->now(), 'codex', $balEnd, $balEnd, $balEnd, $balEnd, $balEnd, $id]);
            $this->notify(self::event_done, $this->taskRow($id));
            return;
        }
        if ($this->isPermanentError($error)) {
            $kind = self::finish_permanent_error;
        }
        $task = $this->taskRow($id);
        if ($task === false) {
            $this->logger->debug($name . ' finish task row missing; retry limits defaulted task=' . $id . ' kind=' . $kind . ' (' . __LINE__ . ')'); /* daemonFinishTaskRowMissingLog: when the task row had vanished, the retry decision silently fell back to the default attempt limits */
        }
        $attempts = $task === false ? self::max_attempts_default : $task['attempts'];
        $maxAttempts = $task === false ? self::max_attempts_default : $task['max_attempts'];
        if ($kind !== self::finish_permanent_error && $attempts < $maxAttempts) {
            $backoff = self::retry_backoff_base_sec * (1 << min(6, max(0, $attempts - 1))); /* daemonFinishTaskSafe: huge attempts must not shift-overflow to 0 */
            $up = $this->db->prepare('UPDATE tasks SET status = ?, result = ?, error = ?, last_error = ?, finish_kind = ?, next_retry_at = ?, finished_at = NULL WHERE id = ?');
            $up->execute([self::status_queued, $result === '' ? null : $result, $error, $error, $kind, $this->nowPlus($backoff), $id]);
            $this->logger->debug('task=' . $id . ' abnormal stop kind=' . $kind . ' attempt=' . $attempts . '/' . $maxAttempts . ' retry in ' . $backoff . 's');
            $this->notify(self::event_retry, $this->taskRow($id));
            return;
        }
        $up = $this->db->prepare('UPDATE tasks SET status = ?, result = ?, error = ?, last_error = ?, finish_kind = ?, finished_at = ?, next_retry_at = NULL WHERE id = ?');
        $up->execute([self::status_failed, $result === '' ? null : $result, $error, $error, $kind, $this->now(), $id]);
        $this->notify(self::event_failed, $this->taskRow($id));
    }

    public function loadRateConfig()
    {
        $config = [
            'threshold_credits_balance' => self::rate_limit_threshold_credits_balance_default,
            'check_interval_sec' => self::rate_limit_check_interval_sec,
            'resume_credits_balance' => self::rate_limit_resume_credits_balance_default,
            'report_start_used_percent' => self::rate_limit_report_start_used_percent_default,
            'report_step_percent' => self::rate_limit_report_step_percent_default,
            'slack_notify' => true,
        ];
        $text = is_link(self::rate_limit_config_path) ? false : @file_get_contents(self::rate_limit_config_path, false, null, 0, 65537); /*daemonTokenLinkSafe*/ /* daemonBoundedReads */
        if ($text !== false && strlen($text) <= 65536) {
            $data = $this->JSON_DECODE($text);
            if (is_array($data)) {
                foreach (array_keys($config) as $key) {
                    /* daemonBoundedReads: non-scalar config must not cast-warn */
                    if (isset($data[$key]) && is_scalar($data[$key])) {
                        $config[$key] = $data[$key];
                    } elseif (isset($data[$key])) {
                        $this->logger->debug('rate limit config value not scalar key=' . $key . ' type=' . gettype($data[$key]) . '; default kept (' . __LINE__ . ')'); /* daemonRateConfigValueSkipLog: a config key carrying an array or object value was silently ignored and the default kept, so a malformed config edit could change the effective thresholds with no trace */
                    }
                }
            } else {
                $this->logger->debug('rate limit config decode failed; defaults applied (' . __LINE__ . ')'); /* daemonRateConfigDecodeLog: a corrupt config silently reverted every threshold to defaults */
            }
        } elseif ($text !== false) {
            $this->logger->debug('rate limit config too large; defaults applied (' . __LINE__ . ')'); /* daemonRateConfigDecodeLog: an oversized config silently reverted every threshold to defaults */
        } elseif (is_link(self::rate_limit_config_path) || file_exists(self::rate_limit_config_path)) {
            $this->logger->debug('rate limit config unreadable; defaults applied (' . __LINE__ . ')'); /* daemonRateConfigDecodeLog: an unreadable config silently reverted every threshold to defaults */
        }
        /* daemonRateConfigSafe: non-finite/huge config must not pin safe-stop forever; "false" string must not enable Slack */
        $num = function ($v, $def, $lo, $hi) { return (is_numeric($v) && is_finite((float) $v)) ? max($lo, min($hi, (float) $v)) : $def; };
        $config['threshold_credits_balance'] = $num($config['threshold_credits_balance'], self::rate_limit_threshold_credits_balance_default, 0, 1000000000);
        $config['check_interval_sec'] = self::strictIntValue($num($config['check_interval_sec'], self::rate_limit_check_interval_sec, 10, 86400)); /* daemonAuxStrict */
        $config['resume_credits_balance'] = max($config['threshold_credits_balance'], $num($config['resume_credits_balance'], self::rate_limit_resume_credits_balance_default, 0, 1000000000));
        $config['report_start_used_percent'] = $num($config['report_start_used_percent'], self::rate_limit_report_start_used_percent_default, 0, 100);
        $config['report_step_percent'] = self::strictIntValue($num($config['report_step_percent'], self::rate_limit_report_step_percent_default, 1, 100)); /* daemonAuxStrict */
        $sn = $config['slack_notify'];
        $config['slack_notify'] = is_bool($sn) ? $sn : (is_string($sn) ? in_array(strtolower(trim($sn)), ['true', '1', 'on', 'yes'], true) : ((is_numeric($sn) && is_finite((float) $sn)) ? (float) $sn != 0.0 : true)); /* daemonBoolFiniteSafe: 1e999 must not enable Slack */
        return $config;
    }

    public function checkRateLimit()
    {
        clearstatcache(true, self::rate_limit_config_path);
        $mtime = @filemtime(self::rate_limit_config_path) ?: 0;
        if ($mtime !== $this->rateConfigMtime) {
            $this->rateConfigMtime = $mtime;
            $this->rateConfig = $this->loadRateConfig();
            $this->logger->debug('rate limit config reloaded threshold_credits=' . $this->rateConfig['threshold_credits_balance'] . ' resume_credits=' . $this->rateConfig['resume_credits_balance'] . ' interval=' . $this->rateConfig['check_interval_sec'] . 's');
            $this->nextRateCheck = 0;
            if ($this->rateState !== null) {
                $this->evaluateRateLimit();
            }
        }
        if (time() < $this->nextRateCheck) {
            return;
        }
        foreach (array_keys($this->workers) as $name) {
            $w = $this->workers[$name];
            if ($w['sock'] !== null && $w['ready']) {
                $this->nextRateCheck = time() + $this->rateConfig['check_interval_sec'];
                $this->rpc($name, [
                    'method' => self::method_account_rate_limits_read,
                    'params' => new stdClass(),
                    'on_result' => 'onRateLimits',
                    'task_id' => null,
                ]);
                return;
            }
        }
        $this->nextRateCheck = time() + 10;
    }

    public function onRateLimits($opt)
    {
        /* daemonRateLimitsTypeSafe: malformed worker payloads must not TypeError or cast arrays to numbers */
        $result = is_array($opt['result'] ?? null) ? $opt['result'] : [];
        $limits = is_array($result['rateLimits'] ?? null) ? $result['rateLimits'] : [];
        $primary = is_array($limits['primary'] ?? null) ? $limits['primary'] : [];
        if (!isset($primary['usedPercent']) || !is_numeric($primary['usedPercent']) || !is_finite((float) $primary['usedPercent'])) {
            $this->onRateLimitError(['worker' => $opt['worker'], 'error' => 'usedPercent missing in rateLimits response (' . __LINE__ . ')']);
            return;
        }
        $used = max(0.0, min(100.0, (float) $primary['usedPercent']));
        $creditsRaw = is_array($limits['credits'] ?? null) ? ($limits['credits']['balance'] ?? null) : null;
        $resetsRaw = $primary['resetsAt'] ?? null;
        $windowRaw = $primary['windowDurationMins'] ?? null;
        $resetCreditsRaw = is_array($result['rateLimitResetCredits'] ?? null) ? ($result['rateLimitResetCredits']['availableCount'] ?? null) : null;
        $fieldBounds = ['credits' => [$creditsRaw, 0, 1.0e12], 'resetsAt' => [$resetsRaw, 0, 4102444800], 'windowDurationMins' => [$windowRaw, 0, 52560000], 'resetCredits' => [$resetCreditsRaw, 0, 1000000]];
        foreach ($fieldBounds as $field => $fb) {
            $raw = $fb[0];
            if ($raw !== null && !(is_numeric($raw) && is_finite((float) $raw) && (float) $raw >= $fb[1] && (float) $raw <= $fb[2]) && !isset($this->rateFieldInvalidSeen[$field])) {
                $this->rateFieldInvalidSeen[$field] = true;
                $this->logger->debug('rate limit field invalid field=' . $field . ' type=' . gettype($raw) . '; stored as null (first occurrence per field) (' . __LINE__ . ')'); /* daemonRateLimitsFieldInvalidLog: an optional rate-limit field that was present but failed validation was silently stored as null, indistinguishable from a field the app-server never sent */
            }
        }
        $prevRate = $this->rateState;
        $this->rateState = [
            'checked_at' => $this->now(),
            'checked_epoch' => time(),
            'used_percent' => $used,
            'remaining_percent' => max(0, 100 - $used),
            'window_duration_mins' => (is_numeric($windowRaw) && is_finite((float) $windowRaw) && (float) $windowRaw >= 0 && (float) $windowRaw <= 52560000) ? (int) $windowRaw : null, /* daemonRateCastOverflowSafe */ /* daemonRateLimitsTypeSafe daemonRateNonNegative */
            'resets_at' => (is_numeric($resetsRaw) && is_finite((float) $resetsRaw) && (float) $resetsRaw >= 0 && (float) $resetsRaw <= 4102444800) ? date('Y-m-d H:i:s', (int) $resetsRaw) : null, /* daemonResetNonNegative: negative reset epoch is corrupt */
            'resets_at_epoch' => (is_numeric($resetsRaw) && is_finite((float) $resetsRaw) && (float) $resetsRaw >= 0 && (float) $resetsRaw <= 4102444800) ? (int) $resetsRaw : null, /* daemonResetNonNegative */
            'credits_balance' => (is_numeric($creditsRaw) && is_finite((float) $creditsRaw) && (float) $creditsRaw >= 0 && (float) $creditsRaw <= 1.0e12) ? (float) $creditsRaw : null, /* daemonRateCastOverflowSafe: absurd balance must not drive safe-stop/credit log */ /* daemonRateNonNegative: negative balance is corrupt, not a safe-stop trigger value */
            'reset_credits_available' => (is_numeric($resetCreditsRaw) && is_finite((float) $resetCreditsRaw) && (float) $resetCreditsRaw >= 0 && (float) $resetCreditsRaw <= 1000000) ? (int) $resetCreditsRaw : null, /* daemonRateCastOverflowSafe */ /* daemonRateNonNegative */
            'threshold_credits_balance' => $this->rateConfig['threshold_credits_balance'],
            'resume_credits_balance' => $this->rateConfig['resume_credits_balance'],
            'last_error' => null,
        ];
        $this->logger->debug('rate limit remaining=' . $this->rateState['remaining_percent'] . '% used=' . $used . '% credits=' . ($this->rateState['credits_balance'] ?? '-') . ' threshold_credits=' . $this->rateConfig['threshold_credits_balance']);
        $this->evaluateRateLimit();
        $this->recordCreditLog('codex', null, $this->rateState['credits_balance'], $used, $this->rateState['remaining_percent'], $this->rateState['reset_credits_available'], 'rate_limit_check');
        $keys = ['used_percent', 'remaining_percent', 'credits_balance', 'reset_credits_available', 'resets_at_epoch', 'window_duration_mins'];
        $changed = $prevRate === null;
        if (!$changed) {
            foreach ($keys as $k) {
                if (($prevRate[$k] ?? null) !== ($this->rateState[$k] ?? null)) { $changed = true; break; }
            }
        }
        if ($changed) {
            $this->broadcastRateEvent('rate_limit.updated');
        }
    }


    // Provider/model-agnostic consumption log (Codex now; FAL etc. later
    // write the same shape: provider, model, credits_balance/consumed).
    public function recordCreditLog($provider, $model, $balance, $usedPercent, $remainingPercent, $resetCredits, $source, $taskId = null)
    {
        try {
            $prev = $this->db->prepare('SELECT credits_balance FROM credit_log WHERE provider = ? AND credits_balance IS NOT NULL ORDER BY id DESC LIMIT 1');
            $prev->execute([$provider]);
            $prevBal = $prev->fetchColumn();
            $consumed = null; $delta = null;
            $balOk = is_numeric($balance) && is_finite((float) $balance) && (float) $balance >= 0 && (float) $balance <= 1.0e12; /* creditLogFiniteCap */
            if (!$balOk) $balance = null;
            $prevOk = $prevBal !== false && $prevBal !== null && is_numeric($prevBal) && is_finite((float) $prevBal) && (float) $prevBal >= 0 && (float) $prevBal <= 1.0e12; /* creditLogFiniteCap: tampered '1e999' prev must not yield INF consumed */
            if ($balance !== null && $prevOk) {
                $delta = (float) $balance - (float) $prevBal;
                $consumed = $delta < 0 ? -$delta : 0.0;
            }
            $st = $this->db->prepare('INSERT INTO credit_log(recorded_at, provider, model, credits_balance, credits_delta, credits_consumed, used_percent, remaining_percent, reset_credits_available, source, task_id) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
            $st->execute([$this->now(), $provider, $model, $balance, $delta, $consumed, $usedPercent, $remainingPercent, $resetCredits, $source, $taskId]);
        } catch (Throwable $e) {
            $this->logger->debug('credit_log insert failed: ' . $e->getMessage() . ' (' . __LINE__ . ')');
        }
    }

    public function captureModel($result, $depth = 0)
    {
        if (!is_array($result) || $depth > 8) return null; /* captureModelDepthSafe */
        foreach (['model', 'modelId', 'model_id'] as $k) {
            if (!empty($result[$k]) && is_string($result[$k])) return substr($result[$k], 0, 120);
        }
        foreach (['thread', 'turn'] as $k) {
            if (isset($result[$k]) && is_array($result[$k])) {
                $m = $this->captureModel($result[$k], $depth + 1); /* captureModelDepthSafe */
                if ($m !== null) return $m;
            }
        }
        return null;
    }

    public function onRateLimitError($opt)
    {
        $this->logger->debug('rate limit read failed worker=' . $opt['worker'] . ' error=' . $opt['error'] . ' (keeping previous state)');
        if ($this->rateState !== null) {
            $this->rateState['last_error'] = $opt['error'];
            $this->writeRateState();
        }
        $this->nextRateCheck = min($this->nextRateCheck, time() + 60);
    }

    public function evaluateRateLimit()
    {
        if ($this->rateState === null) {
            return;
        }
        $used = $this->rateState['used_percent'];
        $credits = $this->rateState['credits_balance'] ?? null;
        $threshold = $this->rateConfig['threshold_credits_balance'];
        $resumeThreshold = $this->rateConfig['resume_credits_balance'];
        $this->rateState['threshold_credits_balance'] = $threshold;
        $this->rateState['resume_credits_balance'] = $resumeThreshold;
        unset($this->rateState['threshold_used_percent']);
        if ($credits === null) {
            $this->logger->debug('rate limit credits balance unknown; keeping safe_stop=' . ($this->safeStop ? 'yes' : 'no'));
        } elseif (!$this->safeStop && $credits <= $threshold) {
            $this->safeStop = true;
            $this->safeStopNotified = false;
            $this->logger->debug('rate limit safe stop: credits=' . $credits . ' <= threshold_credits=' . $threshold . ', stop assigning new tasks');
        } elseif ($this->safeStop && $credits > $resumeThreshold) {
            $this->safeStop = false;
            $this->safeStopNotified = false;
            $this->logger->debug('rate limit recovered: credits=' . $credits . ' > resume_credits=' . $resumeThreshold . ', resume assigning');
            $this->notifySlack('MAGI再開: Codexクレジット残高が' . number_format($credits) . '（再開閾値' . number_format($resumeThreshold) . '超）に回復したため、タスク割当を自動再開しました。');
            $this->broadcastRateEvent('rate_limit.resumed');
        }
        $this->reportUsageStep($used);
        $this->writeRateState();
    }

    public function reportUsageStep($used)
    {
        $start = $this->rateConfig['report_start_used_percent'];
        $step = $this->rateConfig['report_step_percent'];
        if ($used <= $start) {
            $this->lastReportedPercent = null;
            return;
        }
        $level = self::strictIntValue(floor(($used - $start) / $step)); /* daemonAuxStrict */
        if ($level < 1) {
            return;
        }
        $reportPercent = self::strictIntValue($start + $level * $step); /* daemonAuxStrict */
        if ($this->lastReportedPercent !== null && $reportPercent <= $this->lastReportedPercent) {
            return;
        }
        $remaining = 100 - $reportPercent;
        if ($this->notifySlack('Codex使用率 ' . $reportPercent . '%（残り' . $remaining . '%）')) {
            $this->lastReportedPercent = $reportPercent;
            $this->logger->debug('rate limit usage reported used=' . $used . '% report=' . $reportPercent . '%');
        }
    }

    public function updateSafeStopPhase()
    {
        if (!$this->safeStop || $this->safeStopNotified) {
            return;
        }
        foreach ($this->workers as $w) {
            if ($w['task_id'] !== null) {
                return;
            }
        }
        $running = self::strictIntValue($this->db->query("SELECT COUNT(*) FROM tasks WHERE status = 'running'")->fetchColumn()); /* daemonAuxStrict */
        if ($running > 0) {
            return;
        }
        $this->safeStopNotified = true;
        $credits = $this->rateState['credits_balance'] ?? null;
        $threshold = $this->rateConfig['threshold_credits_balance'];
        $resumeThreshold = $this->rateConfig['resume_credits_balance'];
        $this->logger->debug('rate limit safe stop complete: all running tasks finished, credits=' . ($credits ?? '-'));
        $this->notifySlack('MAGI安全停止: Codexクレジット残高が' . ($credits === null ? '不明' : number_format($credits)) . 'となり閾値' . number_format($threshold) . '以下になったため、新規タスクの割当を停止しました。実行中タスクは完了済み、queuedは保持しています。残高が' . number_format($resumeThreshold) . 'を超えたら自動再開します。完全リセットの判断はお任せします。');
        $this->broadcastRateEvent('rate_limit.safe_stop');
        $this->writeRateState();
    }

    public function broadcastRateEvent($event)
    {
        $msg = $this->JSON_ENCODE(['event' => $event, 'rate_limit' => $this->rateState, 'safe_stop' => $this->safeStop, 'spa_version' => $this->spaVersion]);
        if (!is_string($msg)) {
            $this->logger->debug('rate event encode failed event=' . $event . ' (' . __LINE__ . ')'); /* daemonRateEventEncodeLog: a failed encode was broadcast as empty frames with no trace */
        }
        foreach ($this->clients as $c) {
            if ($c['handshaken']) {
                $this->wsSend($c['sock'], $msg, false);
            }
        }
    }

    public function writeRateState()
    {
        if ($this->rateState === null) {
            return;
        }
        $phase = 'normal';
        if ($this->safeStop) {
            $phase = $this->safeStopNotified ? 'stopped' : 'draining';
        }
        $state = $this->rateState;
        $state['safe_stop'] = $this->safeStop;
        $state['phase'] = $phase;
        $state['report_start_used_percent'] = $this->rateConfig['report_start_used_percent'];
        $state['last_reported_percent'] = $this->lastReportedPercent;
        /* daemonBoundedReads: verified write, partial state must not persist */
        $stateJson = $this->JSON_ENCODE($state);
        if (is_string($stateJson)) {
            $stateBytes = $stateJson . "\n";
            /* daemonRateStateAtomic: temp+rename so readers never see a partial state
               (partial JSON read as corrupt -> spurious safe-stop) and a planted
               symlink at the state path is replaced, not followed */
            $rateTmp = @tempnam(dirname(self::rate_limit_state_path), '.rate-');
            /* rateStateReadable: tempnam is 0600; WebUI/scheduler run as www-data and
               an unreadable state is treated as unknown -> spurious safe-stop (409 on
               every chat send). State holds no secret (quota numbers shown in UI). */
            $rateOk = $rateTmp !== false && dirname($rateTmp) === dirname(self::rate_limit_state_path)
                && @file_put_contents($rateTmp, $stateBytes) === strlen($stateBytes)
                && @chmod($rateTmp, 0644)
                && @rename($rateTmp, self::rate_limit_state_path);
            if (!$rateOk) {
                if ($rateTmp !== false) @unlink($rateTmp);
                $this->logger->debug('rate limit state write failed (' . __LINE__ . ')');
            }
        } else {
            $this->logger->debug('rate limit state encode failed (' . __LINE__ . ')'); /* daemonRateStateEncodeLog: a failed encode skipped the state write entirely with no trace */
        }
    }

    public function notifySlack($text)
    {
        if (!$this->rateConfig['slack_notify']) {
            $this->logger->debug('slack notify skipped (disabled in config): ' . $text);
            return true;
        }
        /* daemonBoundedReads: bounded token, no header injection via newlines */
        $tokenRaw = is_link(self::slack_token_path) ? false : @file_get_contents(self::slack_token_path, false, null, 0, 8193); /*daemonTokenLinkSafe*/
        if ($tokenRaw !== false && strlen($tokenRaw) > 8192) $this->logger->debug('slack notify failed: token file too large (' . __LINE__ . ')'); /* daemonSlackTokenOversizeLog: a token file over the read bound was blanked and surfaced as 'token file unreadable' even though the file exists */
        $token = ($tokenRaw === false || strlen($tokenRaw) > 8192) ? '' : trim($tokenRaw);
        if ($token !== '' && !preg_match('/^[A-Za-z0-9._-]+$/', $token)) { $this->logger->debug('slack notify failed: token content has invalid characters (' . __LINE__ . ')'); /* daemonSlackTokenInvalidLog: a readable token whose content has invalid characters was blanked and surfaced as 'token file unreadable' */ $token = ''; }
        if ($token === '' && $tokenRaw !== false && strlen($tokenRaw) <= 8192 && trim($tokenRaw) === '') {
            $this->logger->debug('slack notify failed: token file empty (' . __LINE__ . ')'); /* daemonSlackTokenEmptyLog: an existing but empty (whitespace-only) token file surfaced as 'token file unreadable' */
        }
        if ($token === '') {
            $this->logger->debug('slack notify failed: token file unreadable (' . __LINE__ . ')');
            return false;
        }
        $slackBody = $this->JSON_ENCODE(['channel' => self::slack_channel_id, 'text' => $text]);
        if (!is_string($slackBody)) {
            $this->logger->debug('slack notify encode failed (' . __LINE__ . ')'); /* daemonSlackEncodeLog: a failed encode was sent as an empty body and surfaced only as a generic slack failure */
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAuthorization: Bearer " . $token . "\r\n",
                'content' => $slackBody,
                'timeout' => 5,
                'ignore_errors' => true,
            ],
        ]);
        $resp = @file_get_contents('https://slack.com/api/chat.postMessage', false, $context, 0, 1048577); /* daemonBoundedReads */
        $slackRespOversize = ($resp !== false && strlen($resp) > 1048576);
        if ($slackRespOversize) $resp = false;
        $data = $resp === false ? null : $this->JSON_DECODE($resp);
        if (is_array($data) && ($data['ok'] ?? false) === true) { /* daemonSlackOkStrict: "false" string is not success */
            $this->logger->debug('slack notified: ' . $text);
            return true;
        }
        if ($slackRespOversize) {
            $this->logger->debug('slack notify failed: response too large (' . __LINE__ . ')'); /* daemonSlackOversizeLog: an oversized response was coerced to false and surfaced as 'no response', indistinguishable from a transport failure */
        } elseif ($resp === false) {
            $this->logger->debug('slack notify failed: transport error, no response received (' . __LINE__ . ')'); /* daemonSlackTransportLog: a transport failure and an undecodable response both surfaced as 'no response' */
        } elseif (!is_array($data)) {
            $this->logger->debug('slack notify failed: response undecodable len=' . strlen($resp) . ' (' . __LINE__ . ')'); /* daemonSlackDecodeLog: a received but undecodable response surfaced as 'no response', indistinguishable from a transport failure */
        } elseif (!is_scalar($data['error'] ?? null)) {
            $this->logger->debug('slack notify failed: response received but ok is not true and no error field, ok_type=' . gettype($data['ok'] ?? null) . ' (' . __LINE__ . ')'); /* daemonSlackNoErrorFieldLog: a decodable response whose ok was not true but which carried no usable error field fell through to the 'no response' label even though a response was received */
        }
        $err = is_array($data) && is_scalar($data['error'] ?? null) ? (string) $data['error'] : 'no response'; /* daemonTokenSlackSafe */
        $this->logger->debug('slack notify failed: ' . str_replace(["\r", "\n"], ' ', $err) . ' (' . __LINE__ . ')');
        return false;
    }

    public function recoverRunningTasks()
    {
        $rows = $this->db->query("SELECT id, attempts, max_attempts FROM tasks WHERE status = 'running'")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            /* daemonRecoverStrictInt: tampered '1.9'/'1e999' must not cast to 1 in retry decision */
            $si = function ($v, $d) { if (is_int($v)) return $v; if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= 9007199254740991) return (int) $v; if (is_string($v) && preg_match('/^-?[0-9]{1,15}$/', trim($v))) return (int) trim($v); return $d; };
            $id = $si($row['id'], 0);
            if ($id <= 0) {
                $this->logger->debug('recovery row with unusable id skipped; row left in running state (' . __LINE__ . ')'); /* daemonRecoverIdInvalidLog: a running row whose id failed the strict conversion fell into the generic branch, where the update matched nothing and the log misleadingly reported task 0 as failed */
            }
            $error = 'daemon restarted while task was running (' . __LINE__ . ')';
            $attSi = $si($row['attempts'], 1);
            $maxSi = $si($row['max_attempts'], 3);
            $attempts = max(1, $attSi);
            $maxAttempts = max(1, $maxSi);
            foreach ([['attempts', $row['attempts'], $attSi, $attempts], ['max_attempts', $row['max_attempts'], $maxSi, $maxAttempts]] as $f) {
                $clean = is_int($f[1]) || (is_float($f[1]) && is_finite($f[1]) && floor($f[1]) === $f[1] && abs($f[1]) <= 9007199254740991) || (is_string($f[1]) && preg_match('/^-?[0-9]{1,15}$/', trim($f[1])));
                if ($clean && $f[2] === $f[3]) {
                    continue;
                }
                $reason = $clean ? 'clamped' : 'invalid';
                $key = $f[0] . ':' . $reason . ':' . gettype($f[1]) . ':' . (is_scalar($f[1]) ? substr((string) $f[1], 0, 32) : '');
                if (!isset($this->recoverFallbackSeen[$key])) {
                    $this->recoverFallbackSeen[$key] = true;
                    $this->logger->debug('recovery row attempts value fell back field=' . $f[0] . ' reason=' . $reason . ' raw=' . gettype($f[1]) . ':' . (is_scalar($f[1]) ? substr((string) $f[1], 0, 32) : '') . ' used=' . $f[3] . ' task=' . $id . ' (first occurrence per field/value) (' . __LINE__ . ')'); /* daemonRecoverAttemptsFallbackLog: a recovered row whose attempts or max_attempts failed the strict conversion was silently defaulted or clamped, which can flip the retry-vs-fail decision after a daemon restart with no trace */
                }
            }
            if ($id > 0 && $attempts < $maxAttempts) {
                $backoff = self::retry_backoff_base_sec * (1 << min(6, max(0, $attempts - 1))); /* daemonFinishTaskSafe: huge attempts must not shift-overflow to 0 */
                $up = $this->db->prepare('UPDATE tasks SET status = ?, attempts = ?, error = ?, last_error = ?, finish_kind = ?, next_retry_at = ?, finished_at = NULL WHERE id = ?');
                $up->execute([self::status_queued, $attempts, $error, $error, self::finish_daemon_restart, $this->nowPlus($backoff), $id]);
                $this->logger->debug('task=' . $id . ' recovered after daemon restart, retry in ' . $backoff . 's');
            } else {
                $up = $this->db->prepare('UPDATE tasks SET status = ?, error = ?, last_error = ?, finish_kind = ?, finished_at = ?, next_retry_at = NULL WHERE id = ?');
                $up->execute([self::status_failed, $error, $error, self::finish_daemon_restart, $this->now(), $id]);
                $this->logger->debug('task=' . $id . ' failed after daemon restart, attempts exhausted');
            }
        }
    }

    public function checkTaskTimeouts()
    {
        foreach (array_keys($this->workers) as $name) {
            $w = &$this->workers[$name];
            if ($w['task_id'] === null || $w['task_started_epoch'] === null) {
                continue;
            }
            if (time() - $w['task_started_epoch'] < self::task_timeout_sec) {
                continue;
            }
            $this->logger->debug($name . ' task timeout task=' . $w['task_id']);
            $this->finishTask(['worker' => $name, 'ok' => false, 'kind' => self::finish_timeout, 'error' => 'task timeout after ' . self::task_timeout_sec . 's (' . __LINE__ . ')']);
            if ($w['sock'] !== null) {
                fclose($w['sock']);
                $w['sock'] = null;
            }
            /* localWorkerTimeout: no persistent connection to re-establish, so
               the local slot stays eligible and next_retry alone gates it */
            $w['ready'] = ($w['kind'] ?? '') === self::local_worker_kind ? true : false;
            $w['next_retry'] = time() + 5;
            $w['pending'] = [];
        }
    }

    public function readWorker($name)
    {
        $w = &$this->workers[$name];
        $data = fread($w['sock'], 65536);
        if ($data === false || ($data === '' && feof($w['sock']))) {
            fclose($w['sock']);
            $w['sock'] = null;
            $w['ready'] = false;
            $w['next_retry'] = time() + 5;
            $this->logger->debug($name . ' disconnect reason=' . ($data === false ? 'read_error' : 'eof') . ' (' . __LINE__ . ')'); /* daemonWorkerDisconnectReasonLog: a fread failure and a clean EOF both collapsed into the same 'disconnected' line, so a broken worker connection could not be told apart from a worker that simply closed */
            $this->logger->debug($name . ' disconnected');
            if ($w['task_id'] !== null) {
                $this->finishTask(['worker' => $name, 'ok' => false, 'kind' => self::finish_worker_disconnected, 'error' => 'worker disconnected (' . __LINE__ . ')']);
            }
            return;
        }
        $w['buf'] .= $data;
        if (strlen($w['buf']) > 33554432) {
            $this->logger->debug($name . ' worker receive buffer too large len=' . strlen($w['buf']) . '; dropping connection (' . __LINE__ . ')'); /* daemonWorkerBufOversizeLog: an oversized worker receive buffer closed the connection with no debug trace; only a running task's finish error hinted at it */
            fclose($w['sock']);
            $w['sock'] = null;
            $w['ready'] = false;
            $w['next_retry'] = time() + 5;
            $w['buf'] = '';
            $w['frag'] = '';
            if ($w['task_id'] !== null) {
                $this->finishTask(['worker' => $name, 'ok' => false, 'kind' => self::finish_worker_disconnected, 'error' => 'worker frame too large (' . __LINE__ . ')']);
            }
            return;
        }
        while (true) {
            $frame = $this->wsParse($w['buf'], 16777216);
            if ($frame === false) {
                $this->logger->debug($name . ' worker frame parse failed; dropping connection (' . __LINE__ . ')'); /* daemonWorkerFrameParseDropLog: a worker frame that exceeded the parse cap or was malformed closed the connection with no debug trace when no task was running */
                fclose($w['sock']);
                $w['sock'] = null;
                $w['ready'] = false;
                $w['next_retry'] = time() + 5;
                $w['buf'] = '';
                $w['frag'] = '';
                if ($w['task_id'] !== null) {
                    $this->finishTask(['worker' => $name, 'ok' => false, 'kind' => self::finish_worker_disconnected, 'error' => 'worker frame too large (' . __LINE__ . ')']);
                }
                return;
            }
            if ($frame === null) {
                break;
            }
            if (strlen($w['buf']) >= 2 && (ord($w['buf'][1]) & 0x80) !== 0) {
                $this->logger->debug($name . ' masked frame from server-side peer rejected opcode=' . $frame['opcode'] . ' len=' . strlen($frame['payload']) . '; dropping connection (' . __LINE__ . ')'); /* daemonWorkerMaskedFrameRejectLog: a frame from a worker app-server (the server side of a daemon-initiated connection) arrived masked, which RFC 6455 forbids for server-to-client frames; the connection is now dropped with the standard disconnect sequence instead of unmasking and processing the frame */
                fclose($w['sock']);
                $w['sock'] = null;
                $w['ready'] = false;
                $w['next_retry'] = time() + 5;
                $w['buf'] = '';
                $w['frag'] = '';
                if ($w['task_id'] !== null) {
                    $this->finishTask(['worker' => $name, 'ok' => false, 'kind' => self::finish_worker_disconnected, 'error' => 'worker masked frame (' . __LINE__ . ')']);
                }
                return;
            }
            $w['buf'] = $frame['rest'];
            if ($frame['opcode'] === 9) {
                $this->wsSendRaw($w['sock'], $frame['payload'], 10, true);
                continue;
            }
            if ($frame['opcode'] === 8) {
                $this->logger->debug($name . ' close frame received; dropping connection (' . __LINE__ . ')'); /* daemonWorkerCloseFrameLog: a worker close frame was silently swallowed and the connection carried on, stranding any partially accumulated fragment into the next message; the connection is now dropped like the client side, which also clears the fragment buffer */
                fclose($w['sock']);
                $w['sock'] = null;
                $w['ready'] = false;
                $w['next_retry'] = time() + 5;
                $w['buf'] = '';
                $w['frag'] = '';
                if ($w['task_id'] !== null) {
                    $this->finishTask(['worker' => $name, 'ok' => false, 'kind' => self::finish_worker_disconnected, 'error' => 'worker closed connection (' . __LINE__ . ')']);
                }
                return;
            }
            if ($frame['opcode'] !== 0 && $frame['opcode'] !== 1 && !isset($this->nonTextFrameSeen[$frame['opcode']])) {
                $this->nonTextFrameSeen[$frame['opcode']] = true;
                $this->logger->debug($name . ' non-text frame appended to fragment opcode=' . $frame['opcode'] . ' len=' . strlen($frame['payload']) . ' fin=' . ($frame['fin'] ? '1' : '0') . ' (first occurrence per opcode) (' . __LINE__ . ')'); /* daemonWorkerNonTextFrameLog: a frame that was neither text nor continuation (binary, pong or a reserved opcode) had its payload appended to the fragment buffer like text, so the mixed content later failed JSON decoding and collapsed into the single undecodable-message line with no hint that a non-text frame had polluted the stream */
            }
            if ($frame['opcode'] === 0 && $w['frag'] === '' && !isset($this->workerFragAnomalySeen[$name . ':orphan_cont'])) {
                $this->workerFragAnomalySeen[$name . ':orphan_cont'] = true;
                $this->logger->debug($name . ' continuation frame with no fragmented message in progress len=' . strlen($frame['payload']) . ' fin=' . ($frame['fin'] ? '1' : '0') . ' (first occurrence per worker) (' . __LINE__ . ')'); /* daemonWorkerOrphanContinuationLog: a continuation frame arrived while no fragmented message was in progress, so its payload silently became the start of a new message; a peer breaking the fragmentation rules was indistinguishable from a normal sender */
            }
            if (($frame['opcode'] === 1 || $frame['opcode'] === 2) && $w['frag'] !== '' && !isset($this->workerFragAnomalySeen[$name . ':interleave'])) {
                $this->workerFragAnomalySeen[$name . ':interleave'] = true;
                $this->logger->debug($name . ' new data frame while fragmented message incomplete opcode=' . $frame['opcode'] . ' frag_len=' . strlen($w['frag']) . ' (first occurrence per worker) (' . __LINE__ . ')'); /* daemonWorkerInterleavedDataLog: a new data frame arrived before the previous fragmented message completed, so its payload was silently appended to the unfinished fragment and the two messages were mixed with no trace */
            }
            $w['frag'] .= $frame['payload'];
            if (strlen($w['frag']) > 33554432) {
                $this->logger->debug($name . ' worker fragment too large len=' . strlen($w['frag']) . '; dropping connection (' . __LINE__ . ')'); /* daemonWorkerFragOversizeLog: an oversized fragmented worker message closed the connection with no debug trace when no task was running */
                fclose($w['sock']);
                $w['sock'] = null;
                $w['ready'] = false;
                $w['next_retry'] = time() + 5;
                $w['buf'] = '';
                $w['frag'] = '';
                if ($w['task_id'] !== null) {
                    $this->finishTask(['worker' => $name, 'ok' => false, 'kind' => self::finish_worker_disconnected, 'error' => 'worker frame too large (' . __LINE__ . ')']);
                }
                return;
            }
            if (!$frame['fin']) {
                continue;
            }
            $text = $w['frag'];
            $w['frag'] = '';
            $this->handleWorkerMessage($name, $text);
            if (!isset($this->workers[$name]) || $this->workers[$name]['sock'] === null) {
                break;
            }
        }
    }

    public function handleWorkerMessage($name, $text)
    {
        $msg = $this->JSON_DECODE($text);
        if (!is_array($msg)) {
            $this->logger->debug($name . ' undecodable worker message dropped len=' . strlen($text) . ' (' . __LINE__ . ')'); /* daemonWorkerDecodeLog: an undecodable worker message was dropped with no trace */
            return;
        }
        if (!isset($this->workers[$name])) {
            $this->logger->debug($name . ' message from unregistered worker dropped len=' . strlen($text) . ' (' . __LINE__ . ')'); /* daemonWorkerUnknownSenderLog: a message from a worker with no registered connection was discarded with no trace */
            return;
        }
        $w = &$this->workers[$name];
        /* daemonWorkerMsgTypeSafe: array id/method/params must not TypeError the daemon */
        $msgId = $msg['id'] ?? null;
        if ((is_int($msgId) || is_string($msgId)) && isset($w['pending'][$msgId]) && !isset($msg['method'])) {
            $pending = $w['pending'][$msgId];
            unset($w['pending'][$msgId]);
            if (isset($msg['error'])) {
                $errMsg = is_array($msg['error']) && is_scalar($msg['error']['message'] ?? null) ? (string) $msg['error']['message'] : 'rpc error'; /* daemonWorkerMsgTypeSafe */
                $this->logger->debug($name . ' rpc error ' . $pending['method'] . ': ' . $errMsg);
                if ($pending['method'] === self::method_account_rate_limits_read) {
                    $this->onRateLimitError(['worker' => $name, 'error' => $errMsg]);
                }
                if ($pending['task_id'] !== null) {
                    $this->finishTask(['worker' => $name, 'ok' => false, 'kind' => self::finish_rpc_error, 'error' => $errMsg . ' (' . __LINE__ . ')']);
                }
                return;
            }
            if (!array_key_exists('result', $msg)) {
                $this->logger->debug($name . ' rpc response result missing method=' . $pending['method'] . ' id=' . $msgId . '; empty result passed to handler (' . __LINE__ . ')'); /* daemonPendingResultLog: a response with no result key was silently collapsed to an empty array, so a protocol violation was indistinguishable from a legitimate empty result */
            } elseif ($msg['result'] === null) {
                $this->logger->debug($name . ' rpc response result null method=' . $pending['method'] . ' id=' . $msgId . '; empty result passed to handler (' . __LINE__ . ')'); /* daemonPendingResultLog: a null result was silently collapsed to an empty array by the null-coalescing fallback */
            } elseif (!is_array($msg['result'])) {
                $this->logger->debug($name . ' rpc response result not array method=' . $pending['method'] . ' id=' . $msgId . ' result=' . gettype($msg['result']) . ' (' . __LINE__ . ')'); /* daemonPendingResultLog: a non-array result was passed to the handler untouched, where every nested read silently fell back to null or defaults */
            }
            $fn = $pending['on_result'];
            $this->$fn(['worker' => $name, 'task_id' => $pending['task_id'], 'result' => $msg['result'] ?? []]);
            return;
        }
        if ((is_int($msgId) || is_string($msgId)) && isset($msg['method'])) {
            $this->logger->debug($name . ' server request ' . (is_scalar($msg['method']) ? (string) $msg['method'] : '?') . ' declined'); /* daemonWorkerMsgTypeSafe */
            if (isset($w['pending'][$msgId])) {
                $this->logger->debug($name . ' server request id matches pending rpc method=' . $w['pending'][$msgId]['method'] . ' id=' . $msgId . '; pending left unresolved (' . __LINE__ . ')'); /* daemonServerRequestPendingLog: a message carrying both a pending-matching id and a method was handled purely as a server request, so the pending rpc never resolved and its caller silently stalled */
            }
            $resp = ['jsonrpc' => '2.0', 'id' => $msgId, 'result' => ['decision' => 'decline']];
            $respMsg = $this->JSON_ENCODE($resp);
            if (!is_string($respMsg)) {
                $this->logger->debug($name . ' decline response encode failed id=' . $msgId . ' (' . __LINE__ . ')'); /* daemonDeclineEncodeLog: a failed encode was framed as an empty payload and the worker never received the decline decision */
            }
            $this->wsSend($w['sock'], $respMsg, true);
            return;
        }
        $method = is_string($msg['method'] ?? null) ? $msg['method'] : ''; /* daemonWorkerMsgTypeSafe */
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        switch ($method) {
            case self::method_item_completed:
                $itemRaw = $params['item'] ?? null;
                $item = is_array($itemRaw) ? $itemRaw : [];
                $itemType = $item['type'] ?? null;
                if (is_array($itemRaw) && $itemType === 'agentMessage' && is_string($item['text'] ?? null)) {
                    if ($w['task_id'] === null) {
                        $this->logger->debug($name . ' item/completed agentMessage with no active task; parts are discarded at the next dispatch (' . __LINE__ . ')'); /* daemonItemOrphanLog: an agentMessage that completed while no task was running (such as one arriving after turn/completed) was collected into a buffer that is silently reset, losing the text */
                    }
                    $w['result_parts'][] = $item['text'];
                } elseif (!is_array($itemRaw)) {
                    $this->logger->debug($name . ' item/completed dropped reason=item_not_array item=' . gettype($itemRaw) . ' (' . __LINE__ . ')'); /* daemonItemCompletedDropLog: an item/completed whose item was missing or not an object was discarded with no trace */
                } elseif ($itemType === 'agentMessage') {
                    $this->logger->debug($name . ' item/completed dropped reason=text_not_string text=' . gettype($item['text'] ?? null) . ' (' . __LINE__ . ')'); /* daemonItemCompletedDropLog: an agentMessage whose text was missing or not a string lost the answer text with no trace */
                } elseif (!is_string($itemType) || $itemType === '') {
                    $this->logger->debug($name . ' item/completed dropped reason=type_missing type=' . gettype($itemType) . ' (' . __LINE__ . ')'); /* daemonItemCompletedDropLog: an item/completed whose item type was missing or not a string was discarded with no trace */
                } elseif (!isset($this->itemFilterSeen[$itemType])) {
                    $this->itemFilterSeen[$itemType] = true;
                    $this->logger->debug($name . ' item/completed filtered type=' . substr($itemType, 0, 64) . ' (first occurrence; only agentMessage items are collected) (' . __LINE__ . ')'); /* daemonItemTypeFilterLog: item types other than agentMessage are filtered out by design, but which types actually flow was invisible */
                }
                break;
            case self::method_turn_completed:
                $turn = is_array($params['turn'] ?? null) ? $params['turn'] : [];
                $ok = ($turn['status'] ?? '') === 'completed';
                $turnErr = is_array($turn['error'] ?? null) && is_scalar($turn['error']['message'] ?? null) ? (string) $turn['error']['message'] : null;
                $error = $ok ? null : (($turnErr ?? ('turn ' . (is_scalar($turn['status'] ?? null) ? (string) $turn['status'] : 'unknown'))) . ' (' . __LINE__ . ')');
                $this->finishTask(['worker' => $name, 'ok' => $ok, 'kind' => $ok ? self::finish_completed : self::finish_turn_failed, 'error' => $error]);
                break;
            case 'error':
                $errJson = $this->JSON_ENCODE($params);
                if (!is_string($errJson)) {
                    $this->logger->debug($name . ' error notification encode failed (' . __LINE__ . ')'); /* daemonErrorNotifyEncodeLog: a failed encode emptied the notification log line with no trace of the failure itself */
                    $errJson = '';
                }
                $this->logger->debug($name . ' error notification: ' . $errJson);
                break;
            default:
                /* daemonWorkerRoutineMethod: configWarning / remoteControl/status/changed / account/updated are routine app-server notifications emitted at every worker initialization, and thread/started / item/started / item/agentMessage/delta / thread/tokenUsage/updated / account/rateLimits/updated / mcpServer/startupStatus/updated / thread/status/changed / turn/started are routine notifications emitted during every task; all are intentionally ignored */
                if ($method !== 'configWarning' && $method !== 'remoteControl/status/changed' && $method !== 'account/updated' && $method !== 'thread/started' && $method !== 'item/started' && $method !== 'item/agentMessage/delta' && $method !== 'thread/tokenUsage/updated' && $method !== 'account/rateLimits/updated' && $method !== 'mcpServer/startupStatus/updated' && $method !== 'thread/status/changed' && $method !== 'turn/started') {
                    if (!isset($this->unknownMethodSeen[$method])) {
                        $this->unknownMethodSeen[$method] = true;
                        $this->logger->debug($name . ' unknown method notification dropped method=' . substr($method, 0, 64) . ((is_int($msgId) || is_string($msgId)) ? ' id=' . $msgId : '') . ' (' . __LINE__ . ')'); /* daemonWorkerUnknownMethodLog: a worker notification whose method matched no handler (including an orphan response with no pending request) was discarded with no trace */ /* daemonWorkerUnknownMethodFirstOnly: only the first occurrence per method is recorded, so an unclassified routine notification cannot flood the log while a genuinely new method still leaves a trace */
                    }
                }
                break;
        }
    }

    public function viewpointLabel($taskId)
    {
        if ($taskId === null) {
            return null;
        }
        if (array_key_exists($taskId, $this->viewpointCache)) {
            return $this->viewpointCache[$taskId];
        }
        $label = null;
        $st = $this->db->prepare('SELECT prompt FROM tasks WHERE id = ?');
        $st->execute([$taskId]);
        $prompt = self::strictStringValue($st->fetchColumn()); /* daemonAuxStrict */
        if (preg_match('/あなたは【([^】]{1,40})】(?:の)?視点/u', $prompt, $m)) {
            $label = trim($m[1]);
        } elseif (preg_match('/あなたは【([^】]{1,40})】/u', $prompt, $m)) {
            $label = trim($m[1]);
        } elseif (preg_match('/視点[:：]\\s*「?([^」\\n。、:：]{1,40})/u', $prompt, $m)) {
            $label = trim($m[1], " \t　「」【】");
        } elseif (preg_match('/あなたは([^\\n。、]{1,30}?)(?:視点|の立場)/u', $prompt, $m)) {
            $label = trim($m[1], " \t　「」【】");
        }
        if ($label === '') {
            $label = null;
        }
        if ($label === null) {
            $this->logger->debug('viewpoint label not found task=' . $taskId . '; running indicator shows no viewpoint (' . __LINE__ . ')'); /* daemonViewpointLabelMissingLog: a task whose prompt matched no viewpoint pattern silently left the running indicator without a viewpoint label */
        }
        if ($label !== null && !preg_match('/(視点|派)$/u', $label)) {
            $label .= '視点';
        }
        if ($label !== null) {
            $label = mb_substr($label, 0, 42);
        }
        /* viewpointCacheCap: a long-lived daemon must not cache every task forever */
        if (count($this->viewpointCache) >= 500) {
            $this->viewpointCache = array_slice($this->viewpointCache, -250, null, true);
        }
        $this->viewpointCache[$taskId] = $label;
        return $label;
    }

    public function workerStates()
    {
        $out = [];
        foreach ($this->workers as $name => $w) {
            if (($w['kind'] ?? '') === self::local_worker_kind) {
                continue; /* localWorkerBroadcastExcluded: worker.state broadcasts carry only the Codex workers; the local indicator is fed by the WebUI status probe (statusLocalWorker) */
            }
            $no = self::strictIntValue(substr($name, 6)); /* daemonAuxStrict */
            $state = ($w['sock'] === null || !$w['ready']) ? 'down' : ($w['task_id'] !== null ? 'running' : 'idle');
            $viewpoint = $state === 'running' ? $this->viewpointLabel($w['task_id']) : null;
            $out[] = ['name' => $name, 'no' => $no, 'port' => $w[self::opt_port], 'state' => $state, 'task_id' => $w['task_id'], 'viewpoint' => $viewpoint];
        }
        return $out;
    }

    public function broadcastWorkerStateIfChanged()
    {
        $states = $this->workerStates();
        $sig = $this->JSON_ENCODE($states);
        if (!is_string($sig)) {
            $this->logger->debug('worker state encode failed; signature degraded (' . __LINE__ . ')'); /* daemonWorkerStateEncodeLog: a failed encode left false as the stored signature, silently disabling change detection */
        }
        if ($sig === $this->workerStateSig) {
            return;
        }
        $this->workerStateSig = $sig;
        $msg = $this->JSON_ENCODE(['event' => 'worker.state', 'workers' => $states, 'spa_version' => $this->spaVersion]);
        if (!is_string($msg)) {
            $this->logger->debug('worker state message encode failed (' . __LINE__ . ')'); /* daemonWorkerStateEncodeLog: a failed encode passed a non-string payload to wsSend with no trace */
        }
        foreach ($this->clients as $c) {
            if ($c['handshaken']) {
                $this->wsSend($c['sock'], $msg, false);
            }
        }
    }

    public function readSpaVersion()
    {
        return magi_spa_version();
    }

    public function checkSpaVersion()
    {
        if (time() < $this->nextSpaCheck) {
            return;
        }
        $this->nextSpaCheck = time() + 1;
        $version = $this->readSpaVersion();
        if ($version === null) {
            if (!$this->spaVersionUnreadable) {
                $this->spaVersionUnreadable = true;
                $this->logger->debug('spa version unreadable; release change detection suspended (' . __LINE__ . ')'); /* daemonSpaVersionReadFailLog: an unreadable VERSION file silently suspended release change detection, so automatic reloads stopped with no trace */
            }
            return;
        }
        $this->spaVersionUnreadable = false;
        if ($this->spaVersion === null) {
            $this->spaVersion = $version;
            return;
        }
        if ($version !== $this->spaVersion) {
            $this->logger->debug('spa version changed ' . $this->spaVersion . ' -> ' . $version);
            $this->spaVersion = $version;
            $this->broadcastWebuiReload('version:' . $version);
        }
    }

    public function broadcastWebuiReload($reason)
    {
        $msg = $this->JSON_ENCODE(['event' => self::event_webui_reload, 'reason' => self::strictStringValue($reason) /* daemonAuxStrict */, 'at' => $this->now(), 'spa_version' => $this->spaVersion]);
        if (!is_string($msg)) {
            $this->logger->debug('webui reload encode failed (' . __LINE__ . ')'); /* daemonReloadEncodeLog: a failed encode was broadcast as empty frames while the broadcast still counted clients as notified */
        }
        $count = 0;
        foreach ($this->clients as $c) {
            if ($c['handshaken']) {
                $this->wsSend($c['sock'], $msg, false);
                $count++;
            }
        }
        $this->logger->debug(self::event_webui_reload . ' broadcast clients=' . $count . ' reason=' . self::strictStringValue($reason) /* daemonAuxStrict */);
        return $count;
    }

    public function broadcastKaoriUpdated($chatId)
    {
        $cid = is_int($chatId) ? $chatId : (is_string($chatId) && preg_match('/^[0-9]+$/', $chatId) && strlen($chatId) <= 18 ? (int) $chatId : 0);
        $msg = $this->JSON_ENCODE(['event' => self::event_kaori_updated, 'chat_id' => $cid, 'at' => $this->now()]);
        if (!is_string($msg)) {
            $this->logger->debug('kaori updated encode failed (' . __LINE__ . ')'); /* daemonKaoriEncodeLog: a failed encode must not broadcast empty frames */
            return 0;
        }
        $count = 0;
        foreach ($this->clients as $c) {
            if ($c['handshaken']) {
                $this->wsSend($c['sock'], $msg, false);
                $count++;
            }
        }
        $this->logger->debug(self::event_kaori_updated . ' broadcast clients=' . $count . ' chat=' . $cid);
        return $count;
    }

    /* inbox.health: health-state transitions of the instruction channel's
       executor, broadcast for the console. The payload is deliberately
       generic (state names and a reason code only); it carries no persona
       name, no instruction text and no result content. */
    public function broadcastInboxHealth($state, $prev, $reason, $atEpoch)
    {
        $states = ['ready', 'unknown', 'unavailable', 'recovering'];
        $st = is_string($state) && in_array($state, $states, true) ? $state : 'unknown';
        $pv = is_string($prev) && in_array($prev, $states, true) ? $prev : '';
        $rs = is_string($reason) && preg_match('/^[a-z0-9_]{1,64}$/', $reason) ? $reason : 'unspecified';
        $at = is_int($atEpoch) ? $atEpoch : (is_string($atEpoch) && preg_match('/^[0-9]+$/', $atEpoch) && strlen($atEpoch) <= 18 ? (int) $atEpoch : 0);
        $msg = $this->JSON_ENCODE(['event' => self::event_inbox_health, 'state' => $st, 'prev' => $pv, 'reason' => $rs, 'at' => $at]);
        if (!is_string($msg)) {
            $this->logger->debug('inbox health encode failed (' . __LINE__ . ')'); /* daemonInboxHealthEncodeLog: a failed encode must not broadcast empty frames */
            return 0;
        }
        $count = 0;
        foreach ($this->clients as $c) {
            if ($c['handshaken']) {
                $this->wsSend($c['sock'], $msg, false);
                $count++;
            }
        }
        $this->logger->debug(self::event_inbox_health . ' broadcast clients=' . $count . ' state=' . $st);
        return $count;
    }

    public function loadClientSecret()
    {
        /* daemonClientSecretLoadLog: the client-face secret is re-read on every write-path handshake, mirroring the worker token guards in connectWorker (no symlink, bounded read, token charset); any failure makes the secret unavailable and the handshake fails closed. The value itself is never logged. */
        $raw = is_link(self::client_secret_path) ? false : @file_get_contents(self::client_secret_path, false, null, 0, 8193);
        if ($raw === false || strlen($raw) > 8192) {
            return null;
        }
        $secret = trim($raw);
        if (!preg_match('#^[A-Za-z0-9._~+/=:-]{1,4096}$#', $secret)) {
            return null;
        }
        return $secret;
    }

    public function acceptClient()
    {
        $sock = @stream_socket_accept($this->server, 0);
        if ($sock === false) {
            return;
        }
        stream_set_blocking($sock, false);
        $this->clients[(int) $sock] = ['sock' => $sock, 'buf' => '', 'frag' => '', 'handshaken' => false, 'readonly' => false, 'path' => '', 'origin' => ''];
    }

    public function readClient($cid)
    {
        if (!isset($this->clients[$cid])) {
            return;
        }
        $c = &$this->clients[$cid];
        $data = fread($c['sock'], 65536);
        if ($data === false || ($data === '' && feof($c['sock']))) {
            $this->logger->debug('client read ended reason=' . ($data === false ? 'read_error' : 'eof') . ' handshaken=' . ($c['handshaken'] ? '1' : '0') . '; dropping connection (' . __LINE__ . ')'); /* daemonClientReadDropLog: a client whose read failed or reached EOF was dropped with no trace at all, unlike the worker side whose disconnect is logged */
            fclose($c['sock']);
            unset($this->clients[$cid]);
            return;
        }
        $c['buf'] .= $data;
        /* daemonClientBounds: pre-handshake and frame accumulation caps */
        if (strlen($c['buf']) > 1048576) {
            $this->logger->debug('client receive buffer too large len=' . strlen($c['buf']) . ' handshaken=' . ($c['handshaken'] ? '1' : '0') . '; dropping connection (' . __LINE__ . ')'); /* daemonClientBufOversizeLog: a client receive buffer over the 1MB cap dropped the connection with no trace */
            fclose($c['sock']);
            unset($this->clients[$cid]);
            return;
        }
        if (!$c['handshaken']) {
            if (strpos($c['buf'], "\r\n\r\n") === false) {
                if (strlen($c['buf']) > 65536) {
                    $this->logger->debug('client handshake headers too large len=' . strlen($c['buf']) . '; dropping connection (' . __LINE__ . ')'); /* daemonClientHandshakeOversizeLog: a client whose handshake headers exceeded the cap was dropped with no trace */
                    fclose($c['sock']);
                    unset($this->clients[$cid]);
                }
                return;
            }
            if (!preg_match('/Sec-WebSocket-Key: (.+)\r\n/i', $c['buf'], $m)) {
                $this->logger->debug('client handshake missing Sec-WebSocket-Key; dropping connection (' . __LINE__ . ')'); /* daemonClientKeyMissingLog: a handshake without a Sec-WebSocket-Key (such as a plain HTTP request or a broken client) was dropped with no trace */
                fclose($c['sock']);
                unset($this->clients[$cid]);
                return;
            }
            /* daemonClientHandshakeHeaderLog: the opening handshake was once accepted on the Sec-WebSocket-Key alone; the remaining RFC 6455 handshake requirements are now validated. Each violation is still traced (first occurrence per reason), and any violation rejects the handshake: the connection is dropped before the 101 response, the accept computation and the readonly decision. Header values are logged only when short printable tokens, otherwise as lengths; the key itself is never logged. */
            $hchkHead = substr($c['buf'], 0, strpos($c['buf'], "\r\n\r\n"));
            $hchkViol = []; /* daemonClientHandshakeRejectLog: per-connection violation list for this handshake */
            $hchkFire = function ($hchkKey, $hchkMsg) use (&$hchkViol) {
                $hchkViol[] = $hchkKey;
                if (!isset($this->clientHandshakeSeen[$hchkKey])) {
                    $this->clientHandshakeSeen[$hchkKey] = true;
                    $this->logger->debug($hchkMsg);
                }
            };
            $hchkVal = function ($hchkV) {
                $hchkV = trim($hchkV);
                return preg_match('/^[\x21-\x7E ]{0,64}$/', $hchkV) ? $hchkV : 'len=' . strlen($hchkV);
            };
            $hchkTokens = function ($hchkV) {
                return array_map(function ($hchkT) { return strtolower(trim($hchkT)); }, explode(',', $hchkV));
            };
            if (!preg_match('/^Upgrade:[ \t]*(.*)$/mi', $hchkHead, $hchkM)) {
                $hchkFire('upgrade_missing', 'client handshake rejected: missing Upgrade header (' . __LINE__ . ')'); /* daemonClientHandshakeUpgradeLog: RFC 6455 requires "Upgrade: websocket" in the opening handshake; its absence was accepted with no trace */
            } elseif (!in_array('websocket', $hchkTokens($hchkM[1]), true)) {
                $hchkFire('upgrade_invalid', 'client handshake rejected: Upgrade value lacking the websocket token value=' . $hchkVal($hchkM[1]) . ' (' . __LINE__ . ')'); /* daemonClientHandshakeUpgradeLog: an Upgrade header naming another protocol was accepted as a WebSocket handshake with no trace */
            }
            if (!preg_match('/^Connection:[ \t]*(.*)$/mi', $hchkHead, $hchkM)) {
                $hchkFire('connection_missing', 'client handshake rejected: missing Connection header (' . __LINE__ . ')'); /* daemonClientHandshakeConnectionLog: RFC 6455 requires "Connection: Upgrade" in the opening handshake; its absence was accepted with no trace */
            } elseif (!in_array('upgrade', $hchkTokens($hchkM[1]), true)) {
                $hchkFire('connection_invalid', 'client handshake rejected: Connection value lacking the upgrade token value=' . $hchkVal($hchkM[1]) . ' (' . __LINE__ . ')'); /* daemonClientHandshakeConnectionLog: a Connection header without the upgrade token was accepted as a WebSocket handshake with no trace */
            }
            if (!preg_match('/^Sec-WebSocket-Version:[ \t]*(.*)$/mi', $hchkHead, $hchkM)) {
                $hchkFire('version_missing', 'client handshake rejected: missing Sec-WebSocket-Version header (' . __LINE__ . ')'); /* daemonClientHandshakeVersionLog: RFC 6455 requires Sec-WebSocket-Version in the opening handshake; its absence was accepted with no trace */
            } elseif (trim($hchkM[1]) !== '13') {
                $hchkFire('version_other', 'client handshake rejected: Sec-WebSocket-Version value=' . $hchkVal($hchkM[1]) . ' instead of 13 (' . __LINE__ . ')'); /* daemonClientHandshakeVersionLog: a handshake naming another WebSocket version was answered with the version-13 accept computation and no trace */
            }
            if (preg_match('/^([A-Za-z]+) /', $hchkHead, $hchkM) && $hchkM[1] !== 'GET') {
                $hchkFire('method', 'client handshake rejected: request method=' . $hchkM[1] . ' instead of GET (' . __LINE__ . ')'); /* daemonClientHandshakeMethodLog: RFC 6455 requires the opening handshake to be a GET request; any other method was accepted with no trace (and also bypassed the GET-only /notify readonly match below) */
            }
            if (preg_match('/^[A-Za-z]+ (\/[^ ]*)/', $hchkHead, $hchkM) && $hchkM[1] !== '/' && $hchkM[1] !== '/ws' && strpos($hchkM[1], '/notify') !== 0) {
                $hchkFire('path', 'client handshake rejected: unrecognized path value=' . $hchkVal($hchkM[1]) . ' (' . __LINE__ . ')'); /* daemonClientHandshakePathLog: the only request targets the known clients use are / (daemon_send and the orchestrator), /ws (the WebUI through the proxy) and /notify (the readonly feed); any other target was accepted with no trace */
            }
            $hchkKeyRaw = base64_decode(trim($m[1]), true);
            if ($hchkKeyRaw === false || strlen($hchkKeyRaw) !== 16) {
                $hchkFire('key_format', 'client handshake rejected: Sec-WebSocket-Key is not a base64-encoded 16-byte nonce decoded=' . ($hchkKeyRaw === false ? 'invalid' : (string) strlen($hchkKeyRaw)) . ' (' . __LINE__ . ')'); /* daemonClientHandshakeKeyFormatLog: RFC 6455 requires the key to be a base64-encoded 16-byte nonce; any other value was fed to the accept computation with no trace (the key value itself is never logged) */
            }
            $hchkKeyCount = preg_match_all('/^Sec-WebSocket-Key:/mi', $hchkHead, $hchkDm);
            if ($hchkKeyCount > 1) {
                $hchkFire('key_dup', 'client handshake rejected: duplicate Sec-WebSocket-Key headers count=' . $hchkKeyCount . '; the first value was used (' . __LINE__ . ')'); /* daemonClientHandshakeDupKeyLog: with duplicate key headers the first match silently determined the accept value and the remaining ones were ignored with no trace */
            }
            if (!preg_match('/^Host:[ \t]*(.*)$/mi', $hchkHead, $hchkM) || trim($hchkM[1]) === '') {
                $hchkFire('host_missing', 'client handshake rejected: missing Host header (' . __LINE__ . ')'); /* daemonClientHandshakeHostLog: RFC 6455 requires a Host header in the opening handshake; its absence (or an empty value) was accepted with no trace (the daemon never reads Host, so nothing downstream noticed) */
            }
            $hchkHostCount = preg_match_all('/^Host:/mi', $hchkHead, $hchkDm);
            if ($hchkHostCount > 1) {
                $hchkFire('host_dup', 'client handshake rejected: duplicate Host headers count=' . $hchkHostCount . ' (' . __LINE__ . ')'); /* daemonClientHandshakeHostDupLog: duplicate Host headers were accepted with no trace; the value is never read, so the ambiguity stayed invisible */
            }
            /* daemonClientSecretLog: every write-capable client path (anything but the readonly /notify feed) must present the shared client secret in the X-Magi-Client-Secret handshake header, compared in constant time. A missing or mismatched secret, or an unloadable secret file, rejects the handshake before the 101 response. Every secret rejection is also logged on its own line with the peer and the reason kind (unavailable / missing / mismatch); the presented value is never logged. The /notify feed stays secret-free: it is readonly (its messages are dropped) and reaches the daemon only through the session-checked proxy, so requiring the secret there would add no write protection. */
            $hchkPath = '';
            if (preg_match('/^[A-Za-z]+ (\/[^ ]*)/', $hchkHead, $hchkPm)) {
                $hchkPath = $hchkPm[1];
            }
            if (strpos($hchkPath, '/notify') !== 0) {
                $peer = stream_socket_get_name($c['sock'], true);
                $peer = $peer === false ? 'unknown' : $peer;
                $expectedSecret = $this->loadClientSecret();
                $secretHeaderCount = preg_match_all('/^X-Magi-Client-Secret:/mi', $hchkHead, $hchkSd);
                if ($secretHeaderCount > 1 && !isset($this->clientHandshakeSeen['client_secret_dup'])) {
                    $this->clientHandshakeSeen['client_secret_dup'] = true;
                    $this->logger->debug('client handshake notice: duplicate client secret headers count=' . $secretHeaderCount . '; the first value was used (' . __LINE__ . ')'); /* daemonClientSecretDupLog: duplicate client-secret headers silently resolved to the first value, unlike the duplicate Sec-WebSocket-Key and Host headers which are traced; only the count is recorded, never a value. The notice is deliberately kept out of the violation list: a duplicate header alone does not reject the handshake, exactly as before */
                }
                if ($expectedSecret === null) {
                    $hchkFire('client_secret', 'client handshake rejected: client secret unavailable (' . __LINE__ . ')');
                    $this->logger->debug('client secret rejected reason=unavailable peer=' . $peer . ' path=' . $hchkVal($hchkPath) . ' (' . __LINE__ . ')');
                } elseif (!preg_match('/^X-Magi-Client-Secret:[ \t]*(.*)$/mi', $hchkHead, $hchkSm)) {
                    $hchkFire('client_secret', 'client handshake rejected: missing client secret header (' . __LINE__ . ')');
                    $this->logger->debug('client secret rejected reason=missing peer=' . $peer . ' path=' . $hchkVal($hchkPath) . ' (' . __LINE__ . ')');
                } elseif (!hash_equals($expectedSecret, trim($hchkSm[1]))) {
                    $hchkFire('client_secret', 'client handshake rejected: client secret mismatch (' . __LINE__ . ')');
                    $this->logger->debug('client secret rejected reason=mismatch peer=' . $peer . ' path=' . $hchkVal($hchkPath) . ' (' . __LINE__ . ')');
                }
            }
            if ($hchkViol !== []) {
                $this->logger->debug('client handshake rejected reasons=' . implode(',', $hchkViol) . ' (' . __LINE__ . ')'); /* daemonClientHandshakeRejectLog: any opening-handshake violation now drops the connection before the 101 response is sent; the per-reason traces above remain first-occurrence, this line fires on every rejection and names every reason that fired for this connection */
                fclose($c['sock']);
                unset($this->clients[$cid]);
                return;
            }
            if (preg_match('#^GET (/[^ ]*)#', $c['buf'], $pm)) {
                $c['path'] = $pm[1]; /* daemonClientReloadLimitLog: the handshake path is kept on the client record so handleClientMessage can restrict webui.reload to the local '/' channel */
                if (strpos($pm[1], '/notify') === 0) {
                    $c['readonly'] = true;
                }
            }
            if (preg_match('/^Origin:[ \t]*(.*)$/mi', $hchkHead, $diagOm)) {
                $c['origin'] = trim($diagOm[1]);
            } /* clientDiagOrigin: the browser origin is captured for per-event diag authorization; the value is never logged */
            $accept = base64_encode(sha1(trim($m[1]) . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            $resp = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " . $accept . "\r\n\r\n";
            $sent = 0;
            while ($sent < strlen($resp)) {
                $n = @fwrite($c['sock'], substr($resp, $sent));
                if ($n === false || $n === 0) {
                    break;
                }
                $sent += $n;
            }
            if ($sent < strlen($resp)) {
                $this->logger->debug('client handshake response write incomplete sent=' . $sent . '/' . strlen($resp) . ' (' . __LINE__ . ')'); /* daemonClientHandshakeWriteLog: a partial handshake response write closed the client with no trace */
                fclose($c['sock']);
                unset($this->clients[$cid]);
                return;
            }
            $c['buf'] = substr($c['buf'], strpos($c['buf'], "\r\n\r\n") + 4);
            $c['handshaken'] = true;
            $helloMsg = $this->JSON_ENCODE(['event' => 'connected', 'spa_version' => $this->spaVersion]);
            if (!is_string($helloMsg)) {
                $this->logger->debug('client connect greeting encode failed (' . __LINE__ . ')'); /* daemonConnectStateEncodeLog: a failed encode sent an empty greeting frame with no trace */
            }
            $this->wsSend($c['sock'], $helloMsg, false);
            $stateMsg = $this->JSON_ENCODE(['event' => 'worker.state', 'workers' => $this->workerStates(), 'spa_version' => $this->spaVersion]);
            if (!is_string($stateMsg)) {
                $this->logger->debug('client connect worker state encode failed (' . __LINE__ . ')'); /* daemonConnectStateEncodeLog: a failed encode sent an empty initial worker.state frame and the client never received its first snapshot */
            }
            $this->wsSend($c['sock'], $stateMsg, false);
        }
        while (isset($this->clients[$cid])) {
            $frame = $this->wsParse($this->clients[$cid]['buf'], 1048576);
            if ($frame === false) {
                $this->logger->debug('client frame parse failed; dropping connection (' . __LINE__ . ')'); /* daemonClientFrameParseDropLog: a client frame that exceeded the parse cap or was malformed dropped the connection with no trace */
                fclose($this->clients[$cid]['sock']);
                unset($this->clients[$cid]);
                break;
            }
            if ($frame === null) {
                break;
            }
            if (strlen($this->clients[$cid]['buf']) >= 2 && (ord($this->clients[$cid]['buf'][1]) & 0x80) === 0) {
                $this->logger->debug('unmasked frame from client rejected opcode=' . $frame['opcode'] . ' len=' . strlen($frame['payload']) . '; dropping connection (' . __LINE__ . ')'); /* daemonClientUnmaskedFrameRejectLog: a frame from a WebUI client arrived without a mask, which RFC 6455 forbids for client-to-server frames; the connection is now dropped instead of processing the frame */
                fclose($this->clients[$cid]['sock']);
                unset($this->clients[$cid]);
                break;
            }
            $this->clients[$cid]['buf'] = $frame['rest'];
            if ($frame['opcode'] === 9) {
                $this->wsSendRaw($this->clients[$cid]['sock'], $frame['payload'], 10, false);
                continue;
            }
            if ($frame['opcode'] === 8) {
                fclose($this->clients[$cid]['sock']);
                unset($this->clients[$cid]);
                break;
            }
            if ($frame['opcode'] !== 0 && $frame['opcode'] !== 1 && !isset($this->clientNonTextFrameSeen[$frame['opcode']])) {
                $this->clientNonTextFrameSeen[$frame['opcode']] = true;
                $this->logger->debug('client non-text frame appended to fragment opcode=' . $frame['opcode'] . ' len=' . strlen($frame['payload']) . ' fin=' . ($frame['fin'] ? '1' : '0') . ' (first occurrence per opcode) (' . __LINE__ . ')'); /* daemonClientNonTextFrameLog: a frame that was neither text nor continuation (binary, pong or a reserved opcode) had its payload appended to the client fragment buffer like text, so the mixed content later failed JSON decoding and collapsed into the single undecodable-message line with no hint that a non-text frame had polluted the stream */
            }
            if ($frame['opcode'] === 0 && $this->clients[$cid]['frag'] === '' && !isset($this->clientFragAnomalySeen['orphan_cont'])) {
                $this->clientFragAnomalySeen['orphan_cont'] = true;
                $this->logger->debug('client continuation frame with no fragmented message in progress len=' . strlen($frame['payload']) . ' fin=' . ($frame['fin'] ? '1' : '0') . ' (first occurrence) (' . __LINE__ . ')'); /* daemonClientOrphanContinuationLog: a continuation frame arrived while no fragmented message was in progress, so its payload silently became the start of a new message; a peer breaking the fragmentation rules was indistinguishable from a normal sender */
            }
            if (($frame['opcode'] === 1 || $frame['opcode'] === 2) && $this->clients[$cid]['frag'] !== '' && !isset($this->clientFragAnomalySeen['interleave'])) {
                $this->clientFragAnomalySeen['interleave'] = true;
                $this->logger->debug('client new data frame while fragmented message incomplete opcode=' . $frame['opcode'] . ' frag_len=' . strlen($this->clients[$cid]['frag']) . ' (first occurrence) (' . __LINE__ . ')'); /* daemonClientInterleavedDataLog: a new data frame arrived before the previous fragmented message completed, so its payload was silently appended to the unfinished fragment and the two messages were mixed with no trace */
            }
            $this->clients[$cid]['frag'] .= $frame['payload'];
            if (strlen($this->clients[$cid]['frag']) > 1048576) {
                $this->logger->debug('client fragment too large len=' . strlen($this->clients[$cid]['frag']) . '; dropping connection (' . __LINE__ . ')'); /* daemonClientFragOversizeLog: an oversized fragmented client message dropped the connection with no trace */
                fclose($this->clients[$cid]['sock']);
                unset($this->clients[$cid]);
                break;
            }
            if (!$frame['fin']) {
                continue;
            }
            $text = $this->clients[$cid]['frag'];
            $this->clients[$cid]['frag'] = '';
            $this->handleClientMessage($cid, $text);
        }
    }

    public function handleClientMessage($cid, $text)
    {
        /* clientDiagRoute: client_diag* events are handled before the readonly
           drop; they carry their own per-event authorization inside
           handleClientDiag and never reach the handlers below. The pre-decode
           runs only when the raw text mentions client_diag, so all existing
           message flows keep their exact current path. */
        if (strpos($text, '"client_diag') !== false) {
            $preMsg = $this->JSON_DECODE($text);
            if (is_array($preMsg) && in_array($preMsg['type'] ?? '', ['client_diag', 'client_diag_mode', 'client_diag_list', 'client_diag_clear'], true)) {
                $this->handleClientDiag($cid, $preMsg, strlen($text));
                return;
            }
        }
        if (!empty($this->clients[$cid]['readonly'])) {
            $this->logger->debug('readonly client message dropped len=' . strlen($text) . ' (' . __LINE__ . ')'); /* daemonClientReadonlyDropLog: a message from a readonly (notify) client was discarded with no trace */
            return;
        }
        $msg = $this->JSON_DECODE($text);
        if (!is_array($msg)) {
            $this->logger->debug('undecodable client message dropped len=' . strlen($text) . ' (' . __LINE__ . ')'); /* daemonClientDecodeLog: an undecodable client message was dropped with no trace */
            return;
        }
        /* daemonClientMessageStrict: typed prompt/priority/cancel/reason */
        if (($msg['type'] ?? '') === 'enqueue' && isset($msg['prompt']) && is_string($msg['prompt']) && $msg['prompt'] !== '' && strlen($msg['prompt']) <= 200000) {
            $pv = $msg['priority'] ?? 0;
            $priority = is_int($pv) ? $pv : (is_string($pv) && preg_match('/^-?[0-9]+$/', $pv) && strlen(ltrim($pv, '-')) <= 9 ? (int) $pv : 0);
            $id = $this->enqueue([
                self::opt_priority => max(0, min(10, $priority)),
                self::opt_prompt => $msg['prompt'],
                self::opt_mode => (($msg['mode'] ?? '') === 'closed' ? 'closed' : 'open'),
            ]);
            $encEnq = $this->JSON_ENCODE(['event' => 'enqueued', 'id' => $id]);
            if (!is_string($encEnq)) {
                $this->logger->debug('client response encode failed event=enqueued id=' . $id . ' (' . __LINE__ . ')'); /* daemonClientRespEncodeLog: a failed encode was framed as an empty payload and the enqueue acknowledgement was lost with no trace */
            }
            $this->wsSend($this->clients[$cid]['sock'], $encEnq, false);
        } elseif (($msg['type'] ?? '') === 'enqueue') {
            $guardReason = !isset($msg['prompt']) ? 'prompt_missing' : (!is_string($msg['prompt']) ? 'prompt_not_string' : ($msg['prompt'] === '' ? 'prompt_empty' : 'prompt_too_large'));
            $this->logger->debug('client enqueue dropped reason=' . $guardReason . ' (' . __LINE__ . ')'); /* daemonClientEnqueueGuardLog: an enqueue whose prompt failed the guard was discarded with no trace and no acknowledgement */
        }
        if (($msg['type'] ?? '') === self::event_webui_reload) {
            $reloadLimit = null;
            if (($this->clients[$cid]['path'] ?? '') !== '/') {
                $reloadLimit = 'source';
            } elseif (time() - $this->lastReloadAt < 10) {
                $reloadLimit = 'rate';
            }
            if ($reloadLimit !== null) {
                $this->logger->debug('client webui.reload rejected limit=' . $reloadLimit . ' cid=' . $cid . ' (' . __LINE__ . ')'); /* daemonClientReloadLimitLog: webui.reload is restricted to clients that handshook on the local '/' path (daemon_send / reload-webui.php; browser clients use /ws, the readonly feed /notify) and to one accepted broadcast per 10 seconds; a rejected request broadcasts nothing and is acknowledged with clients=0 and the limit kind */
                $encReload = $this->JSON_ENCODE(['event' => 'webui.reload.sent', 'clients' => 0, 'limited' => $reloadLimit]);
                if (!is_string($encReload)) {
                    $this->logger->debug('client response encode failed event=webui.reload.sent clients=0 (' . __LINE__ . ')'); /* daemonClientRespEncodeLog: a failed encode was framed as an empty payload and the reload rejection was lost with no trace */
                }
                $this->wsSend($this->clients[$cid]['sock'], $encReload, false);
                return;
            }
            $this->lastReloadAt = time();
            $reloadReason = $msg['reason'] ?? null;
            if (is_string($reloadReason) && strlen($reloadReason) > 2000) {
                $this->logger->debug('client webui.reload reason truncated len=' . strlen($reloadReason) . ' (' . __LINE__ . ')'); /* daemonClientReloadReasonLog: an over-long webui.reload reason was silently cut to 2000 bytes */
            } elseif (!is_string($reloadReason)) {
                $this->logger->debug('client webui.reload reason defaulted reason=' . ($reloadReason === null ? 'missing' : gettype($reloadReason)) . ' (' . __LINE__ . ')'); /* daemonClientReloadReasonLog: a missing or non-string webui.reload reason was silently replaced with the default */
            }
            $count = $this->broadcastWebuiReload(is_string($msg['reason'] ?? null) ? substr($msg['reason'], 0, 2000) : 'manual');
            $this->logger->debug('client webui.reload accepted cid=' . $cid . ' clients=' . $count . ' (' . __LINE__ . ')'); /* daemonClientReloadAcceptLog: the broadcast log records the reason and the client count but not which client requested the reload */
            $encReload = $this->JSON_ENCODE(['event' => 'webui.reload.sent', 'clients' => $count]);
            if (!is_string($encReload)) {
                $this->logger->debug('client response encode failed event=webui.reload.sent clients=' . $count . ' (' . __LINE__ . ')'); /* daemonClientRespEncodeLog: a failed encode was framed as an empty payload and the reload confirmation was lost with no trace */
            }
            $this->wsSend($this->clients[$cid]['sock'], $encReload, false);
        }
        if (($msg['type'] ?? '') === self::event_kaori_updated) {
            $kaoriLimit = null;
            if (($this->clients[$cid]['path'] ?? '') !== '/') {
                $kaoriLimit = 'source';
            } elseif (time() - $this->lastKaoriAt < 5) {
                $kaoriLimit = 'rate';
            }
            if ($kaoriLimit !== null) {
                $this->logger->debug('client kaori.updated rejected limit=' . $kaoriLimit . ' cid=' . $cid . ' (' . __LINE__ . ')'); /* daemonKaoriLimitLog: kaori.updated is restricted to clients that handshook on the local '/' path (the kaori-queue command; browser clients use /ws, the readonly feed /notify) and to one accepted broadcast per 5 seconds; a rejected request broadcasts nothing and is acknowledged with clients=0 and the limit kind */
                $encKaori = $this->JSON_ENCODE(['event' => 'inbox.updated.sent', 'clients' => 0, 'limited' => $kaoriLimit]);
                if (!is_string($encKaori)) {
                    $this->logger->debug('client response encode failed event=inbox.updated.sent clients=0 (' . __LINE__ . ')'); /* daemonClientRespEncodeLog */
                }
                $this->wsSend($this->clients[$cid]['sock'], $encKaori, false);
                return;
            }
            $this->lastKaoriAt = time();
            $kaoriChat = $msg['chat_id'] ?? 0;
            $count = $this->broadcastKaoriUpdated(is_int($kaoriChat) ? $kaoriChat : (is_string($kaoriChat) && preg_match('/^[0-9]+$/', $kaoriChat) && strlen($kaoriChat) <= 18 ? (int) $kaoriChat : 0));
            $this->logger->debug('client kaori.updated accepted cid=' . $cid . ' clients=' . $count . ' (' . __LINE__ . ')'); /* daemonKaoriAcceptLog */
            $encKaori = $this->JSON_ENCODE(['event' => 'inbox.updated.sent', 'clients' => $count]);
            if (!is_string($encKaori)) {
                $this->logger->debug('client response encode failed event=inbox.updated.sent clients=' . $count . ' (' . __LINE__ . ')'); /* daemonClientRespEncodeLog */
            }
            $this->wsSend($this->clients[$cid]['sock'], $encKaori, false);
        }
        if (($msg['type'] ?? '') === self::event_inbox_health) {
            $healthLimit = null;
            if (($this->clients[$cid]['path'] ?? '') !== '/') {
                $healthLimit = 'source';
            } elseif (time() - $this->lastInboxHealthAt < 5) {
                $healthLimit = 'rate';
            }
            $hStates = ['ready', 'unknown', 'unavailable', 'recovering'];
            $hState = $msg['state'] ?? null;
            $hPrev = $msg['prev'] ?? '';
            $hReason = $msg['reason'] ?? '';
            $hAt = $msg['at'] ?? 0;
            if ($healthLimit === null
                && !(is_string($hState) && in_array($hState, $hStates, true))
                ) {
                $healthLimit = 'invalid';
            }
            if ($healthLimit === null
                && !(is_string($hPrev) && ($hPrev === '' || in_array($hPrev, $hStates, true)))
                ) {
                $healthLimit = 'invalid';
            }
            if ($healthLimit === null
                && !(is_string($hReason) && preg_match('/^[a-z0-9_]{1,64}$/', $hReason))
                ) {
                $healthLimit = 'invalid';
            }
            if ($healthLimit === null
                && !(is_int($hAt) ? $hAt > 0 : (is_string($hAt) && preg_match('/^[0-9]+$/', $hAt) && strlen($hAt) <= 18 && (int) $hAt > 0))
                ) {
                $healthLimit = 'invalid';
            }
            if ($healthLimit !== null) {
                $this->logger->debug('client inbox.health rejected limit=' . $healthLimit . ' cid=' . $cid . ' (' . __LINE__ . ')'); /* daemonInboxHealthLimitLog: inbox.health is restricted to clients that handshook on the local '/' path (the kaori-health monitor; browser clients use /ws, the readonly feed /notify), to one accepted broadcast per 5 seconds, and to a strictly validated payload (state enum, reason code, epoch); a rejected request broadcasts nothing and is acknowledged with clients=0 and the limit kind */
                $encHealth = $this->JSON_ENCODE(['event' => 'inbox.health.sent', 'clients' => 0, 'limited' => $healthLimit]);
                if (!is_string($encHealth)) {
                    $this->logger->debug('client response encode failed event=inbox.health.sent clients=0 (' . __LINE__ . ')'); /* daemonClientRespEncodeLog */
                }
                $this->wsSend($this->clients[$cid]['sock'], $encHealth, false);
                return;
            }
            $this->lastInboxHealthAt = time();
            $count = $this->broadcastInboxHealth($hState, $hPrev, $hReason, $hAt);
            $this->logger->debug('client inbox.health accepted cid=' . $cid . ' clients=' . $count . ' (' . __LINE__ . ')'); /* daemonInboxHealthAcceptLog */
            $encHealth = $this->JSON_ENCODE(['event' => 'inbox.health.sent', 'clients' => $count]);
            if (!is_string($encHealth)) {
                $this->logger->debug('client response encode failed event=inbox.health.sent clients=' . $count . ' (' . __LINE__ . ')'); /* daemonClientRespEncodeLog */
            }
            $this->wsSend($this->clients[$cid]['sock'], $encHealth, false);
        }
        if (($msg['type'] ?? '') === 'cancel' && isset($msg['id'])) {
            $iv = $msg['id'];
            $cancelId = is_int($iv) ? $iv : (is_string($iv) && preg_match('/^[0-9]+$/', $iv) && strlen($iv) <= 18 ? (int) $iv : 0);
            if ($cancelId > 0) {
                $st = $this->db->prepare("UPDATE tasks SET status='cancelled', finished_at=? WHERE id=? AND status='queued'");
                $st->execute([$this->now(), $cancelId]);
                $ok = $st->rowCount() > 0;
                $encCancel = $this->JSON_ENCODE(['event' => 'cancelled', 'id' => $cancelId, 'ok' => $ok]);
                if (!is_string($encCancel)) {
                    $this->logger->debug('client response encode failed event=cancelled id=' . $cancelId . ' (' . __LINE__ . ')'); /* daemonClientRespEncodeLog: a failed encode was framed as an empty payload and the cancel result was lost with no trace */
                }
                $this->wsSend($this->clients[$cid]['sock'], $encCancel, false);
            } else {
                $this->logger->debug('client cancel dropped reason=id_invalid (' . __LINE__ . ')'); /* daemonClientCancelGuardLog: a cancel whose id failed validation was discarded with no trace and no response */
            }
        } elseif (($msg['type'] ?? '') === 'cancel') {
            $this->logger->debug('client cancel dropped reason=id_missing (' . __LINE__ . ')'); /* daemonClientCancelGuardLog: a cancel without an id was discarded with no trace and no response */
        }
        $clientType = $msg['type'] ?? null;
        if ($clientType !== 'enqueue' && $clientType !== self::event_webui_reload && $clientType !== self::event_kaori_updated && $clientType !== 'cancel') {
            $this->logger->debug('client message unknown type dropped type=' . (is_string($clientType) ? substr($clientType, 0, 64) : gettype($clientType)) . ' (' . __LINE__ . ')'); /* daemonClientUnknownTypeLog: a client message whose type matched no handler was discarded with no trace */
        }
    }

    private function diagInit()
    {
        if ($this->diagStore === null) {
            $this->diagStore = new ClientDiagStore();
        }
        if ($this->diagRate === null) {
            $this->diagRate = new ClientDiagRate();
        }
        if (!is_array($this->diagConn)) {
            $this->diagConn = [];
        }
    }

    private function diagSweep()
    {
        $this->diagStore->purge(time(), array_keys($this->clients));
    }

    private function diagReply($cid, $payload)
    {
        $enc = $this->JSON_ENCODE($payload);
        if (!is_string($enc)) {
            $this->logger->debug('client_diag response encode failed event=' . (is_string($payload['event'] ?? null) ? $payload['event'] : '?') . ' (' . __LINE__ . ')'); /* clientDiagEncodeLog: a failed ack encode must not surface the payload; event name only */
            return;
        }
        if (isset($this->clients[$cid]['sock'])) {
            $this->wsSend($this->clients[$cid]['sock'], $enc, false);
        }
    }

    /* clientDiagHandler: receiver for client_diag / client_diag_mode /
       client_diag_list / client_diag_clear. Authorization is per event: the
       connection must carry the WebUI origin (the /ws handshake is bound to
       the authenticated session by the nginx auth gate), diag events proper
       additionally require an explicit manual send or a live investigation
       window (10 minutes, server-side expiry), the schema allowlist, and
       dual (per-connection + global) rate limits. Records live in daemon
       memory only and are never redistributed or logged. Failures here must
       never propagate into the main loop. */
    public function handleClientDiag($cid, $msg, $rawLen)
    {
        try {
            $this->diagInit();
            $type = $msg['type'] ?? '';
            $now = time();
            if ($type === 'client_diag') {
                $this->diagStore->counters['received']++;
            }
            $originOk = (($this->clients[$cid]['origin'] ?? '') === 'https://magi.mysacca.ai');
            if (!$originOk) {
                $this->diagStore->counters['rejected_origin']++; /* clientDiagControlOriginCounter: control events (mode/list/clear) rejected for a wrong origin left no counter at all, unlike diag events proper; the counter is this subsystem's designed visibility and no reply is sent either way */
                return;
            }
            $this->diagSweep();
            if ($type === 'client_diag_mode') {
                $action = $msg['action'] ?? null;
                if (count($msg) !== 2 || !in_array($action, ['start', 'stop'], true)) {
                    $this->diagStore->counters['rejected_schema']++;
                    return;
                }
                if ($action === 'start') {
                    $this->diagConn[$cid]['mode_until'] = $now + 600;
                    $this->diagReply($cid, ['event' => 'client_diag.mode', 'active' => true, 'expires_in' => 600]);
                } else {
                    unset($this->diagConn[$cid]['mode_until']);
                    $this->diagReply($cid, ['event' => 'client_diag.mode', 'active' => false, 'expires_in' => 0]);
                }
                return;
            }
            if ($type === 'client_diag_list') {
                if (count($msg) !== 1) {
                    $this->diagStore->counters['rejected_schema']++;
                    return;
                }
                $snap = $this->diagStore->snapshot();
                $this->diagReply($cid, ['event' => 'client_diag.stored', 'count' => $snap['count'], 'bytes' => $snap['bytes'], 'counters' => $snap['counters'], 'items' => $snap['items']]);
                return;
            }
            if ($type === 'client_diag_clear') {
                if (count($msg) !== 1) {
                    $this->diagStore->counters['rejected_schema']++;
                    return;
                }
                $this->diagStore->clearAll();
                $this->diagReply($cid, ['event' => 'client_diag.cleared', 'remaining' => 0]);
                return;
            }
            $seq = (isset($msg['seq']) && is_int($msg['seq'])) ? $msg['seq'] : null;
            $manual = ($msg['manual'] ?? null) === true;
            $modeUntil = $this->diagConn[$cid]['mode_until'] ?? 0;
            if (!$manual && $now > $modeUntil) {
                $this->diagStore->counters['rejected_mode']++;
                $this->diagReply($cid, ['event' => 'client_diag.ack', 'stored' => false, 'why' => 'mode', 'seq' => $seq]);
                return;
            }
            $v = ClientDiagSchema::validate($msg, $rawLen);
            if (!$v['ok']) {
                $this->diagStore->counters['rejected_' . $v['why']]++;
                $this->diagReply($cid, ['event' => 'client_diag.ack', 'stored' => false, 'why' => $v['why'], 'seq' => $seq]);
                return;
            }
            if (!$this->diagRate->allow('c' . $cid, $now) || !$this->diagRate->allow('global', $now, 60, 600, 0)) {
                $this->diagStore->counters['rejected_rate']++;
                $this->diagReply($cid, ['event' => 'client_diag.ack', 'stored' => false, 'why' => 'rate', 'seq' => $seq]);
                return;
            }
            $res = $this->diagStore->add($v['record'], $cid, $now);
            $this->diagReply($cid, ['event' => 'client_diag.ack', 'stored' => true, 'why' => $res === 'aggregated' ? 'aggregated' : 'ok', 'seq' => $seq]);
        } catch (Throwable $e) {
            try {
                $this->diagInit();
                $this->diagStore->counters['internal']++;
            } catch (Throwable $ignored) {
            }
            $this->logger->debug('client_diag handler internal error (' . __LINE__ . ')'); /* clientDiagInternalLog: content-free trace only; the failing payload is never logged */
        }
    }

    public function enqueue($opt)
    {
        $mode = ($opt[self::opt_mode] ?? 'open') === 'closed' ? 'closed' : 'open';
        $st = $this->db->prepare("INSERT INTO tasks (priority, prompt, status, created_at, mode) VALUES (?, ?, 'queued', ?, ?)");
        $st->execute([$opt[self::opt_priority], $opt[self::opt_prompt], $this->now(), $mode]);
        $id = self::strictIntValue($this->db->lastInsertId()); /* daemonAuxStrict */
        $this->notify(self::event_queued, $this->taskRow($id));
        return $id;
    }

    public function wsParse($buf, $maxPayLen = 16777216)
    {
        $len = strlen($buf);
        if ($len < 2) {
            return null;
        }
        $b0 = ord($buf[0]);
        $b1 = ord($buf[1]);
        $fin = ($b0 & 0x80) !== 0;
        $opcode = $b0 & 0x0f;
        $rsv = ($b0 >> 4) & 0x7;
        if ($rsv !== 0 && !isset($this->wsRsvSeen[$rsv])) {
            $this->wsRsvSeen[$rsv] = true;
            $this->logger->debug('frame with reserved bits set passed through rsv=' . $rsv . ' opcode=' . $opcode . ' (first occurrence per rsv) (' . __LINE__ . ')'); /* daemonWsRsvLog: a frame with reserved bits set was silently parsed and delivered although no extension is negotiated, so a peer violating the framing rules was indistinguishable from a conforming one */
        }
        $masked = ($b1 & 0x80) !== 0;
        $payLen = $b1 & 0x7f;
        $offset = 2;
        if ($payLen === 126) {
            if ($len < 4) {
                return null;
            }
            $payLen = unpack('n', substr($buf, 2, 2))[1];
            if ($payLen < 126 && !isset($this->wsNonMinimalLengthSeen['ext126'])) {
                $this->wsNonMinimalLengthSeen['ext126'] = true;
                $this->logger->debug('frame with non-minimal length encoding passed through form=126 len=' . $payLen . ' opcode=' . $opcode . ' (first occurrence per form) (' . __LINE__ . ')'); /* daemonWsNonMinimalLengthLog: a payload length that fits the short form was sent in the 126 extended form, which RFC 6455 forbids (the minimal number of bytes must be used); the frame was parsed and delivered with no trace that the peer had violated the framing rules */
            }
            $offset = 4;
        } elseif ($payLen === 127) {
            if ($len < 10) {
                return null;
            }
            $parts = unpack('N2', substr($buf, 2, 8));
            if ($parts[1] !== 0) {
                $this->logger->debug('frame with 64-bit length above 4GB rejected (' . __LINE__ . ')'); /* daemonWsLengthOverflowLog: a frame declaring a payload length above 4GB was rejected with a bare false, so at the caller it was indistinguishable from an ordinary oversize or malformed frame */
                return false;
            }
            $payLen = $parts[2];
            if ($payLen < 65536 && !isset($this->wsNonMinimalLengthSeen['ext127'])) {
                $this->wsNonMinimalLengthSeen['ext127'] = true;
                $this->logger->debug('frame with non-minimal length encoding passed through form=127 len=' . $payLen . ' opcode=' . $opcode . ' (first occurrence per form) (' . __LINE__ . ')'); /* daemonWsNonMinimalLengthLog: a payload length that fits the 126 form was sent in the 127 extended form, which RFC 6455 forbids (the minimal number of bytes must be used); the frame was parsed and delivered with no trace that the peer had violated the framing rules */
            }
            $offset = 10;
        }
        if ($opcode === 8 || $opcode === 9 || $opcode === 10) {
            if ($payLen > 125) {
                if (!isset($this->wsControlFrameSeen['len:' . $opcode])) {
                    $this->wsControlFrameSeen['len:' . $opcode] = true;
                    $this->logger->debug('control frame with oversized payload rejected opcode=' . $opcode . ' len=' . $payLen . ' (first occurrence per opcode) (' . __LINE__ . ')'); /* daemonWsControlFrameLog: a control frame (close/ping/pong) carrying more than the 125-byte protocol maximum is now rejected (false, so both callers drop the connection) instead of being parsed and acted on */
                }
                return false;
            }
            if (!$fin) {
                if (!isset($this->wsControlFrameSeen['frag:' . $opcode])) {
                    $this->wsControlFrameSeen['frag:' . $opcode] = true;
                    $this->logger->debug('fragmented control frame rejected opcode=' . $opcode . ' len=' . $payLen . ' (first occurrence per opcode) (' . __LINE__ . ')'); /* daemonWsControlFrameLog: a fragmented control frame (fin=0) is now rejected (false, so both callers drop the connection) instead of being parsed and acted on; control frames must not be fragmented */
                }
                return false;
            }
        }
        if ($payLen > $maxPayLen) {
            $this->logger->debug('frame payload length above parse cap len=' . $payLen . ' cap=' . $maxPayLen . ' opcode=' . $opcode . ' (' . __LINE__ . ')'); /* daemonWsPayloadTooLargeLog: a frame whose declared payload exceeded the parse cap was rejected with a bare false, so neither the declared length nor the cap survived into any log */
            return false;
        }
        $mask = '';
        if ($masked) {
            if ($len < $offset + 4) {
                return null;
            }
            $mask = substr($buf, $offset, 4);
            $offset += 4;
        }
        if ($len < $offset + $payLen) {
            return null;
        }
        $payload = substr($buf, $offset, $payLen);
        if ($masked) {
            for ($i = 0; $i < $payLen; $i++) {
                $payload[$i] = $payload[$i] ^ $mask[$i % 4];
            }
        }
        return ['fin' => $fin, 'opcode' => $opcode, 'payload' => $payload, 'rest' => substr($buf, $offset + $payLen)];
    }

    public function wsSend($sock, $text, $mask)
    {
        $this->wsSendRaw($sock, $text, 1, $mask);
    }

    public function wsSendRaw($sock, $payload, $opcode, $mask)
    {
        if ($sock === null) {
            return;
        }
        $len = strlen($payload);
        $head = chr(0x80 | $opcode);
        $maskBit = $mask ? 0x80 : 0;
        if ($len < 126) {
            $head .= chr($maskBit | $len);
        } elseif ($len < 65536) {
            $head .= chr($maskBit | 126) . pack('n', $len);
        } else {
            $head .= chr($maskBit | 127) . pack('NN', 0, $len);
        }
        if ($mask) {
            $key = random_bytes(4);
            $head .= $key;
            for ($i = 0; $i < $len; $i++) {
                $payload[$i] = $payload[$i] ^ $key[$i % 4];
            }
        }
        $data = $head . $payload;
        $sent = 0;
        $total = strlen($data);
        while ($sent < $total) {
            $n = @fwrite($sock, substr($data, $sent));
            if ($n === false || $n === 0) {
                break;
            }
            $sent += $n;
        }
        if ($sent < $total) {
            $this->logger->debug('ws send incomplete sent=' . $sent . '/' . $total . ' opcode=' . $opcode . ' (' . __LINE__ . ')'); /* daemonWsSendPartialLog: a partial frame write was left to disconnect detection with no trace of the send failure itself */
        }
    }
}
