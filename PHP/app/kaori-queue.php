<?php

// 香里への指示チャネル: 専用キューコマンド。
//
// ムギ（MUGI WebUI）の「香里」プリセットプロジェクトへ投稿された指示は
// kaori_instructions テーブルへ入り、状態遷移はすべてこのCLI経由でのみ
// 行う（香里側に自由なDB更新権限を与えない。MAGI審議 2026-12-15 条件11）。
//
// 使い方: php kaori-queue.php <verb> [--key value ...]  (一部verbはstdinからJSON)
//   実行者（専用SSH鍵・限定コマンド）verb:
//     poll                新着・未反映・結果不明の件数と一覧（内部で期限切れ掃引も行う）
//     claim               --instruction ID            原子的に実行権を取得（世代番号付き）
//     heartbeat           --instruction ID --execution EID --generation G
//     complete            --instruction ID --execution EID --generation G   stdin: {"result":"..."}
//     fail                --instruction ID --execution EID --generation G   stdin: {"error":"..."}
//     mark-unknown        --instruction ID --execution EID --generation G   stdin: {"reason":"..."}
//     resolve-unknown     --instruction ID --verdict executed|not_executed|needs_check
//                         executed の場合は stdin: {"result":"..."}、他は {"reason":"..."}
//     reflect-retry       --instruction ID            結果登録済み・未反映分の反映のみ再試行
//     status                                          件数と停止状態
//     health-status                                   香里ヘルスチェックの現在状態（状態ファイルの読み取り専用）
//     approval-verify     --approval APID --instruction ID --op-type T --target X --content-hash H
//     approval-consume    --approval APID --instruction ID --execution EID --generation G
//                         --op-type T --target X --content-hash H
//                         （消費は実行権を持つ実行者のみ。発行は運用者経路のみ）
//   運用者（Mori／香里の通常経路）verb:
//     stop / resume                                   緊急停止（承認は全て失効）と解除
//     cancel              --instruction ID
//     approval-issue      --instruction ID --op-type T --target X --content-hash H
//
// 監査（kaori_audit）は追記専用で、トリガにより UPDATE/DELETE を禁止する。
// 監査を保存できない状態では状態遷移そのものを行わない（審議 条件27）。
// 秘密情報は引数・監査・出力のいずれにも含めない。

require_once dirname(__DIR__) . '/paths.php';

date_default_timezone_set('Asia/Tokyo');

const KAORI_LEASE_SEC = 300;          // 実行権の有効期間（5分・更新制、審議で合意）
const KAORI_START_DEADLINE_SEC = 86400; // 着手期限の初期値（通常指示24時間）
const KAORI_APPROVAL_TTL_SEC = 300;   // 重要操作の承認有効期限（初期値5分・一回限り）
const KAORI_RESULT_CAP = 100000;
const KAORI_LINK_VERBS = ['poll', 'claim', 'heartbeat', 'complete', 'fail', 'mark-unknown', 'resolve-unknown', 'reflect-retry', 'status', 'health-status', 'approval-verify', 'approval-consume'];
const KAORI_ALL_VERBS = ['poll', 'claim', 'heartbeat', 'complete', 'fail', 'mark-unknown', 'resolve-unknown', 'reflect-retry', 'status', 'health-status', 'approval-verify', 'stop', 'resume', 'cancel', 'approval-issue', 'approval-consume'];

function kaori_db_path(): string
{
    $env = getenv('KAORI_WEBUI_DB');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    return MAGI_WEBUI_DB;
}

function kaori_actor(): string
{
    $a = getenv('KAORI_ACTOR');
    return (is_string($a) && preg_match('/^[a-z0-9-]{1,32}$/', $a)) ? $a : 'operator';
}

function kaori_out(array $d, int $code = 0): void
{
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    exit($code);
}

function kaori_fail(string $errorCode, string $error, int $code = 1): void
{
    kaori_out(['ok' => false, 'error_code' => $errorCode, 'error' => $error], $code);
}

function kaori_db(): PDO
{
    $path = kaori_db_path();
    if (is_link($path)) {
        kaori_fail('db_link', 'webui db is a symlink');
    }
    $p = new PDO('sqlite:' . $path);
    $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $p->exec('PRAGMA busy_timeout=10000');
    kaori_ensure_schema($p);
    return $p;
}

function kaori_ensure_schema(PDO $p): void
{
    // WWW/index.php の wdb() と同一の定義を保つこと（投入経路が同じテーブルを使う）。
    $p->exec("CREATE TABLE IF NOT EXISTS kaori_instructions(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id INTEGER NOT NULL UNIQUE,accept_key TEXT NOT NULL UNIQUE,username TEXT NOT NULL,body TEXT NOT NULL,body_hash TEXT NOT NULL,state TEXT NOT NULL DEFAULT 'received',generation INTEGER NOT NULL DEFAULT 0,execution_id TEXT,lease_until INTEGER NOT NULL DEFAULT 0,attempts INTEGER NOT NULL DEFAULT 0,result TEXT,error_text TEXT,reflect_state TEXT NOT NULL DEFAULT 'pending',reflect_error TEXT,created_epoch INTEGER NOT NULL,start_deadline_epoch INTEGER NOT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL)");
    $p->exec("CREATE TABLE IF NOT EXISTS kaori_audit(id INTEGER PRIMARY KEY AUTOINCREMENT,instruction_id INTEGER,operation_id TEXT,execution_id TEXT,approval_id TEXT,actor TEXT NOT NULL,event TEXT NOT NULL,detail TEXT,created_at TEXT NOT NULL)");
    $p->exec("CREATE TRIGGER IF NOT EXISTS kaori_audit_no_update BEFORE UPDATE ON kaori_audit BEGIN SELECT RAISE(ABORT,'kaori_audit is append-only'); END");
    $p->exec("CREATE TRIGGER IF NOT EXISTS kaori_audit_no_delete BEFORE DELETE ON kaori_audit BEGIN SELECT RAISE(ABORT,'kaori_audit is append-only'); END");
    $p->exec("CREATE TABLE IF NOT EXISTS kaori_approvals(id TEXT PRIMARY KEY,instruction_id INTEGER NOT NULL,op_type TEXT NOT NULL,target TEXT NOT NULL,content_hash TEXT NOT NULL,issued_by TEXT NOT NULL,issued_epoch INTEGER NOT NULL,expires_epoch INTEGER NOT NULL,consumed_epoch INTEGER,revoked INTEGER NOT NULL DEFAULT 0)");
    $p->exec("CREATE TABLE IF NOT EXISTS kaori_meta(key TEXT PRIMARY KEY,value TEXT)");
}

function kaori_now_str(): string
{
    return date('Y-m-d H:i:s');
}

function kaori_audit(PDO $db, ?int $instructionId, ?string $executionId, ?string $approvalId, string $event, array $detail = []): void
{
    $detailJson = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($detailJson === false) {
        $detailJson = '{}';
    }
    $db->prepare("INSERT INTO kaori_audit(instruction_id,operation_id,execution_id,approval_id,actor,event,detail,created_at) VALUES(?,?,?,?,?,?,?,?)")
        ->execute([$instructionId, $instructionId === null ? null : 'op-' . $instructionId . '-1', $executionId, $approvalId, kaori_actor(), $event, mb_substr($detailJson, 0, 2000), kaori_now_str()]);
}

function kaori_get(PDO $db, int $id): ?array
{
    $st = $db->prepare("SELECT * FROM kaori_instructions WHERE id=?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $r ?: null;
}

function kaori_stopped(PDO $db): bool
{
    $st = $db->prepare("SELECT value FROM kaori_meta WHERE key='stopped'");
    $st->execute();
    $v = $st->fetchColumn();
    $st->closeCursor();
    return $v === '1';
}

// 実行状態とは独立した「チャットへの反映」を行う。結果登録そのものは
// 呼び出し側で完了済みであり、ここが失敗しても作業本体は再実行しない
// （審議 条件16）。戻り値: true=反映済み。
function kaori_reflect(PDO $db, array $row): bool
{
    $chatId = (int) $row['chat_id'];
    $st = $db->prepare("SELECT id,state FROM chat WHERE id=?");
    $st->execute([$chatId]);
    $chat = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if (!$chat) {
        $db->prepare("UPDATE kaori_instructions SET reflect_error=?,updated_at=? WHERE id=?")
            ->execute(['chat row not found', kaori_now_str(), (int) $row['id']]);
        return false;
    }
    $state = $row['state'];
    if ($state === 'succeeded') {
        $db->prepare("UPDATE chat SET state='done',answer=?,error_text=NULL WHERE id=?")
            ->execute([mb_substr((string) ($row['result'] ?? ''), 0, KAORI_RESULT_CAP), $chatId]);
    } elseif ($state === 'failed') {
        $db->prepare("UPDATE chat SET state='error',error_text=? WHERE id=?")
            ->execute([mb_substr((string) ($row['error_text'] ?? '実行に失敗しました'), 0, 2000), $chatId]);
    } elseif ($state === 'unknown') {
        $db->prepare("UPDATE chat SET state='error',error_text=? WHERE id=?")
            ->execute([mb_substr('結果不明： ' . (string) ($row['error_text'] ?? '実行結果を確認できませんでした') . ' 照合が取れるまで再実行しません。', 0, 2000), $chatId]);
    } elseif ($state === 'needs_attention') {
        $db->prepare("UPDATE chat SET state='error',error_text=? WHERE id=?")
            ->execute([mb_substr('要確認： ' . (string) ($row['error_text'] ?? '確認が必要です'), 0, 2000), $chatId]);
    } elseif ($state === 'cancelled') {
        $db->prepare("UPDATE chat SET state='error',error_text=? WHERE id=?")
            ->execute(['この指示は取り消されました', $chatId]);
    } elseif ($state === 'received') {
        // 照合で未実行が確認できた場合: 待ち状態へ戻す。
        $db->prepare("UPDATE chat SET state='pending',error_text=NULL WHERE id=?")->execute([$chatId]);
    } else {
        return false;
    }
    $db->prepare("UPDATE kaori_instructions SET reflect_state='reflected',reflect_error=NULL,updated_at=? WHERE id=?")
        ->execute([kaori_now_str(), (int) $row['id']]);
    kaori_notify_updated($chatId);
    return true;
}

// デーモン（127.0.0.1:4510）へ inbox.updated の配信を依頼する。ベスト
// エフォートであり、失敗しても呼び出し元の成否には影響させない
// （失敗理由は stderr にステージ名のみ残す。秘密の値は出さない）。
function kaori_notify_updated(int $chatId): void
{
    try {
        $raw = is_link(MAGI_CLIENT_SECRET) ? false : @file_get_contents(MAGI_CLIENT_SECRET, false, null, 0, 8193);
        $secret = ($raw === false || strlen($raw) > 8192) ? '' : trim($raw);
        if (!preg_match('#^[A-Za-z0-9._~+/=:-]{1,4096}$#', $secret)) {
            fwrite(STDERR, "kaori notify stage=client_secret\n");
            return;
        }
        $s = @stream_socket_client('tcp://127.0.0.1:4510', $e, $es, 3);
        if (!$s) {
            fwrite(STDERR, "kaori notify stage=connect\n");
            return;
        }
        stream_set_timeout($s, 3);
        $key = base64_encode(random_bytes(16));
        $hs = "GET / HTTP/1.1\r\nHost: 127.0.0.1:4510\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nX-Magi-Client-Secret: $secret\r\n\r\n";
        if (@fwrite($s, $hs) === false) {
            fwrite(STDERR, "kaori notify stage=handshake_write\n");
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
            fwrite(STDERR, "kaori notify stage=handshake_status\n");
            fclose($s);
            return;
        }
        $payload = json_encode(['type' => 'inbox.updated', 'chat_id' => $chatId]);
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
        // 応答（inbox.updated.sent）は短時間だけ待つ。届かなくても反映自体は完了している。
        $deadline = time() + 2;
        $data = substr($buf, strpos($buf, "\r\n\r\n") + 4);
        while (time() < $deadline) {
            if (strpos($data, 'inbox.updated.sent') !== false) {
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
        fwrite(STDERR, 'kaori notify stage=exception class=' . get_class($e) . "\n");
    }
}

// 期限切れ掃引: 実行権（リース）が切れた running は「結果不明」へ、
// 着手期限を過ぎた received は「要確認」へ遷移させる。実行権の失効は
// 未実行の証明にならないため、自動で再実行可能には戻さない（審議 条件18）。
function kaori_sweep(PDO $db): array
{
    $now = time();
    $moved = ['unknown' => 0, 'needs_attention' => 0];
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM kaori_instructions WHERE state='running' AND lease_until>0 AND lease_until<?");
        $st->execute([$now]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $st->closeCursor();
        foreach ($rows as $r) {
            $db->prepare("UPDATE kaori_instructions SET state='unknown',error_text=?,reflect_state='pending',updated_at=? WHERE id=? AND state='running'")
                ->execute(['実行権の有効期限が切れました（実行者の応答なし）', kaori_now_str(), (int) $r['id']]);
            kaori_audit($db, (int) $r['id'], $r['execution_id'], null, 'lease_expired_unknown', ['generation' => (int) $r['generation']]);
            $moved['unknown']++;
        }
        $st = $db->prepare("SELECT * FROM kaori_instructions WHERE state='received' AND start_deadline_epoch>0 AND start_deadline_epoch<?");
        $st->execute([$now]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $st->closeCursor();
        foreach ($rows as $r) {
            $db->prepare("UPDATE kaori_instructions SET state='needs_attention',error_text=?,reflect_state='pending',updated_at=? WHERE id=? AND state='received'")
                ->execute(['着手期限（24時間）を過ぎたため実行していません。再度ご指示ください', kaori_now_str(), (int) $r['id']]);
            kaori_audit($db, (int) $r['id'], null, null, 'start_deadline_expired', []);
            $moved['needs_attention']++;
        }
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        try {
            $db->exec('ROLLBACK');
        } catch (Throwable $ignored) {
        }
        throw $e;
    }
    // 反映は遷移の確定後に行う（反映失敗は reflect_state='pending' として残る）。
    $st = $db->prepare("SELECT * FROM kaori_instructions WHERE state IN ('unknown','needs_attention') AND reflect_state='pending'");
    $st->execute();
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $st->closeCursor();
    foreach ($rows as $r) {
        kaori_reflect($db, $r);
    }
    return $moved;
}

function kaori_parse_args(array $argv): array
{
    $out = [];
    for ($i = 2; $i < count($argv); $i++) {
        $a = $argv[$i];
        if (preg_match('/^--([a-z][a-z-]*)$/', $a, $m) && $i + 1 < count($argv)) {
            $out[$m[1]] = $argv[++$i];
        } else {
            kaori_fail('bad_args', '引数の形式が不正です: ' . mb_substr($a, 0, 32));
        }
    }
    return $out;
}

function kaori_stdin_json(): array
{
    $raw = stream_get_contents(STDIN);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $j = json_decode($raw, true);
    return is_array($j) ? $j : [];
}

function kaori_need_instruction(array $args): int
{
    $id = filter_var($args['instruction'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        kaori_fail('bad_args', '--instruction が不正です');
    }
    return (int) $id;
}

// 実行権の照合（実行ID・世代番号・状態）。一致しなければ遷移しない。
function kaori_need_lease(PDO $db, array $args, int $id): array
{
    $row = kaori_get($db, $id);
    if (!$row) {
        kaori_fail('not_found', '指示が見つかりません');
    }
    $eid = (string) ($args['execution'] ?? '');
    $gen = filter_var($args['generation'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($row['state'] !== 'running' || $eid === '' || $row['execution_id'] !== $eid || $gen === false || (int) $row['generation'] !== (int) $gen) {
        kaori_fail('lease_mismatch', '実行権が一致しません（状態・実行ID・世代番号を確認してください）');
    }
    return $row;
}

function kaori_main(array $argv): void
{
    $verb = $argv[1] ?? '';
    if (!in_array($verb, KAORI_ALL_VERBS, true)) {
        kaori_fail('bad_verb', 'verb が不正です');
    }
    if (in_array($verb, KAORI_LINK_VERBS, true) === false && kaori_actor() === 'kaori-link') {
        kaori_fail('forbidden_verb', 'このverbは実行者経路では使えません');
    }
    $args = kaori_parse_args($argv);
    $db = kaori_db();
    $now = time();

    switch ($verb) {
        case 'poll': {
            kaori_sweep($db);
            $claimable = [];
            if (!kaori_stopped($db)) {
                $st = $db->prepare("SELECT id,chat_id,created_epoch FROM kaori_instructions WHERE state='received' ORDER BY id LIMIT 50");
                $st->execute();
                $claimable = $st->fetchAll(PDO::FETCH_ASSOC);
                $st->closeCursor();
            }
            $st = $db->prepare("SELECT state,COUNT(*) c FROM kaori_instructions WHERE reflect_state='pending' AND state IN ('succeeded','failed','unknown','needs_attention','cancelled') GROUP BY state");
            $st->execute();
            $unreflected = $st->fetchAll(PDO::FETCH_ASSOC);
            $st->closeCursor();
            $st = $db->prepare("SELECT id,chat_id FROM kaori_instructions WHERE state='unknown' ORDER BY id LIMIT 50");
            $st->execute();
            $unknown = $st->fetchAll(PDO::FETCH_ASSOC);
            $st->closeCursor();
            kaori_out(['ok' => true, 'stopped' => kaori_stopped($db), 'claimable' => array_map(fn($r) => ['instruction_id' => (int) $r['id'], 'chat_id' => (int) $r['chat_id']], $claimable), 'unreflected' => $unreflected, 'unknown' => array_map(fn($r) => ['instruction_id' => (int) $r['id'], 'chat_id' => (int) $r['chat_id']], $unknown), 'server_epoch' => $now]);
            break;
        }
        case 'status': {
            $st = $db->prepare("SELECT state,COUNT(*) c FROM kaori_instructions GROUP BY state ORDER BY state");
            $st->execute();
            $counts = $st->fetchAll(PDO::FETCH_ASSOC);
            $st->closeCursor();
            kaori_out(['ok' => true, 'stopped' => kaori_stopped($db), 'counts' => $counts, 'server_epoch' => $now]);
            break;
        }
        case 'health-status': {
            // 香里ヘルスチェック監視役（kaori-health.php）が書く状態ファイルの
            // 読み取り専用ビュー。香里側の同期（kaori-poll-sync）が健康状態と
            // 未報告アラートを取り込むために使う。ファイルが無い・壊れている
            // 場合は available=false を返し、監視側の不在を健康と誤認させない。
            $path = getenv('KAORI_HEALTH_STATE_FILE');
            if (!is_string($path) || $path === '') {
                $path = MAGI_KAORI_HEALTH_STATE;
            }
            $health = null;
            if (!is_link($path)) {
                $raw = @file_get_contents($path);
                if ($raw !== false && trim($raw) !== '') {
                    $j = json_decode($raw, true);
                    if (is_array($j) && in_array($j['state'] ?? '', ['ready', 'unknown', 'unavailable', 'recovering'], true)) {
                        $health = $j;
                    }
                }
            }
            kaori_out(['ok' => true, 'available' => $health !== null, 'health' => $health, 'server_epoch' => $now]);
            break;
        }
        case 'claim': {
            $id = kaori_need_instruction($args);
            $db->exec('BEGIN IMMEDIATE');
            try {
                if (kaori_stopped($db)) {
                    $db->exec('ROLLBACK');
                    kaori_fail('stopped', '緊急停止中のため新規取得できません');
                }
                $row = kaori_get($db, $id);
                if (!$row) {
                    $db->exec('ROLLBACK');
                    kaori_fail('not_found', '指示が見つかりません');
                }
                if ($row['state'] !== 'received') {
                    $db->exec('ROLLBACK');
                    kaori_fail('not_claimable', 'この指示は取得できる状態ではありません: ' . $row['state']);
                }
                if ((int) $row['start_deadline_epoch'] > 0 && (int) $row['start_deadline_epoch'] < $now) {
                    $db->exec('ROLLBACK');
                    kaori_fail('deadline_passed', '着手期限を過ぎています');
                }
                $gen = (int) $row['generation'] + 1;
                $eid = 'ex-' . $id . '-' . $gen;
                $db->prepare("UPDATE kaori_instructions SET state='running',generation=?,execution_id=?,lease_until=?,attempts=attempts+1,updated_at=? WHERE id=? AND state='received'")
                    ->execute([$gen, $eid, $now + KAORI_LEASE_SEC, kaori_now_str(), $id]);
                kaori_audit($db, $id, $eid, null, 'claim', ['generation' => $gen]);
                $db->exec('COMMIT');
            } catch (Throwable $e) {
                try {
                    $db->exec('ROLLBACK');
                } catch (Throwable $ignored) {
                }
                throw $e;
            }
            $row = kaori_get($db, $id);
            kaori_out(['ok' => true, 'instruction_id' => $id, 'chat_id' => (int) $row['chat_id'], 'execution_id' => $row['execution_id'], 'generation' => (int) $row['generation'], 'lease_until' => (int) $row['lease_until'], 'body' => $row['body'], 'username' => $row['username'], 'created_at' => $row['created_at']]);
            break;
        }
        case 'heartbeat': {
            $id = kaori_need_instruction($args);
            kaori_need_lease($db, $args, $id);
            $db->prepare("UPDATE kaori_instructions SET lease_until=?,updated_at=? WHERE id=?")
                ->execute([$now + KAORI_LEASE_SEC, kaori_now_str(), $id]);
            kaori_out(['ok' => true, 'lease_until' => $now + KAORI_LEASE_SEC]);
            break;
        }
        case 'complete':
        case 'fail': {
            $id = kaori_need_instruction($args);
            $row = kaori_need_lease($db, $args, $id);
            $payload = kaori_stdin_json();
            $isComplete = $verb === 'complete';
            $text = $isComplete ? (string) ($payload['result'] ?? '') : (string) ($payload['error'] ?? '');
            if ($isComplete && trim($text) === '') {
                kaori_fail('bad_payload', 'result が空です');
            }
            if (!$isComplete && trim($text) === '') {
                $text = '実行に失敗しました（理由の記録なし）';
            }
            $db->exec('BEGIN IMMEDIATE');
            try {
                // 実行権（実行ID・世代番号・状態）を更新条件にも含め、照合と
                // 遷移の間に取消等が割り込んでも古い実行者が書けないようにする。
                if ($isComplete) {
                    $upd = $db->prepare("UPDATE kaori_instructions SET state='succeeded',result=?,reflect_state='pending',reflect_error=NULL,lease_until=0,updated_at=? WHERE id=? AND state='running' AND execution_id=? AND generation=?");
                    $upd->execute([mb_substr($text, 0, KAORI_RESULT_CAP), kaori_now_str(), $id, $row['execution_id'], (int) $row['generation']]);
                } else {
                    $upd = $db->prepare("UPDATE kaori_instructions SET state='failed',error_text=?,reflect_state='pending',reflect_error=NULL,lease_until=0,updated_at=? WHERE id=? AND state='running' AND execution_id=? AND generation=?");
                    $upd->execute([mb_substr($text, 0, 2000), kaori_now_str(), $id, $row['execution_id'], (int) $row['generation']]);
                }
                if ($upd->rowCount() !== 1) {
                    $db->exec('ROLLBACK');
                    kaori_fail('lease_mismatch', '実行権が一致しません（遷移直前に状態が変わりました）');
                }
                kaori_audit($db, $id, $row['execution_id'], null, $isComplete ? 'complete' : 'fail', ['generation' => (int) $row['generation']]);
                $db->exec('COMMIT');
            } catch (Throwable $e) {
                try {
                    $db->exec('ROLLBACK');
                } catch (Throwable $ignored) {
                }
                throw $e;
            }
            $row = kaori_get($db, $id);
            $reflected = kaori_reflect($db, $row);
            kaori_out(['ok' => true, 'state' => $row['state'], 'reflected' => $reflected]);
            break;
        }
        case 'mark-unknown': {
            $id = kaori_need_instruction($args);
            $row = kaori_need_lease($db, $args, $id);
            $payload = kaori_stdin_json();
            $reason = trim((string) ($payload['reason'] ?? ''));
            if ($reason === '') {
                $reason = '実行結果を確認できませんでした';
            }
            $db->exec('BEGIN IMMEDIATE');
            try {
                $upd = $db->prepare("UPDATE kaori_instructions SET state='unknown',error_text=?,reflect_state='pending',reflect_error=NULL,lease_until=0,updated_at=? WHERE id=? AND state='running' AND execution_id=? AND generation=?");
                $upd->execute([mb_substr($reason, 0, 1500), kaori_now_str(), $id, $row['execution_id'], (int) $row['generation']]);
                if ($upd->rowCount() !== 1) {
                    $db->exec('ROLLBACK');
                    kaori_fail('lease_mismatch', '実行権が一致しません（遷移直前に状態が変わりました）');
                }
                kaori_audit($db, $id, $row['execution_id'], null, 'mark_unknown', ['generation' => (int) $row['generation']]);
                $db->exec('COMMIT');
            } catch (Throwable $e) {
                try {
                    $db->exec('ROLLBACK');
                } catch (Throwable $ignored) {
                }
                throw $e;
            }
            $row = kaori_get($db, $id);
            $reflected = kaori_reflect($db, $row);
            kaori_out(['ok' => true, 'state' => 'unknown', 'reflected' => $reflected]);
            break;
        }
        case 'resolve-unknown': {
            $id = kaori_need_instruction($args);
            $verdict = (string) ($args['verdict'] ?? '');
            if (!in_array($verdict, ['executed', 'not_executed', 'needs_check'], true)) {
                kaori_fail('bad_args', '--verdict が不正です');
            }
            $row = kaori_get($db, $id);
            if (!$row) {
                kaori_fail('not_found', '指示が見つかりません');
            }
            if ($row['state'] !== 'unknown') {
                kaori_fail('not_unknown', 'この指示は結果不明の状態ではありません: ' . $row['state']);
            }
            $payload = kaori_stdin_json();
            $db->exec('BEGIN IMMEDIATE');
            try {
                if ($verdict === 'executed') {
                    $result = (string) ($payload['result'] ?? '');
                    if (trim($result) === '') {
                        $db->exec('ROLLBACK');
                        kaori_fail('bad_payload', 'executed の照合には result が必要です');
                    }
                    $db->prepare("UPDATE kaori_instructions SET state='succeeded',result=?,error_text=NULL,reflect_state='pending',reflect_error=NULL,updated_at=? WHERE id=? AND state='unknown'")
                        ->execute([mb_substr($result, 0, KAORI_RESULT_CAP), kaori_now_str(), $id]);
                    kaori_audit($db, $id, $row['execution_id'], null, 'reconcile.executed', ['evidence' => mb_substr((string) ($payload['evidence'] ?? ''), 0, 500)]);
                } elseif ($verdict === 'not_executed') {
                    $db->prepare("UPDATE kaori_instructions SET state='received',execution_id=NULL,lease_until=0,error_text=NULL,reflect_state='pending',reflect_error=NULL,updated_at=? WHERE id=? AND state='unknown'")
                        ->execute([kaori_now_str(), $id]);
                    kaori_audit($db, $id, $row['execution_id'], null, 'reconcile.not_executed', ['evidence' => mb_substr((string) ($payload['evidence'] ?? ''), 0, 500)]);
                } else {
                    $reason = trim((string) ($payload['reason'] ?? ''));
                    if ($reason === '') {
                        $reason = '照合だけでは実行の有無を確定できませんでした';
                    }
                    $db->prepare("UPDATE kaori_instructions SET state='needs_attention',error_text=?,reflect_state='pending',reflect_error=NULL,updated_at=? WHERE id=? AND state='unknown'")
                        ->execute([mb_substr($reason, 0, 1500), kaori_now_str(), $id]);
                    kaori_audit($db, $id, $row['execution_id'], null, 'reconcile.needs_check', []);
                }
                $db->exec('COMMIT');
            } catch (Throwable $e) {
                try {
                    $db->exec('ROLLBACK');
                } catch (Throwable $ignored) {
                }
                throw $e;
            }
            $row = kaori_get($db, $id);
            $reflected = kaori_reflect($db, $row);
            kaori_out(['ok' => true, 'state' => $row['state'], 'reflected' => $reflected]);
            break;
        }
        case 'reflect-retry': {
            $id = kaori_need_instruction($args);
            $row = kaori_get($db, $id);
            if (!$row) {
                kaori_fail('not_found', '指示が見つかりません');
            }
            if (!in_array($row['state'], ['succeeded', 'failed', 'unknown', 'needs_attention', 'cancelled', 'received'], true)) {
                kaori_fail('not_reflectable', 'この状態では反映できません: ' . $row['state']);
            }
            $reflected = kaori_reflect($db, $row);
            if ($reflected) {
                kaori_audit($db, $id, null, null, 'reflect_retry', []);
            }
            kaori_out(['ok' => $reflected, 'reflected' => $reflected, 'reflect_error' => $reflected ? null : (kaori_get($db, $id)['reflect_error'] ?? null)]);
            break;
        }
        case 'cancel': {
            $id = kaori_need_instruction($args);
            $db->exec('BEGIN IMMEDIATE');
            try {
                $row = kaori_get($db, $id);
                if (!$row) {
                    $db->exec('ROLLBACK');
                    kaori_fail('not_found', '指示が見つかりません');
                }
                if (!in_array($row['state'], ['received', 'running'], true)) {
                    $db->exec('ROLLBACK');
                    kaori_fail('not_cancellable', 'この状態では取り消せません: ' . $row['state']);
                }
                // 世代番号を進め、実行中の実行者のリースを無効化する。
                $db->prepare("UPDATE kaori_instructions SET state='cancelled',generation=generation+1,lease_until=0,reflect_state='pending',reflect_error=NULL,updated_at=? WHERE id=?")
                    ->execute([kaori_now_str(), $id]);
                kaori_audit($db, $id, $row['execution_id'], null, 'cancel', []);
                $db->exec('COMMIT');
            } catch (Throwable $e) {
                try {
                    $db->exec('ROLLBACK');
                } catch (Throwable $ignored) {
                }
                throw $e;
            }
            $row = kaori_get($db, $id);
            $reflected = kaori_reflect($db, $row);
            kaori_out(['ok' => true, 'state' => 'cancelled', 'reflected' => $reflected]);
            break;
        }
        case 'stop': {
            $db->exec('BEGIN IMMEDIATE');
            try {
                $db->prepare("INSERT INTO kaori_meta(key,value) VALUES('stopped','1') ON CONFLICT(key) DO UPDATE SET value='1'")->execute();
                $st = $db->prepare("UPDATE kaori_approvals SET revoked=1 WHERE consumed_epoch IS NULL AND revoked=0");
                $st->execute();
                $revoked = $st->rowCount();
                kaori_audit($db, null, null, null, 'emergency_stop', ['revoked_approvals' => $revoked]);
                $db->exec('COMMIT');
            } catch (Throwable $e) {
                try {
                    $db->exec('ROLLBACK');
                } catch (Throwable $ignored) {
                }
                throw $e;
            }
            kaori_out(['ok' => true, 'stopped' => true]);
            break;
        }
        case 'resume': {
            $db->prepare("INSERT INTO kaori_meta(key,value) VALUES('stopped','0') ON CONFLICT(key) DO UPDATE SET value='0'")->execute();
            kaori_audit($db, null, null, null, 'emergency_resume', []);
            kaori_out(['ok' => true, 'stopped' => false]);
            break;
        }
        case 'approval-issue': {
            $id = kaori_need_instruction($args);
            $opType = mb_substr(trim((string) ($args['op-type'] ?? '')), 0, 64);
            $target = mb_substr(trim((string) ($args['target'] ?? '')), 0, 500);
            $hash = (string) ($args['content-hash'] ?? '');
            if ($opType === '' || $target === '' || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
                kaori_fail('bad_args', '承認の発行には op-type / target / content-hash(sha256) が必要です');
            }
            $row = kaori_get($db, $id);
            if (!$row) {
                kaori_fail('not_found', '指示が見つかりません');
            }
            $apid = 'ap-' . bin2hex(random_bytes(8));
            $db->exec('BEGIN IMMEDIATE');
            try {
                $db->prepare("INSERT INTO kaori_approvals(id,instruction_id,op_type,target,content_hash,issued_by,issued_epoch,expires_epoch) VALUES(?,?,?,?,?,?,?,?)")
                    ->execute([$apid, $id, $opType, $target, $hash, kaori_actor(), $now, $now + KAORI_APPROVAL_TTL_SEC]);
                kaori_audit($db, $id, null, $apid, 'approval.issue', ['op_type' => $opType, 'target' => $target, 'content_hash' => $hash, 'expires_epoch' => $now + KAORI_APPROVAL_TTL_SEC]);
                $db->exec('COMMIT');
            } catch (Throwable $e) {
                try {
                    $db->exec('ROLLBACK');
                } catch (Throwable $ignored) {
                }
                throw $e;
            }
            kaori_out(['ok' => true, 'approval_id' => $apid, 'expires_epoch' => $now + KAORI_APPROVAL_TTL_SEC]);
            break;
        }
        case 'approval-verify':
        case 'approval-consume': {
            $apid = (string) ($args['approval'] ?? '');
            if (!preg_match('/^ap-[a-f0-9]{16}$/', $apid)) {
                kaori_fail('bad_args', '--approval が不正です');
            }
            $st = $db->prepare("SELECT * FROM kaori_approvals WHERE id=?");
            $st->execute([$apid]);
            $ap = $st->fetch(PDO::FETCH_ASSOC);
            $st->closeCursor();
            if (!$ap) {
                kaori_out(['ok' => true, 'valid' => false, 'reason' => 'not_found']);
            }
            $id = kaori_need_instruction($args);
            $opType = (string) ($args['op-type'] ?? '');
            $target = (string) ($args['target'] ?? '');
            $hash = (string) ($args['content-hash'] ?? '');
            $reason = null;
            if ((int) $ap['instruction_id'] !== $id) {
                $reason = 'instruction_mismatch';
            } elseif ($ap['op_type'] !== $opType) {
                $reason = 'op_type_mismatch';
            } elseif ($ap['target'] !== $target) {
                $reason = 'target_mismatch';
            } elseif (!hash_equals((string) $ap['content_hash'], $hash)) {
                $reason = 'content_mismatch';
            } elseif ((int) $ap['revoked'] === 1) {
                $reason = 'revoked';
            } elseif ($ap['consumed_epoch'] !== null) {
                $reason = 'already_consumed';
            } elseif ((int) $ap['expires_epoch'] < $now) {
                $reason = 'expired';
            }
            if ($verb === 'approval-verify') {
                kaori_out(['ok' => true, 'valid' => $reason === null, 'reason' => $reason]);
            }
            if ($reason !== null) {
                kaori_fail('approval_invalid', '承認が有効ではありません: ' . $reason);
            }
            // 消費は実行開始時に、実行権を持つ実行者だけが行える。
            $row = kaori_need_lease($db, $args, $id);
            $db->exec('BEGIN IMMEDIATE');
            try {
                $upd = $db->prepare("UPDATE kaori_approvals SET consumed_epoch=? WHERE id=? AND consumed_epoch IS NULL AND revoked=0 AND expires_epoch>=?");
                $upd->execute([$now, $apid, $now]);
                if ($upd->rowCount() !== 1) {
                    $db->exec('ROLLBACK');
                    kaori_fail('approval_invalid', '承認を消費できませんでした（競合または失効）');
                }
                kaori_audit($db, $id, $row['execution_id'], $apid, 'approval.consume', ['op_type' => $opType, 'target' => $target]);
                $db->exec('COMMIT');
            } catch (Throwable $e) {
                try {
                    $db->exec('ROLLBACK');
                } catch (Throwable $ignored) {
                }
                throw $e;
            }
            kaori_out(['ok' => true, 'consumed' => true, 'approval_id' => $apid]);
            break;
        }
    }
}

try {
    kaori_main($argv);
} catch (Throwable $e) {
    fwrite(STDERR, 'kaori-queue error class=' . get_class($e) . ' verb=' . ($argv[1] ?? '') . "\n");
    kaori_fail('internal', '内部エラーが発生しました（' . get_class($e) . '）');
}
