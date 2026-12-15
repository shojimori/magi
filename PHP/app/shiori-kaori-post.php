#!/usr/bin/env php
<?php
// shiori-kaori-post.php — 香里から栞への専用投稿経路（相手識別の「姉」の印）。
//
// 栞プリセットへの通常の投稿は WebUI 受付（WWW/index.php の
// shioriPresetSubmit）だけであり、投稿者は運用者アカウントになる。
// 香里が姉として栞に話しかける場合は、このCLIだけが正規の経路になる:
// チャット行・指示行・監査の初行を、WebUI受付と同一の手順・同一の見た目で
// 登録し、指示行の origin にだけ 'kaori-cli' を書く。栞ワーカーは origin を
// 見て相手を「姉（香里）」と判定する（判定は shiori-worker.php 側）。
//
// 印（origin）はサーバー側のメタデータだけにあり、チャット本文にも
// WebUI の表示にも一切現れない（チャット行の username は運用者アカウントと
// 同じ値にし、表示上は通常の投稿と区別がつかない）。本文の内容から origin
// を書く経路は存在せず、本文側から印を偽装することはできない。このCLIを
// 実行できること自体がサーバー側の認証された経路である（www-data として
// 実行する。実行主体はサーバーにログインできる運用側に限られる）。
//
// 使い方:
//   shiori-kaori-post.php --body-file <本文ファイル>
//   shiori-kaori-post.php --body <本文>
// 出力: {"ok":true,"chat_id":N,"instruction_id":M}（JSON 1行）
// 環境変数（テスト用）: SHIORI_WEBUI_DB でDBパスを差し替え可能
// （shiori-worker.php と同じ規則）。
declare(strict_types=1);

require_once dirname(__DIR__) . '/paths.php';

function kaori_post_db_path(): string
{
    $env = getenv('SHIORI_WEBUI_DB');
    if (is_string($env) && $env !== '' && !is_link($env)) {
        return $env;
    }
    return MAGI_WEBUI_DB;
}

function kaori_post_operator_username(): string
{
    try {
        $raw = @file_get_contents(MAGI_CONFIG_FILE);
        if (is_string($raw) && $raw !== '') {
            $cfg = json_decode($raw, true);
            if (is_array($cfg) && isset($cfg['username']) && is_string($cfg['username']) && $cfg['username'] !== '') {
                return $cfg['username'];
            }
        }
    } catch (Throwable $e) {
        // 読めない場合は既定値に落とす（ワーカー側の判定と同じ既定）。
    }
    return 'magi';
}

function kaori_post_now_str(): string
{
    return (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
}

function kaori_post_fail(string $reason): int
{
    echo json_encode(['ok' => false, 'error' => $reason], JSON_UNESCAPED_UNICODE) . "\n";
    return 1;
}

$body = null;
$args = $argv;
array_shift($args);
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '--body-file' && isset($args[$i + 1])) {
        $content = @file_get_contents($args[$i + 1]);
        if (!is_string($content)) {
            exit(kaori_post_fail('body_file_unreadable'));
        }
        $body = $content;
        $i++;
    } elseif ($args[$i] === '--body' && isset($args[$i + 1])) {
        $body = $args[$i + 1];
        $i++;
    } else {
        fwrite(STDERR, "usage: shiori-kaori-post.php --body-file <file> | --body <text>\n");
        exit(2);
    }
}
$body = trim((string) $body);
if ($body === '') {
    exit(kaori_post_fail('body_empty'));
}
if (mb_strlen($body) > 10000) {
    exit(kaori_post_fail('body_too_long'));
}

try {
    $db = new PDO('sqlite:' . kaori_post_db_path());
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('PRAGMA busy_timeout=5000');
    // origin 列はワーカー側の ensure_schema と同じ後付け列。CLI単独で
    // 使われても書けるよう、同じ規則で無ければ足す。
    $hasOrigin = false;
    foreach ($db->query("PRAGMA table_info(shiori_instructions)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if (($c['name'] ?? '') === 'origin') {
            $hasOrigin = true;
            break;
        }
    }
    if (!$hasOrigin) {
        $db->exec("ALTER TABLE shiori_instructions ADD COLUMN origin TEXT NOT NULL DEFAULT 'webui'");
    }
    $st = $db->prepare("SELECT id FROM projects WHERE kind='shiori' ORDER BY id LIMIT 1");
    $st->execute();
    $pid = $st->fetchColumn();
    $st->closeCursor();
    if ($pid === false || $pid === null) {
        exit(kaori_post_fail('shiori_project_not_found'));
    }
    $pid = (int) $pid;
    // 表示上の投稿者は運用者アカウントと同じにする（印は表示に出さない）。
    $opUser = kaori_post_operator_username();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare("INSERT INTO chat(message,task_id,created_at,attachments,context,state,project_id,username,target_lang) VALUES(?,NULL,datetime('now','+9 hours'),?,?, 'pending',?,?,NULL)")
            ->execute([$body, '[]', $body, $pid, $opUser]);
        $chatId = (int) $db->lastInsertId();
        $now = time();
        $db->prepare("INSERT INTO shiori_instructions(chat_id,accept_key,username,body,body_hash,state,reflect_state,created_epoch,start_deadline_epoch,created_at,updated_at,origin) VALUES(?,?,?,?,?,'received','pending',?,?,datetime('now','+9 hours'),datetime('now','+9 hours'),'kaori-cli')")
            ->execute([$chatId, hash('sha256', 'shiori-accept:kaori-cli:' . $chatId), $opUser, $body, hash('sha256', $body), $now, $now + 86400]);
        $insId = (int) $db->lastInsertId();
        $db->prepare("INSERT INTO shiori_audit(instruction_id,operation_id,execution_id,approval_id,actor,event,detail,created_at) VALUES(?,?,NULL,NULL,'kaori-cli','received',?,?)")
            ->execute([$insId, 'op-' . $insId . '-1', json_encode(['chat_id' => $chatId, 'partner_class' => 'sister_kaori'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}', kaori_post_now_str()]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $e;
    }
    echo json_encode(['ok' => true, 'chat_id' => $chatId, 'instruction_id' => $insId], JSON_UNESCAPED_UNICODE) . "\n";
    return 0;
} catch (Throwable $e) {
    fwrite(STDERR, 'shiori-kaori-post error class=' . get_class($e) . "\n");
    exit(kaori_post_fail('exception'));
}
