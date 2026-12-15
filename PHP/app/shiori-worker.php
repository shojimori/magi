#!/usr/bin/env php
<?php
// shiori-worker.php — ムギ（MUGI WebUI）「栞」プリセットの実行者。
//
// 「栞」プロジェクトへの投稿は Codex ワーカーにも香里（Muse）にも送らず、
// daemon の 'local'スロット（PC0025 の Qwen4 閉域ワーカー）へ mode='closed'
// タスクとして渡し、応答をそのままチャットへ書き戻す。それ以外の能力は
// このプログラムに存在しない：ファイル操作・外部送信・push・デプロイ等の
// コード経路は一切持たず、指示文はローカルLLMへのプロンプトとしてのみ使う
// （既定拒否。読み取り・文章生成の範囲に限定）。
//
// 姉妹間の設計原則（Mori, 2026-12-15）: 知識は全姉妹で共有、能力も共有、
// ペルソナは分ける。本ワーカーは共有知識（Wiki）を読み取り専用で文脈として
// 添付する（書き込みはしない）。ペルソナはペルソナWiki
// （persona-wiki/shiori.md の「プロンプト用ペルソナ」節）から読み込んで
// 固定文として先頭に置く（ペルソナ文言をここに埋め込まない）。ペルソナ
// Wikiは知識Wikiとは別の置き場であり、知識添付の対象には絶対に含めない。
//
// 状態遷移はこのコマンドだけが行う（WebUI は受付のみ）。遷移と監査記録は
// 同一トランザクションで行い、監査を書けない場合は遷移しない。監査は
// 追記型（UPDATE/DELETE をトリガで遮断）。実行権は世代番号＋リースで
// 原子的に取得し、結果が分からない場合は「結果不明」として再実行しない。
//
// 使い方:
//   shiori-worker.php run      掃引→（停止中でなければ）1件実行または継続
//   shiori-worker.php status   状態別の件数と停止状態（JSON）
//   shiori-worker.php stop     緊急停止（このコマンドは運用者経路）
//   shiori-worker.php resume   停止解除（同上）
//
// 環境変数（テスト用）: SHIORI_WEBUI_DB / SHIORI_QUEUE_DB でDBパスを差し替え、
// SHIORI_ACTOR で監査の actor を上書きする。
declare(strict_types=1);

require_once dirname(__DIR__) . '/paths.php';

const SHIORI_LEASE_SECONDS = 900;
const SHIORI_WAIT_SECONDS = 600;   // 1回の run でタスク完了を待つ上限（超過時は次回 run が継続）
const SHIORI_RESULT_CAP = 10000;
const SHIORI_ENQUEUE_MAX_ATTEMPTS = 10;

function shiori_now_str(): string
{
    return (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
}

function shiori_db_path(): string
{
    $env = getenv('SHIORI_WEBUI_DB');
    if (is_string($env) && $env !== '' && !is_link($env)) {
        return $env;
    }
    return MAGI_WEBUI_DB;
}

function shiori_queue_db_path(): string
{
    $env = getenv('SHIORI_QUEUE_DB');
    if (is_string($env) && $env !== '' && !is_link($env)) {
        return $env;
    }
    return MAGI_QUEUE_DB;
}

function shiori_db(): PDO
{
    $db = new PDO('sqlite:' . shiori_db_path());
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('PRAGMA busy_timeout=5000');
    shiori_ensure_schema($db);
    return $db;
}

// WWW/index.php の wdb() と同一の定義（片方を変えたら他方も変えること）。
function shiori_ensure_schema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS shiori_instructions(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id INTEGER NOT NULL UNIQUE,accept_key TEXT NOT NULL UNIQUE,username TEXT NOT NULL,body TEXT NOT NULL,body_hash TEXT NOT NULL,state TEXT NOT NULL DEFAULT 'received',generation INTEGER NOT NULL DEFAULT 0,execution_id TEXT,lease_until INTEGER NOT NULL DEFAULT 0,attempts INTEGER NOT NULL DEFAULT 0,task_id INTEGER,result TEXT,error_text TEXT,reflect_state TEXT NOT NULL DEFAULT 'pending',reflect_error TEXT,created_epoch INTEGER NOT NULL,start_deadline_epoch INTEGER NOT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS shiori_audit(id INTEGER PRIMARY KEY AUTOINCREMENT,instruction_id INTEGER,operation_id TEXT,execution_id TEXT,approval_id TEXT,actor TEXT NOT NULL,event TEXT NOT NULL,detail TEXT,created_at TEXT NOT NULL)");
    $db->exec("CREATE TRIGGER IF NOT EXISTS shiori_audit_no_update BEFORE UPDATE ON shiori_audit BEGIN SELECT RAISE(ABORT,'shiori_audit is append-only'); END");
    $db->exec("CREATE TRIGGER IF NOT EXISTS shiori_audit_no_delete BEFORE DELETE ON shiori_audit BEGIN SELECT RAISE(ABORT,'shiori_audit is append-only'); END");
    $db->exec("CREATE TABLE IF NOT EXISTS shiori_meta(key TEXT PRIMARY KEY,value TEXT)");
}

function shiori_actor(string $default): string
{
    $env = getenv('SHIORI_ACTOR');
    return is_string($env) && $env !== '' ? $env : $default;
}

function shiori_audit(PDO $db, ?int $insId, ?string $opId, ?string $execId, string $actor, string $event, ?array $detail): void
{
    $db->prepare("INSERT INTO shiori_audit(instruction_id,operation_id,execution_id,approval_id,actor,event,detail,created_at) VALUES(?,?,?,NULL,?,?,?,?)")
        ->execute([$insId, $opId, $execId, $actor, $event, $detail === null ? null : (json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}'), shiori_now_str()]);
}

function shiori_stopped(PDO $db): bool
{
    $st = $db->prepare("SELECT value FROM shiori_meta WHERE key='stopped'");
    $st->execute();
    $v = $st->fetchColumn();
    $st->closeCursor();
    return $v === '1';
}

// チャット行への反映（指示行と同一DBのため、呼び出し側のトランザクション内で
// 原子的に行う）。状態遷移の文言は香里チャネルと揃える。
function shiori_reflect_chat(PDO $db, array $row): void
{
    $chatId = (int) $row['chat_id'];
    $state = (string) $row['state'];
    if ($state === 'succeeded') {
        $db->prepare("UPDATE chat SET state='done',answer=?,error_text=NULL WHERE id=?")
            ->execute([mb_substr((string) ($row['result'] ?? ''), 0, SHIORI_RESULT_CAP), $chatId]);
    } elseif ($state === 'failed') {
        $db->prepare("UPDATE chat SET state='error',error_text=? WHERE id=?")
            ->execute([mb_substr((string) ($row['error_text'] ?? '実行に失敗しました'), 0, 2000), $chatId]);
    } elseif ($state === 'unknown') {
        $db->prepare("UPDATE chat SET state='error',error_text=? WHERE id=?")
            ->execute([mb_substr('結果不明： ' . (string) ($row['error_text'] ?? '実行結果を確認できませんでした') . ' 照合が取れるまで再実行しません。', 0, 2000), $chatId]);
    } elseif ($state === 'needs_attention') {
        $db->prepare("UPDATE chat SET state='error',error_text=? WHERE id=?")
            ->execute([mb_substr('要確認： ' . (string) ($row['error_text'] ?? '確認が必要です'), 0, 2000), $chatId]);
    }
}

// 期限切れ掃引: リースが切れた running は「結果不明」（未実行の証明には
// ならない）、受付期限（24時間）を過ぎた received は要確認へ。
function shiori_sweep(PDO $db, string $actor): void
{
    $now = time();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM shiori_instructions WHERE state='running' AND lease_until>0 AND lease_until<?");
        $st->execute([$now]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $st->closeCursor();
        foreach ($rows as $row) {
            $upd = $db->prepare("UPDATE shiori_instructions SET state='unknown',error_text=?,reflect_state='reflected',updated_at=? WHERE id=? AND state='running'");
            $upd->execute(['実行権のリースが失効し、結果を確認できませんでした', shiori_now_str(), (int) $row['id']]);
            if ($upd->rowCount() === 1) {
                $row['state'] = 'unknown';
                $row['error_text'] = '実行権のリースが失効し、結果を確認できませんでした';
                shiori_reflect_chat($db, $row);
                shiori_audit($db, (int) $row['id'], 'op-' . (int) $row['id'] . '-' . (int) $row['generation'], $row['execution_id'] ?? null, $actor, 'lease_expired_unknown', ['task_id' => $row['task_id'] ?? null]);
            }
        }
        $st = $db->prepare("SELECT * FROM shiori_instructions WHERE state='received' AND start_deadline_epoch<?");
        $st->execute([$now]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $st->closeCursor();
        foreach ($rows as $row) {
            $upd = $db->prepare("UPDATE shiori_instructions SET state='needs_attention',error_text=?,reflect_state='reflected',updated_at=? WHERE id=? AND state='received'");
            $upd->execute(['受付期限（24時間）を過ぎたため実行されませんでした', shiori_now_str(), (int) $row['id']]);
            if ($upd->rowCount() === 1) {
                $row['state'] = 'needs_attention';
                $row['error_text'] = '受付期限（24時間）を過ぎたため実行されませんでした';
                shiori_reflect_chat($db, $row);
                shiori_audit($db, (int) $row['id'], 'op-' . (int) $row['id'] . '-' . (int) $row['generation'], null, $actor, 'start_deadline_passed', null);
            }
        }
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $e;
    }
}

function shiori_claim(PDO $db, string $actor): ?array
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM shiori_instructions WHERE state='received' ORDER BY id LIMIT 1");
        $st->execute();
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!$row) {
            $db->exec('COMMIT');
            return null;
        }
        $gen = (int) $row['generation'] + 1;
        $execId = 'ex-' . (int) $row['id'] . '-' . $gen;
        $upd = $db->prepare("UPDATE shiori_instructions SET state='running',generation=?,execution_id=?,lease_until=?,attempts=attempts+1,updated_at=? WHERE id=? AND state='received'");
        $upd->execute([$gen, $execId, time() + SHIORI_LEASE_SECONDS, shiori_now_str(), (int) $row['id']]);
        if ($upd->rowCount() !== 1) {
            $db->exec('ROLLBACK');
            return null;
        }
        shiori_audit($db, (int) $row['id'], 'op-' . (int) $row['id'] . '-' . $gen, $execId, $actor, 'claimed', null);
        $db->exec('COMMIT');
        $row['generation'] = $gen;
        $row['execution_id'] = $execId;
        $row['state'] = 'running';
        return $row;
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $e;
    }
}

// 実行権を保持したまま終端状態へ遷移させる（結果登録＋チャット反映＋監査を
// 1トランザクションで）。実行権が一致しなければ何もしない。
function shiori_finish(PDO $db, array $row, string $finalState, ?string $result, ?string $errorText, string $actor, string $event): bool
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $upd = $db->prepare("UPDATE shiori_instructions SET state=?,result=?,error_text=?,reflect_state='reflected',reflect_error=NULL,updated_at=? WHERE id=? AND state='running' AND execution_id=? AND generation=?");
        $upd->execute([$finalState, $result, $errorText, shiori_now_str(), (int) $row['id'], (string) $row['execution_id'], (int) $row['generation']]);
        if ($upd->rowCount() !== 1) {
            $db->exec('ROLLBACK');
            return false;
        }
        $row['state'] = $finalState;
        $row['result'] = $result;
        $row['error_text'] = $errorText;
        shiori_reflect_chat($db, $row);
        shiori_audit($db, (int) $row['id'], 'op-' . (int) $row['id'] . '-' . (int) $row['generation'], (string) $row['execution_id'], $actor, $event, ['task_id' => $row['task_id'] ?? null]);
        $db->exec('COMMIT');
        return true;
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $e;
    }
}

function shiori_release_claim(PDO $db, array $row, string $actor): void
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare("UPDATE shiori_instructions SET state='received',execution_id=NULL,lease_until=0,updated_at=? WHERE id=? AND state='running' AND execution_id=? AND generation=?")
            ->execute([shiori_now_str(), (int) $row['id'], (string) $row['execution_id'], (int) $row['generation']]);
        shiori_audit($db, (int) $row['id'], 'op-' . (int) $row['id'] . '-' . (int) $row['generation'], (string) $row['execution_id'], $actor, 'enqueue_retry', null);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $e;
    }
}

// daemon (127.0.0.1:4510) への最小 WebSocket クライアント。接続合言葉は
// 接続用の資格情報であり、本人識別の根拠ではない（値は記録しない）。
// WWW/index.php の daemon_send と同じ手順。
function shiori_ws_connect()
{
    $s = @stream_socket_client('tcp://127.0.0.1:4510', $e, $es, 5);
    if (!$s) {
        return null;
    }
    stream_set_timeout($s, 10);
    $raw = is_link(MAGI_CLIENT_SECRET) ? false : @file_get_contents(MAGI_CLIENT_SECRET, false, null, 0, 8193);
    $secret = ($raw === false || strlen($raw) > 8192) ? '' : trim($raw);
    if (!preg_match('#^[A-Za-z0-9._~+/=:-]{1,4096}$#', $secret)) {
        fclose($s);
        return null;
    }
    $key = base64_encode(random_bytes(16));
    $hs = "GET / HTTP/1.1\r\nHost: 127.0.0.1:4510\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nX-Magi-Client-Secret: $secret\r\n\r\n";
    if (@fwrite($s, $hs) === false) {
        fclose($s);
        return null;
    }
    $buf = '';
    while (strpos($buf, "\r\n\r\n") === false) {
        $c = @fread($s, 4096);
        if ($c === '' || $c === false || strlen($buf) > 65536) {
            fclose($s);
            return null;
        }
        $buf .= $c;
    }
    if (!preg_match('#^HTTP/1\.[01] 101\b#', $buf)) {
        fclose($s);
        return null;
    }
    return [$s, substr($buf, strpos($buf, "\r\n\r\n") + 4)];
}

function shiori_ws_send($s, array $msg): bool
{
    $payload = json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($payload === false) {
        return false;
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
    $bytes = $head . $mask . $masked;
    $off = 0;
    $n = strlen($bytes);
    while ($off < $n) {
        $w = @fwrite($s, substr($bytes, $off));
        if ($w === false || $w === 0) {
            return false;
        }
        $off += $w;
    }
    return true;
}

// フレームを読み、JSON イベントを返す。$wantEvent に一致したら即返す。
function shiori_ws_read_event($s, string $pending, int $timeoutSec, string $wantEvent): ?array
{
    $data = $pending;
    $frag = '';
    $deadline = time() + $timeoutSec;
    while (time() < $deadline) {
        if (strlen($data) > 2097152) {
            return null;
        }
        $c = @fread($s, 65536);
        if ($c === '' || $c === false) {
            if (feof($s)) {
                return null;
            }
            continue;
        }
        $data .= $c;
        while (strlen($data) >= 2) {
            $b0 = ord($data[0]);
            $fin = ($b0 & 0x80) !== 0;
            $opcode = $b0 & 0x0f;
            $b1 = ord($data[1]);
            $maskedFrame = ($b1 & 0x80) !== 0;
            $pl = $b1 & 0x7f;
            $off = 2;
            if ($pl === 126) {
                if (strlen($data) < 4) break;
                $pl = unpack('n', substr($data, 2, 2))[1];
                $off = 4;
            } elseif ($pl === 127) {
                if (strlen($data) < 10) break;
                $parts = unpack('N2', substr($data, 2, 8));
                if ($parts[1] !== 0) return null;
                $pl = $parts[2];
                $off = 10;
            }
            $maskKey = '';
            if ($maskedFrame) {
                if (strlen($data) < $off + 4) break;
                $maskKey = substr($data, $off, 4);
                $off += 4;
            }
            if ($pl > 1048576) return null;
            if (strlen($data) < $off + $pl) break;
            $frame = substr($data, $off, $pl);
            $data = substr($data, $off + $pl);
            if ($maskedFrame) {
                for ($i = 0; $i < $pl; $i++) {
                    $frame[$i] = $frame[$i] ^ $maskKey[$i % 4];
                }
            }
            if ($opcode === 9 || $opcode === 10) continue;
            if ($opcode === 0) {
                $frag .= $frame;
                if (strlen($frag) > 1048576) return null;
                if (!$fin) continue;
                $frame = $frag;
                $frag = '';
            } elseif (!$fin) {
                $frag = $frame;
                continue;
            }
            $j = json_decode($frame, true);
            if (is_array($j) && ($j['event'] ?? '') === $wantEvent) {
                return $j;
            }
        }
    }
    return null;
}

// ペルソナをペルソナWiki（persona-wiki/shiori.md）から読み込む。
// 「プロンプト用ペルソナ」節（PERSONA_PROMPT_BEGIN/END マーカーの間）を
// 固定文として使う。ペルソナ文言はこのコードに埋め込まない。
// 戻り値: [ペルソナ文, 版を表すファイル全体のSHA-256（読めない場合はnull）]
function shiori_load_persona(): array
{
    try {
        $content = @file_get_contents(MAGI_PERSONA_WIKI_DIR . '/shiori.md');
        if (!is_string($content) || $content === '') {
            return ['', null];
        }
        $beginMark = '<!-- PERSONA_PROMPT_BEGIN -->';
        $endMark = '<!-- PERSONA_PROMPT_END -->';
        $begin = strpos($content, $beginMark);
        $end = strpos($content, $endMark);
        if ($begin === false || $end === false || $end <= $begin) {
            return ['', null];
        }
        $text = trim(substr($content, $begin + strlen($beginMark), $end - $begin - strlen($beginMark)));
        if ($text === '') {
            return ['', null];
        }
        return [$text, hash('sha256', $content)];
    } catch (Throwable $e) {
        fwrite(STDERR, 'shiori persona stage=read class=' . get_class($e) . "\n");
        return ['', null];
    }
}

// プロンプトを組み立てる: [ペルソナ（ペルソナWikiから固定文）]＋
// [共有知識（Wiki）の文脈]＋[指示]。
// 知識の文脈は知識Wiki（MAGI_WIKI_DIR）からのみ作る。読み取り専用・
// 上限付き・決定的な簡易抽出: 索引の抜粋と、指示文の語と一致したページ
// （最大2件）の抜粋を添付する。ペルソナWiki（MAGI_PERSONA_WIKI_DIR）は
// 知識添付の対象に絶対に含めない（置き場所が別であることに加え、抽出時
// にも実パスで明示的に除外する）。
// Wiki が読めない場合は文脈なしで続行する（知識の取得失敗で指示を失敗に
// しない）。戻り値: [プロンプト全体, 添付したWikiファイル名の配列,
// ペルソナの版ハッシュ（読めない場合はnull）]
function shiori_build_prompt(string $body): array
{
    [$persona, $personaVersion] = shiori_load_persona();
    $used = [];
    $block = '';
    try {
        $dir = MAGI_WIKI_DIR;
        $index = @file_get_contents($dir . '/index.md');
        if (is_string($index) && $index !== '') {
            $block .= mb_substr($index, 0, 2500) . "\n";
            $used[] = 'index.md';
        }
        // 指示文から検索語を作る（英数語は3文字以上、漢字・カタカナの連なりは2文字以上）。
        $terms = [];
        if (preg_match_all('/[A-Za-z0-9]{3,}/', $body, $m)) {
            foreach ($m[0] as $t) {
                $terms[mb_strtolower($t)] = true;
            }
        }
        if (preg_match_all('/[\p{Han}\p{Katakana}ー]{2,}/u', $body, $m)) {
            foreach ($m[0] as $t) {
                $terms[$t] = true;
            }
        }
        $terms = array_keys($terms);
        if ($terms !== []) {
            $personaDir = realpath(MAGI_PERSONA_WIKI_DIR);
            $scored = [];
            foreach (glob($dir . '/*.md') ?: [] as $f) {
                // ペルソナWiki配下のファイルは知識として添付しない。
                $rp = realpath($f);
                if ($personaDir !== false && $rp !== false && str_starts_with($rp, $personaDir . '/')) {
                    continue;
                }
                $name = basename($f);
                if ($name === 'index.md') {
                    continue;
                }
                $content = @file_get_contents($f);
                if (!is_string($content) || $content === '') {
                    continue;
                }
                $hay = $name . "\n" . mb_substr($content, 0, 20000);
                $score = 0;
                foreach ($terms as $t) {
                    if (mb_stripos($hay, $t) !== false) {
                        $score++;
                    }
                }
                if ($score > 0) {
                    $scored[] = [$score, $name, $content];
                }
            }
            usort($scored, fn($a, $b) => $b[0] <=> $a[0] ?: strcmp($a[1], $b[1]));
            foreach (array_slice($scored, 0, 2) as [, $name, $content]) {
                $block .= "\n--- wiki/" . $name . " ---\n" . mb_substr($content, 0, 3000) . "\n";
                $used[] = $name;
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'shiori knowledge stage=read class=' . get_class($e) . "\n");
        $block = '';
        $used = [];
    }
    $prompt = $body;
    if ($block !== '') {
        $prompt = "【共有知識（Wiki）】\n" . $block . "\n【指示】\n" . $body;
    }
    if ($persona !== '') {
        $prompt = "【ペルソナ】\n" . $persona . "\n\n" . $prompt;
    }
    return [$prompt, $used, $personaVersion];
}

// closed タスクを daemon 経由で投入する。
// 戻り値: ['stage'=>'enqueued','id'=>N] / ['stage'=>'not_sent'] / ['stage'=>'sent_unconfirmed']
function shiori_enqueue_closed(string $prompt): array
{
    $conn = shiori_ws_connect();
    if ($conn === null) {
        return ['stage' => 'not_sent'];
    }
    [$s, $pending] = $conn;
    if (!shiori_ws_send($s, ['type' => 'enqueue', 'prompt' => $prompt, 'priority' => 5, 'mode' => 'closed'])) {
        fclose($s);
        return ['stage' => 'sent_unconfirmed'];
    }
    $ev = shiori_ws_read_event($s, $pending, 10, 'enqueued');
    fclose($s);
    if ($ev === null) {
        return ['stage' => 'sent_unconfirmed'];
    }
    $id = isset($ev['id']) && is_numeric($ev['id']) ? (int) $ev['id'] : 0;
    if ($id <= 0) {
        return ['stage' => 'sent_unconfirmed'];
    }
    return ['stage' => 'enqueued', 'id' => $id];
}

function shiori_task_row(int $taskId): ?array
{
    $q = new PDO('sqlite:' . shiori_queue_db_path());
    $q->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $q->exec('PRAGMA busy_timeout=5000');
    $st = $q->prepare("SELECT substr(status,1,32) AS status,substr(result,1,20000) AS result,substr(finish_kind,1,64) AS finish_kind FROM tasks WHERE id=? AND mode='closed'");
    $st->execute([$taskId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $row ?: null;
}

// 結果反映を WebUI へ知らせる（ベストエフォート。失敗しても成否に影響しない）。
function shiori_notify_updated(int $chatId): void
{
    try {
        $conn = shiori_ws_connect();
        if ($conn === null) {
            return;
        }
        [$s, $pending] = $conn;
        stream_set_timeout($s, 3);
        if (shiori_ws_send($s, ['type' => 'inbox.updated', 'chat_id' => $chatId])) {
            $data = $pending;
            $deadline = time() + 2;
            while (time() < $deadline && strpos($data, 'inbox.updated.sent') === false) {
                $c = @fread($s, 65536);
                if ($c === '' || $c === false) {
                    if (feof($s)) break;
                    continue;
                }
                $data .= $c;
            }
        }
        fclose($s);
    } catch (Throwable $e) {
        fwrite(STDERR, 'shiori notify stage=exception class=' . get_class($e) . "\n");
    }
}

function shiori_cmd_run(): int
{
    $actor = shiori_actor('shiori-worker');
    $db = shiori_db();
    shiori_sweep($db, $actor);
    if (shiori_stopped($db)) {
        echo json_encode(['ok' => true, 'stopped' => true], JSON_UNESCAPED_UNICODE) . "\n";
        return 0;
    }
    // 継続中の指示（タスク投入済み）を優先する。
    $st = $db->prepare("SELECT * FROM shiori_instructions WHERE state='running' AND task_id IS NOT NULL ORDER BY id LIMIT 1");
    $st->execute();
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if (!$row) {
        $row = shiori_claim($db, $actor);
        if ($row === null) {
            echo json_encode(['ok' => true, 'idle' => true], JSON_UNESCAPED_UNICODE) . "\n";
            return 0;
        }
    }
    $insId = (int) $row['id'];
    if (empty($row['task_id'])) {
        [$prompt, $knowledgeFiles, $personaVersion] = shiori_build_prompt((string) $row['body']);
        $r = shiori_enqueue_closed($prompt);
        if ($r['stage'] === 'not_sent') {
            if ((int) $row['attempts'] >= SHIORI_ENQUEUE_MAX_ATTEMPTS) {
                shiori_finish($db, $row, 'failed', null, 'デーモンへ接続できなかったため実行できませんでした', $actor, 'failed');
                shiori_notify_updated((int) $row['chat_id']);
                echo json_encode(['ok' => true, 'instruction' => $insId, 'state' => 'failed', 'reason' => 'daemon_unreachable'], JSON_UNESCAPED_UNICODE) . "\n";
            } else {
                shiori_release_claim($db, $row, $actor);
                echo json_encode(['ok' => true, 'instruction' => $insId, 'state' => 'released', 'reason' => 'daemon_unreachable'], JSON_UNESCAPED_UNICODE) . "\n";
            }
            return 0;
        }
        if ($r['stage'] !== 'enqueued') {
            shiori_finish($db, $row, 'unknown', null, 'タスク投入の応答を確認できなかったため、結果不明として記録しました', $actor, 'unknown');
            shiori_notify_updated((int) $row['chat_id']);
            echo json_encode(['ok' => true, 'instruction' => $insId, 'state' => 'unknown', 'reason' => 'enqueue_unconfirmed'], JSON_UNESCAPED_UNICODE) . "\n";
            return 0;
        }
        $taskId = (int) $r['id'];
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->prepare("UPDATE shiori_instructions SET task_id=?,lease_until=?,updated_at=? WHERE id=? AND state='running' AND execution_id=? AND generation=?")
                ->execute([$taskId, time() + SHIORI_LEASE_SECONDS, shiori_now_str(), $insId, (string) $row['execution_id'], (int) $row['generation']]);
            shiori_audit($db, $insId, 'op-' . $insId . '-' . (int) $row['generation'], (string) $row['execution_id'], $actor, 'task_enqueued', ['task_id' => $taskId, 'knowledge' => $knowledgeFiles, 'persona' => $personaVersion]);
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $e;
        }
        $row['task_id'] = $taskId;
    }
    // タスクの完了を待つ（リースを延長しながら）。
    $taskId = (int) $row['task_id'];
    $deadline = time() + SHIORI_WAIT_SECONDS;
    $lastBeat = time();
    while (true) {
        $t = null;
        try {
            $t = shiori_task_row($taskId);
        } catch (Throwable $e) {
            fwrite(STDERR, 'shiori task poll stage=read class=' . get_class($e) . "\n");
        }
        if ($t === null) {
            shiori_finish($db, $row, 'unknown', null, '投入したタスクを確認できなかったため、結果不明として記録しました', $actor, 'unknown');
            shiori_notify_updated((int) $row['chat_id']);
            echo json_encode(['ok' => true, 'instruction' => $insId, 'state' => 'unknown', 'reason' => 'task_row_missing'], JSON_UNESCAPED_UNICODE) . "\n";
            return 0;
        }
        $status = (string) $t['status'];
        if ($status === 'done') {
            $result = trim((string) ($t['result'] ?? ''));
            if ($result === '') {
                shiori_finish($db, $row, 'failed', null, 'ローカルLLMの応答が空でした', $actor, 'failed');
                echo json_encode(['ok' => true, 'instruction' => $insId, 'state' => 'failed', 'reason' => 'empty_result'], JSON_UNESCAPED_UNICODE) . "\n";
            } else {
                shiori_finish($db, $row, 'succeeded', $result, null, $actor, 'succeeded');
                echo json_encode(['ok' => true, 'instruction' => $insId, 'state' => 'succeeded', 'task_id' => $taskId], JSON_UNESCAPED_UNICODE) . "\n";
            }
            shiori_notify_updated((int) $row['chat_id']);
            return 0;
        }
        if ($status !== 'queued' && $status !== 'running') {
            $fk = (string) ($t['finish_kind'] ?? '');
            shiori_finish($db, $row, 'failed', null, 'ローカルLLMタスクが失敗しました' . ($fk !== '' ? '（' . $fk . '）' : ''), $actor, 'failed');
            shiori_notify_updated((int) $row['chat_id']);
            echo json_encode(['ok' => true, 'instruction' => $insId, 'state' => 'failed', 'reason' => 'task_failed'], JSON_UNESCAPED_UNICODE) . "\n";
            return 0;
        }
        if (time() >= $deadline) {
            $db->prepare("UPDATE shiori_instructions SET lease_until=?,updated_at=? WHERE id=? AND state='running' AND execution_id=? AND generation=?")
                ->execute([time() + SHIORI_LEASE_SECONDS, shiori_now_str(), $insId, (string) $row['execution_id'], (int) $row['generation']]);
            echo json_encode(['ok' => true, 'instruction' => $insId, 'state' => 'waiting', 'task_id' => $taskId], JSON_UNESCAPED_UNICODE) . "\n";
            return 0;
        }
        if (time() - $lastBeat >= 60) {
            $lastBeat = time();
            $db->prepare("UPDATE shiori_instructions SET lease_until=?,updated_at=? WHERE id=? AND state='running' AND execution_id=? AND generation=?")
                ->execute([time() + SHIORI_LEASE_SECONDS, shiori_now_str(), $insId, (string) $row['execution_id'], (int) $row['generation']]);
        }
        sleep(2);
    }
}

function shiori_cmd_status(): int
{
    $db = shiori_db();
    $st = $db->prepare("SELECT state,COUNT(*) c FROM shiori_instructions GROUP BY state ORDER BY state");
    $st->execute();
    $counts = $st->fetchAll(PDO::FETCH_ASSOC);
    $st->closeCursor();
    echo json_encode(['ok' => true, 'stopped' => shiori_stopped($db), 'counts' => $counts, 'server_epoch' => time()], JSON_UNESCAPED_UNICODE) . "\n";
    return 0;
}

function shiori_cmd_stop_resume(bool $stop): int
{
    $actor = shiori_actor('operator-cli');
    $db = shiori_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare("INSERT INTO shiori_meta(key,value) VALUES('stopped',?) ON CONFLICT(key) DO UPDATE SET value=excluded.value")
            ->execute([$stop ? '1' : '0']);
        shiori_audit($db, null, null, null, $actor, $stop ? 'stopped' : 'resumed', null);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $e;
    }
    echo json_encode(['ok' => true, 'stopped' => $stop], JSON_UNESCAPED_UNICODE) . "\n";
    return 0;
}

$verb = $argv[1] ?? 'run';
// 同時実行を防ぐ（タイマー間隔より長く待つ場合があるため）。
$lock = @fopen('/tmp/shiori-worker.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    if ($verb === 'run') {
        echo json_encode(['ok' => true, 'skipped' => 'locked'], JSON_UNESCAPED_UNICODE) . "\n";
        exit(0);
    }
    if ($lock !== false) {
        fclose($lock);
    }
    $lock = @fopen('/tmp/shiori-worker.lock', 'c');
    if ($lock !== false) {
        flock($lock, LOCK_EX);
    }
}
try {
    $code = match ($verb) {
        'run' => shiori_cmd_run(),
        'status' => shiori_cmd_status(),
        'stop' => shiori_cmd_stop_resume(true),
        'resume' => shiori_cmd_stop_resume(false),
        default => (function () {
            fwrite(STDERR, "usage: shiori-worker.php run|status|stop|resume\n");
            return 2;
        })(),
    };
} catch (Throwable $e) {
    fwrite(STDERR, 'shiori-worker error class=' . get_class($e) . "\n");
    $code = 1;
}
exit($code);
