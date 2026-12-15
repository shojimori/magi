#!/usr/bin/env php
<?php
// kaori-health.php — 香里ヘルスチェック監視役（第一段階: 監視と通知のみ）。
//
// MAGI審議「フェイルセーフ構成」（2026-12-15、条件付き承認3-0）の第一段階。
// 香里（Muse側）の応答能力を、通常の実行経路（ムギ「香里」プロジェクト→
// キュー→香里側の同期・フック→実行→結果登録）を通す実推論プローブで測る。
// プロセス生死・claimだけ・ハートビートだけでは健康とみなさない（審議 論点1）。
// 通常業務の正常完了も有効窓内の鮮度信号として再利用する。
//
// 健康状態は4値: READY（応答可能）／UNKNOWN（応答確認不能）／
// UNAVAILABLE（対応不可）／RECOVERING（復旧中）。個別指示の「結果不明
// （UNKNOWN）」とは別物であり、混同しない。
//
// 診断: 鮮度が切れてプローブを投稿した時点から診断を開始し、8分で
// Moriへの通知（アラート）を作り、9分で UNAVAILABLE へ切り分ける。
// 9分は診断の打切りであって検出の保証上限ではない（審議 論点2の注記どおり。
// 現行の伝達周期では正常応答の観測に最大で約15分を要し得る）。
//
// 第一段階の範囲は「監視と通知」だけである。栞への自動割当て・自動引継ぎ・
// 自動再開・旧キューの自動消化のコード経路は存在しない。プローブは
// 読み取り相当の無害な指示（小さな計算＋照合値の返答）だけであり、
// チャットには残らない形（project_id=NULL＋専用usernameのチャット行）で
// 投稿し、監査（kaori_audit）に probe と分かる記録を残す。
//
// 状態ファイル: /var/magi/state/kaori-health.json（現在状態・遷移履歴の
// 要約・最終完了時刻）。遷移とプローブの経過は kaori-health-log.jsonl
// （追記型）と kaori_audit の両方に残す。状態遷移は WebUI コンソールへ
// 汎用イベント inbox.health として出す（ペルソナ名は出さない）。
//
// 使い方:
//   kaori-health.php tick     1回分の評価（systemdタイマーから2分間隔）
//   kaori-health.php status   現在状態をJSONで表示
//   kaori-health.php stop     監視役自体の緊急停止（運用者経路）
//   kaori-health.php resume   監視役の停止解除（同上）
//   kaori-health.php probe-now 未完プローブが無ければ直ちに1件投稿（運用・検証用）
//
// 環境変数（テスト用）: KAORI_HEALTH_WEBUI_DB / KAORI_HEALTH_STATE_FILE /
// KAORI_HEALTH_LOG_FILE / KAORI_HEALTH_CLIENT_SECRET / KAORI_HEALTH_WS_ADDR /
// KAORI_HEALTH_ACTOR、および時刻系の上書き KAORI_HEALTH_FRESH_WINDOW_SEC /
// KAORI_HEALTH_FRESH_WINDOW_NIGHT_SEC / KAORI_HEALTH_NOTICE_SEC /
// KAORI_HEALTH_CUTOFF_SEC / KAORI_HEALTH_REPOST_SEC。
declare(strict_types=1);

require_once dirname(__DIR__) . '/paths.php';

date_default_timezone_set('Asia/Tokyo');

const KH_PROBE_USERNAME = 'kaori-health-probe';
const KH_STATES = ['ready', 'unknown', 'unavailable', 'recovering'];

function kh_env_int(string $name, int $default, int $min, int $max): int
{
    $v = getenv($name);
    if (is_string($v) && preg_match('/^[0-9]+$/', $v)) {
        $n = (int) $v;
        if ($n >= $min && $n <= $max) {
            return $n;
        }
    }
    return $default;
}

function kh_fresh_window_sec(int $now): int
{
    $hour = (int) date('G', $now);
    if ($hour >= 23 || $hour < 7) {
        // 夜間・アイドル時は間引く（それでも30分に1回は確認が走る）。
        return kh_env_int('KAORI_HEALTH_FRESH_WINDOW_NIGHT_SEC', 1800, 60, 86400);
    }
    return kh_env_int('KAORI_HEALTH_FRESH_WINDOW_SEC', 900, 60, 86400);
}

function kh_notice_sec(): int
{
    return kh_env_int('KAORI_HEALTH_NOTICE_SEC', 480, 10, 86400);
}

function kh_cutoff_sec(): int
{
    return kh_env_int('KAORI_HEALTH_CUTOFF_SEC', 540, 10, 86400);
}

function kh_repost_sec(): int
{
    return kh_env_int('KAORI_HEALTH_REPOST_SEC', 300, 30, 86400);
}

function kh_db_path(): string
{
    $env = getenv('KAORI_HEALTH_WEBUI_DB');
    if (is_string($env) && $env !== '' && !is_link($env)) {
        return $env;
    }
    return MAGI_WEBUI_DB;
}

function kh_state_path(): string
{
    $env = getenv('KAORI_HEALTH_STATE_FILE');
    if (is_string($env) && $env !== '' && !is_link($env)) {
        return $env;
    }
    return MAGI_KAORI_HEALTH_STATE;
}

function kh_log_path(): string
{
    $env = getenv('KAORI_HEALTH_LOG_FILE');
    if (is_string($env) && $env !== '' && !is_link($env)) {
        return $env;
    }
    return MAGI_KAORI_HEALTH_LOG;
}

function kh_actor(): string
{
    $a = getenv('KAORI_HEALTH_ACTOR');
    return (is_string($a) && preg_match('/^[a-z0-9-]{1,32}$/', $a)) ? $a : 'kaori-health';
}

function kh_out(array $d, int $code = 0): void
{
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    exit($code);
}

function kh_fail(string $errorCode, string $error, int $code = 1): void
{
    kh_out(['ok' => false, 'error_code' => $errorCode, 'error' => $error], $code);
}

function kh_now_str(): string
{
    return date('Y-m-d H:i:s');
}

function kh_jst_epoch(string $s): ?int
{
    $t = strtotime($s);
    return $t === false ? null : $t;
}

function kh_db(): PDO
{
    $path = kh_db_path();
    if (is_link($path)) {
        kh_fail('db_link', 'webui db is a symlink');
    }
    $p = new PDO('sqlite:' . $path);
    $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $p->exec('PRAGMA busy_timeout=10000');
    // WWW/index.php・kaori-queue.php と同一の定義を保つこと。
    $p->exec("CREATE TABLE IF NOT EXISTS kaori_instructions(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id INTEGER NOT NULL UNIQUE,accept_key TEXT NOT NULL UNIQUE,username TEXT NOT NULL,body TEXT NOT NULL,body_hash TEXT NOT NULL,state TEXT NOT NULL DEFAULT 'received',generation INTEGER NOT NULL DEFAULT 0,execution_id TEXT,lease_until INTEGER NOT NULL DEFAULT 0,attempts INTEGER NOT NULL DEFAULT 0,result TEXT,error_text TEXT,reflect_state TEXT NOT NULL DEFAULT 'pending',reflect_error TEXT,created_epoch INTEGER NOT NULL,start_deadline_epoch INTEGER NOT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL)");
    $p->exec("CREATE TABLE IF NOT EXISTS kaori_audit(id INTEGER PRIMARY KEY AUTOINCREMENT,instruction_id INTEGER,operation_id TEXT,execution_id TEXT,approval_id TEXT,actor TEXT NOT NULL,event TEXT NOT NULL,detail TEXT,created_at TEXT NOT NULL)");
    $p->exec("CREATE TRIGGER IF NOT EXISTS kaori_audit_no_update BEFORE UPDATE ON kaori_audit BEGIN SELECT RAISE(ABORT,'kaori_audit is append-only'); END");
    $p->exec("CREATE TRIGGER IF NOT EXISTS kaori_audit_no_delete BEFORE DELETE ON kaori_audit BEGIN SELECT RAISE(ABORT,'kaori_audit is append-only'); END");
    $p->exec("CREATE TABLE IF NOT EXISTS kaori_meta(key TEXT PRIMARY KEY,value TEXT)");
    return $p;
}

function kh_audit(PDO $db, ?int $instructionId, string $event, array $detail = []): void
{
    $detailJson = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($detailJson === false) {
        $detailJson = '{}';
    }
    $db->prepare("INSERT INTO kaori_audit(instruction_id,operation_id,execution_id,approval_id,actor,event,detail,created_at) VALUES(?,?,?,?,?,?,?,?)")
        ->execute([$instructionId, $instructionId === null ? null : 'op-' . $instructionId . '-1', null, null, kh_actor(), $event, mb_substr($detailJson, 0, 2000), kh_now_str()]);
}

function kh_log(array $entry): void
{
    $entry['at'] = kh_now_str();
    $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($line === false) {
        return;
    }
    @file_put_contents(kh_log_path(), $line . "\n", FILE_APPEND | LOCK_EX);
}

function kh_state_init(int $now): array
{
    return [
        'version' => 1,
        'state' => 'unknown',
        'since_epoch' => $now,
        'updated_epoch' => $now,
        'last_valid_completion_epoch' => null,
        'probe' => null,
        'last_probe_posted_epoch' => null,
        'diagnosis' => null,
        'episode_alert' => false,
        'recovery' => null,
        'alert_seq' => 0,
        'alerts' => [],
        'transitions' => [],
        'monitor_stopped' => false,
        'probe_seq' => 0,
    ];
}

function kh_state_load(int $now): array
{
    $path = kh_state_path();
    if (is_link($path)) {
        kh_fail('state_link', 'health state file is a symlink');
    }
    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return kh_state_init($now);
    }
    $j = json_decode($raw, true);
    if (!is_array($j) || !in_array($j['state'] ?? '', KH_STATES, true)) {
        // 壊れた状態ファイルは初期状態から立て直す（旧ファイルは残さない）。
        kh_log(['event' => 'state_reset', 'reason' => 'corrupt_state_file']);
        return kh_state_init($now);
    }
    return array_merge(kh_state_init($now), $j);
}

function kh_state_save(array $st): void
{
    $path = kh_state_path();
    $json = json_encode($st, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        kh_fail('state_encode', '状態のJSON化に失敗しました');
    }
    $tmp = $path . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
        kh_fail('state_write', '状態ファイルへ書けません: ' . $path);
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        kh_fail('state_write', '状態ファイルの差し替えに失敗しました: ' . $path);
    }
    @chmod($path, 0644);
}

// 遷移の記録（状態ファイル内サマリ＋JSONL＋監査）とコンソールイベントの送信。
function kh_transition(PDO $db, array &$st, string $to, string $reason, int $now): void
{
    $from = (string) $st['state'];
    if ($from === $to) {
        return;
    }
    $st['state'] = $to;
    $st['since_epoch'] = $now;
    $st['transitions'][] = ['epoch' => $now, 'from' => $from, 'to' => $to, 'reason' => $reason];
    $st['transitions'] = array_slice($st['transitions'], -50);
    kh_log(['event' => 'transition', 'from' => $from, 'to' => $to, 'reason' => $reason, 'epoch' => $now]);
    kh_audit($db, null, 'health.transition', ['from' => $from, 'to' => $to, 'reason' => $reason]);
    kh_notify_console($to, $from, $reason, $now);
}

// Moriへの通知アラート（VM側の同期→フック→起きた香里がチャットで報告）。
function kh_alert(array &$st, string $kind, string $reason, int $now): void
{
    $st['alert_seq'] = (int) $st['alert_seq'] + 1;
    $st['alerts'][] = [
        'seq' => (int) $st['alert_seq'],
        'kind' => $kind,
        'epoch' => $now,
        'at' => kh_now_str(),
        'state' => (string) $st['state'],
        'reason' => $reason,
    ];
    $st['alerts'] = array_slice($st['alerts'], -20);
    kh_log(['event' => 'alert', 'seq' => (int) $st['alert_seq'], 'kind' => $kind, 'reason' => $reason, 'epoch' => $now]);
}

// WebUIコンソールへの汎用イベント送信（デーモン 127.0.0.1:4510 の
// ローカル経路。kaori-queue.php の inbox.updated 送信と同型）。
// ペルソナ名は出さない。ベストエフォートであり失敗しても監視は止めない。
function kh_notify_console(string $state, string $prev, string $reason, int $now): void
{
    try {
        $secretPath = getenv('KAORI_HEALTH_CLIENT_SECRET');
        if (!is_string($secretPath) || $secretPath === '') {
            $secretPath = MAGI_CLIENT_SECRET;
        }
        $raw = is_link($secretPath) ? false : @file_get_contents($secretPath, false, null, 0, 8193);
        $secret = ($raw === false || strlen($raw) > 8192) ? '' : trim($raw);
        if (!preg_match('#^[A-Za-z0-9._~+/=:-]{1,4096}$#', $secret)) {
            fwrite(STDERR, "kaori-health notify stage=client_secret\n");
            return;
        }
        $addr = getenv('KAORI_HEALTH_WS_ADDR');
        if (!is_string($addr) || !preg_match('#^[A-Za-z0-9.:-]{1,64}$#', $addr)) {
            $addr = '127.0.0.1:4510';
        }
        $s = @stream_socket_client('tcp://' . $addr, $e, $es, 3);
        if (!$s) {
            fwrite(STDERR, "kaori-health notify stage=connect\n");
            return;
        }
        stream_set_timeout($s, 3);
        $key = base64_encode(random_bytes(16));
        $hs = "GET / HTTP/1.1\r\nHost: $addr\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nX-Magi-Client-Secret: $secret\r\n\r\n";
        if (@fwrite($s, $hs) === false) {
            fwrite(STDERR, "kaori-health notify stage=handshake_write\n");
            fclose($s);
            return;
        }
        $buf = '';
        while (strpos($buf, "\r\n\r\n") === false) {
            $c = @fread($s, 4096);
            if ($c === '' || $c === false || strlen($buf) > 65536) {
                break;
            }
            $buf .= $c;
        }
        if (!preg_match('#^HTTP/1\.[01] 101\b#', $buf)) {
            fwrite(STDERR, "kaori-health notify stage=handshake_status\n");
            fclose($s);
            return;
        }
        $payload = json_encode(['type' => 'inbox.health', 'state' => $state, 'prev' => $prev, 'reason' => $reason, 'at' => $now]);
        if ($payload === false) {
            fclose($s);
            return;
        }
        $len = strlen($payload);
        $mask = random_bytes(4);
        if ($len < 126) {
            $head = chr(0x81) . chr(0x80 | $len);
        } elseif ($len < 65536) {
            $head = chr(0x81) . chr(0x80 | 126) . pack('n', $len);
        } else {
            $head = chr(0x81) . chr(0x80 | 127) . pack('NN', 0, $len);
        }
        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }
        @fwrite($s, $head . $mask . $masked);
        $deadline = time() + 2;
        $data = substr($buf, strpos($buf, "\r\n\r\n") + 4);
        while (time() < $deadline) {
            if (strpos($data, 'inbox.health.sent') !== false) {
                break;
            }
            $c = @fread($s, 65536);
            if ($c === '' || $c === false) {
                if (feof($s)) {
                    break;
                }
                continue;
            }
            $data .= $c;
        }
        fclose($s);
    } catch (Throwable $e) {
        fwrite(STDERR, 'kaori-health notify stage=exception class=' . get_class($e) . "\n");
    }
}

function kh_queue_stopped(PDO $db): bool
{
    $st = $db->prepare("SELECT value FROM kaori_meta WHERE key='stopped'");
    $st->execute();
    $v = $st->fetchColumn();
    $st->closeCursor();
    return $v === '1';
}

// プローブ指示の投稿。チャット行＋指示行＋監査行を1トランザクションで作る
// （WWW/index.php の受付と同じ原則: 監査を書けない場合は受け付けない）。
// チャット行は project_id=NULL＋専用username とし、どのチャット一覧にも
// 現れない（香里プロジェクトの履歴を汚さない）。
function kh_post_probe(PDO $db, array &$st, int $now): ?int
{
    $st['probe_seq'] = (int) $st['probe_seq'] + 1;
    $probeId = 'probe-' . date('Ymd', $now) . '-' . (int) $st['probe_seq'];
    $token = bin2hex(random_bytes(8));
    $a = random_int(11, 48);
    $b = random_int(11, 48);
    $body = 'これはヘルスチェックのプローブです（定期的な応答確認で、他の作業は不要です）。'
        . '次の照合値を結果にそのまま含めてください: ' . $token
        . ' あわせて ' . $a . '+' . $b . ' の計算結果も書いてください。';
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare("INSERT INTO chat(message,task_id,created_at,attachments,context,state,project_id,username,target_lang) VALUES(?,NULL,?, '[]',?, 'pending',NULL,?,NULL)")
            ->execute([$body, kh_now_str(), $body, KH_PROBE_USERNAME]);
        $chatId = (int) $db->lastInsertId();
        $db->prepare("INSERT INTO kaori_instructions(chat_id,accept_key,username,body,body_hash,state,reflect_state,created_epoch,start_deadline_epoch,created_at,updated_at) VALUES(?,?,?,?,?,'received','pending',?,?,?,?)")
            ->execute([$chatId, hash('sha256', 'kaori-health:' . $probeId . ':' . $chatId), KH_PROBE_USERNAME, $body, hash('sha256', $body), $now, $now + 86400, kh_now_str(), kh_now_str()]);
        $insId = (int) $db->lastInsertId();
        kh_audit($db, $insId, 'probe.enqueued', ['probe_id' => $probeId, 'token' => $token, 'sum' => $a + $b]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        try {
            $db->exec('ROLLBACK');
        } catch (Throwable $ignored) {
        }
        throw $e;
    }
    $st['probe'] = [
        'probe_id' => $probeId,
        'instruction_id' => $insId,
        'chat_id' => $chatId,
        'token' => $token,
        'posted_epoch' => $now,
    ];
    $st['last_probe_posted_epoch'] = $now;
    kh_log(['event' => 'probe_posted', 'probe_id' => $probeId, 'instruction_id' => $insId, 'epoch' => $now]);
    return $insId;
}

function kh_tick(): void
{
    $now = time();
    // タイマーの重なりを防ぐ（tick全体を1本化する）。
    $lockPath = kh_state_path() . '.lock';
    $lock = @fopen($lockPath, 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        kh_out(['ok' => true, 'skipped' => 'locked']);
    }
    $st = kh_state_load($now);
    if (!empty($st['monitor_stopped'])) {
        kh_out(['ok' => true, 'monitor_stopped' => true, 'state' => $st['state']]);
    }
    $db = kh_db();
    $probeOutcome = null; // 'succeeded'|'failed'|'no_result'|'invalid'

    // A. 通常業務の完了（鮮度信号）: 実行者が結果登録した監査イベントの最新時刻。
    //    プローブ指示のイベントは一律に除く（プローブはBで照合値つきでのみ評価し、
    //    照合値なしの完了を鮮度として流用しない — 審議 論点1・故障注入項目）。
    $q = $db->prepare("SELECT MAX(created_at) FROM kaori_audit WHERE event IN ('complete','fail','reconcile.executed') AND instruction_id NOT IN (SELECT id FROM kaori_instructions WHERE username=?)");
    $q->execute([KH_PROBE_USERNAME]);
    $maxCreated = $q->fetchColumn();
    $q->closeCursor();
    if (is_string($maxCreated) && $maxCreated !== '') {
        $ep = kh_jst_epoch($maxCreated);
        if ($ep !== null && ($st['last_valid_completion_epoch'] === null || $ep > (int) $st['last_valid_completion_epoch'])) {
            $st['last_valid_completion_epoch'] = $ep;
        }
    }

    // B. 未完プローブの評価。
    if (is_array($st['probe'] ?? null)) {
        $probe = $st['probe'];
        $insId = (int) $probe['instruction_id'];
        $q = $db->prepare("SELECT state,result,updated_at FROM kaori_instructions WHERE id=?");
        $q->execute([$insId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if (!$row) {
            kh_audit($db, $insId, 'probe.no_result', ['probe_id' => $probe['probe_id'], 'detail' => 'instruction row missing']);
            kh_log(['event' => 'probe_no_result', 'probe_id' => $probe['probe_id'], 'epoch' => $now]);
            $probeOutcome = 'no_result';
            $st['probe'] = null;
        } elseif ($row['state'] === 'succeeded') {
            if (is_string($row['result']) && strpos($row['result'], (string) $probe['token']) !== false) {
                $ep = kh_jst_epoch((string) $row['updated_at']) ?? $now;
                if ($st['last_valid_completion_epoch'] === null || $ep > (int) $st['last_valid_completion_epoch']) {
                    $st['last_valid_completion_epoch'] = $ep;
                }
                kh_audit($db, $insId, 'probe.succeeded', ['probe_id' => $probe['probe_id']]);
                kh_log(['event' => 'probe_succeeded', 'probe_id' => $probe['probe_id'], 'epoch' => $now]);
                $probeOutcome = 'succeeded';
            } else {
                // 照合値を含まない結果は正常応答として数えない（審議 論点1）。
                kh_audit($db, $insId, 'probe.invalid_result', ['probe_id' => $probe['probe_id']]);
                kh_log(['event' => 'probe_invalid_result', 'probe_id' => $probe['probe_id'], 'epoch' => $now]);
                $probeOutcome = 'invalid';
            }
            $st['probe'] = null;
        } elseif ($row['state'] === 'failed') {
            // 実行者は応答したがプローブを失敗として登録した。経路の生存は
            // 示すが、正常応答（照合値つき完了）としては数えない。
            kh_audit($db, $insId, 'probe.failed', ['probe_id' => $probe['probe_id']]);
            kh_log(['event' => 'probe_failed', 'probe_id' => $probe['probe_id'], 'epoch' => $now]);
            $probeOutcome = 'failed';
            $st['probe'] = null;
        } elseif (in_array($row['state'], ['unknown', 'needs_attention', 'cancelled'], true)) {
            kh_audit($db, $insId, 'probe.no_result', ['probe_id' => $probe['probe_id'], 'instruction_state' => $row['state']]);
            kh_log(['event' => 'probe_no_result', 'probe_id' => $probe['probe_id'], 'instruction_state' => $row['state'], 'epoch' => $now]);
            $probeOutcome = 'no_result';
            $st['probe'] = null;
        }
        // received / running は継続待ち。
    }

    // C. 鮮度判定。
    $window = kh_fresh_window_sec($now);
    $lastValid = $st['last_valid_completion_epoch'];
    $fresh = $lastValid !== null && ($now - (int) $lastValid) <= $window;

    // D. 状態遷移。
    if ($fresh) {
        $st['diagnosis'] = null;
        if ($st['state'] === 'unknown' || $st['state'] === 'unavailable') {
            kh_transition($db, $st, 'recovering', 'response_resumed', $now);
            $st['recovery'] = ['started_epoch' => $now, 'valid_count' => 1, 'last_counted_epoch' => (int) $lastValid];
        } elseif ($st['state'] === 'recovering' && is_array($st['recovery'] ?? null)) {
            $rec = $st['recovery'];
            if ((int) $lastValid > (int) ($rec['last_counted_epoch'] ?? 0)) {
                $rec['valid_count'] = (int) ($rec['valid_count'] ?? 1) + 1;
                $rec['last_counted_epoch'] = (int) $lastValid;
                $st['recovery'] = $rec;
            }
            // 復帰条件: 復帰開始以降に投稿されたプローブの成功、または
            // 復帰後の有効な完了が2件（審議の「実推論探査の連続2回成功」を
            // 第一段階向けに読み替えた暫定条件）。
            $probeConfirmed = $probeOutcome === 'succeeded'
                && isset($st['last_probe_posted_epoch'])
                && (int) $st['last_probe_posted_epoch'] >= (int) ($rec['started_epoch'] ?? 0);
            if ($probeConfirmed || (int) ($rec['valid_count'] ?? 0) >= 2) {
                kh_transition($db, $st, 'ready', 'recovered', $now);
                $st['recovery'] = null;
                if (!empty($st['episode_alert'])) {
                    kh_alert($st, 'recovered', 'response_restored', $now);
                    $st['episode_alert'] = false;
                }
            }
        }
    } else {
        if ($st['state'] === 'ready') {
            kh_transition($db, $st, 'unknown', kh_queue_stopped($db) ? 'channel_stopped' : 'freshness_expired', $now);
        } elseif ($st['state'] === 'recovering') {
            kh_transition($db, $st, 'unknown', 'recovery_interrupted', $now);
            $st['recovery'] = null;
        }
        if ($st['state'] === 'unknown') {
            if (!kh_queue_stopped($db)) {
                if (!is_array($st['probe'] ?? null) && !is_array($st['diagnosis'] ?? null)) {
                    kh_post_probe($db, $st, $now);
                    $st['diagnosis'] = ['started_epoch' => $now, 'notice_sent' => false];
                } elseif (!is_array($st['probe'] ?? null) && is_array($st['diagnosis'] ?? null)
                    && $st['last_probe_posted_epoch'] !== null
                    && ($now - (int) $st['last_probe_posted_epoch']) >= kh_repost_sec()) {
                    // 診断中のプローブ喪失（結果不明・無効）: 間隔を置いて再投稿。
                    kh_post_probe($db, $st, $now);
                }
            }
            if (is_array($st['diagnosis'] ?? null)) {
                $elapsed = $now - (int) $st['diagnosis']['started_epoch'];
                if ($elapsed >= kh_notice_sec() && empty($st['diagnosis']['notice_sent'])) {
                    $st['diagnosis']['notice_sent'] = true;
                    $st['episode_alert'] = true;
                    kh_alert($st, 'diagnosis_notice', 'no_response_8min', $now);
                    kh_audit($db, null, 'health.notice', ['elapsed_sec' => $elapsed]);
                }
                if ($elapsed >= kh_cutoff_sec()) {
                    kh_transition($db, $st, 'unavailable', 'diagnosis_timeout', $now);
                    $st['diagnosis'] = null;
                    $st['episode_alert'] = true;
                    kh_alert($st, 'unavailable', 'diagnosis_timeout', $now);
                }
            }
        } elseif ($st['state'] === 'unavailable') {
            // 復旧検出のための再プローブ（未完が無い時だけ・窓間隔で）。
            if (!kh_queue_stopped($db) && !is_array($st['probe'] ?? null)
                && ($st['last_probe_posted_epoch'] === null || ($now - (int) $st['last_probe_posted_epoch']) >= $window)) {
                kh_post_probe($db, $st, $now);
            }
        }
    }

    // E. RECOVERING の確認プローブ（復帰直後に1件）。
    if ($st['state'] === 'recovering' && !is_array($st['probe'] ?? null) && !kh_queue_stopped($db)) {
        kh_post_probe($db, $st, $now);
    }

    $st['updated_epoch'] = $now;
    kh_state_save($st);
    kh_out([
        'ok' => true,
        'state' => $st['state'],
        'fresh' => $fresh,
        'window_sec' => $window,
        'last_valid_completion_epoch' => $st['last_valid_completion_epoch'],
        'probe_outcome' => $probeOutcome,
        'outstanding_probe' => is_array($st['probe'] ?? null) ? (int) $st['probe']['instruction_id'] : null,
    ]);
}

function kh_main(array $argv): void
{
    $verb = $argv[1] ?? 'tick';
    $now = time();
    switch ($verb) {
        case 'tick':
        case 'run':
            kh_tick();
            break;
        case 'status': {
            $st = kh_state_load($now);
            kh_out(['ok' => true, 'health' => $st]);
            break;
        }
        case 'stop':
        case 'resume': {
            $lock = @fopen(kh_state_path() . '.lock', 'c');
            if ($lock === false || !flock($lock, LOCK_EX)) {
                kh_fail('locked', '状態ロックを取得できません');
            }
            $st = kh_state_load($now);
            $st['monitor_stopped'] = $verb === 'stop';
            $st['updated_epoch'] = $now;
            kh_state_save($st);
            kh_log(['event' => $verb === 'stop' ? 'monitor_stop' : 'monitor_resume', 'epoch' => $now]);
            kh_out(['ok' => true, 'monitor_stopped' => $st['monitor_stopped']]);
            break;
        }
        case 'probe-now': {
            $lock = @fopen(kh_state_path() . '.lock', 'c');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                kh_fail('locked', '状態ロックを取得できません');
            }
            $st = kh_state_load($now);
            if (is_array($st['probe'] ?? null)) {
                kh_out(['ok' => true, 'posted' => false, 'reason' => 'probe_outstanding', 'instruction_id' => (int) $st['probe']['instruction_id']]);
            }
            $db = kh_db();
            if (kh_queue_stopped($db)) {
                kh_fail('stopped', 'キューの緊急停止中のため投稿できません');
            }
            $insId = kh_post_probe($db, $st, $now);
            $st['updated_epoch'] = $now;
            kh_state_save($st);
            kh_out(['ok' => true, 'posted' => true, 'instruction_id' => $insId]);
            break;
        }
        default:
            kh_fail('bad_verb', 'verb が不正です');
    }
}

try {
    kh_main($argv);
} catch (Throwable $e) {
    fwrite(STDERR, 'kaori-health error class=' . get_class($e) . ' verb=' . ($argv[1] ?? '') . "\n");
    kh_fail('internal', '内部エラーが発生しました（' . get_class($e) . '）');
}
