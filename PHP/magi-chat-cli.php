<?php
// PC0007側ヘルパー: 香里（Muse VM）からMAGI WebUIチャットへ指示を投入/取得する。
// WebUIの chat POST と同じ処理（chat登録 -> オーケストレータ起動、監査記録）。
// 設置先: PC0007 ~/codex-coproc/magi-chat-cli.php
// 使い方: php magi-chat-cli.php send [project_id|0]   (stdin = メッセージ本文、省略時は現在のプロジェクト、0は一時チャット)
//         php magi-chat-cli.php get <chat_id>
declare(strict_types=1);
$WEBUI_DB = '/home/muse/codex-coproc/webui-data/webui.sqlite3';
$WEBUI_DATA = '/home/muse/codex-coproc/webui-data';
$ORCHESTRATOR = '/home/muse/codex-coproc/magi-chat-orchestrator.php';
$RATE_STATE = '/home/muse/codex-coproc/rate-limit-state.json';

function out(array $d, int $code = 0): void {
    /* chatCliStrictIds: invalid UTF-8 in stored text must not empty the reply */
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    exit($code);
}
function strict_id($v): ?int {
    if (is_int($v)) return $v >= 0 ? $v : null;
    if (!is_string($v) || !preg_match('/^[0-9]+$/', $v) || strlen($v) > 18) return null;
    return (int)$v;
}
function bounded_file(string $path, int $max): ?string { /* chatCliLinkSafe: rate/config reads must not follow a planted symlink */
    if (is_link($path) || !is_file($path)) return null;
    $t = @file_get_contents($path, false, null, 0, $max + 1);
    if ($t === false) return null;
    return strlen($t) > $max ? null : $t;
}
function db(): PDO {
    global $WEBUI_DB, $WEBUI_DATA;
    if (is_link($WEBUI_DATA) || is_link($WEBUI_DB)) throw new RuntimeException('webui db link'); /* chatCliLinkSafe */
    $p = new PDO('sqlite:' . $WEBUI_DB);
    $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $p->exec('PRAGMA busy_timeout=10000');
    return $p;
}

$mode = $argv[1] ?? '';
/* chatCliArgRateSafe: exact argv only; extra args must not be silently ignored */
if (($mode === 'send' && count($argv) > 3) || ($mode === 'get' && count($argv) !== 3)) out(['ok' => false, 'error' => 'usage: send|get <chat_id>'], 1);
if ($mode === 'send') {
    $in = @fopen('php://stdin', 'rb');
    $raw = $in ? stream_get_contents($in, 200001) : false;
    if ($in) fclose($in);
    if ($raw === false || strlen($raw) > 200000) out(['ok' => false, 'error' => 'message不正'], 1);
    $msg = trim($raw);
    if ($msg === '' || mb_strlen($msg) > 10000) out(['ok' => false, 'error' => 'message不正'], 1);
    $rateText = bounded_file($RATE_STATE, 1048576);
    if ($rateText === null && file_exists($RATE_STATE)) out(['ok' => false, 'error' => '安全停止状態不明'], 1);
    $rate = @json_decode($rateText ?? '', true); /* chatCliAuxStrict */ /* chatCliArgRateSafe: corrupt rate state is unknown, not "not stopped" */
    if ($rateText !== null && !is_array($rate)) out(['ok' => false, 'error' => '安全停止状態不明'], 1);
    if (is_array($rate) && ($rate['safe_stop'] ?? false) === true) out(['ok' => false, 'error' => '安全停止中です'], 1);
    $db = db();
    // Project separation: default is the WebUI's current project;
    // `send <project_id>` targets a project, `send 0` is 一時チャット.
    if (isset($argv[2])) {
        $pidArg = strict_id($argv[2]);
        if ($pidArg === null) out(['ok' => false, 'error' => 'project不正'], 1);
        $pid = $pidArg === 0 ? null : $pidArg;
        if ($pid !== null) {
            $st = $db->prepare('SELECT 1 FROM projects WHERE id=?');
            $st->execute([$pid]);
            if (!$st->fetchColumn()) out(['ok' => false, 'error' => 'project不正'], 1);
        }
    } else {
        $cur = $db->query("SELECT value FROM app_state WHERE key='current_project_id'")->fetchColumn();
        $curId = $cur === false ? null : strict_id(is_scalar($cur) ? (string)$cur : null); /* chatCliAuxStrict */
        $pid = ($curId === null || $curId === 0) ? null : $curId;
        if ($pid !== null) {
            $st = $db->prepare('SELECT 1 FROM projects WHERE id=?');
            $st->execute([$pid]);
            if (!$st->fetchColumn()) $pid = null;
        }
    }
    $cfg = @json_decode(bounded_file('/home/muse/codex-coproc/webui-config.json', 65536) ?? '', true); /* chatCliAuxStrict */
    $owner = is_array($cfg) && is_string($cfg['username'] ?? null) && $cfg['username'] !== '' && strlen($cfg['username']) <= 128
        ? $cfg['username'] : 'magi';
    $cols = array_column($db->query("PRAGMA table_info(chat)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (in_array('username', $cols, true)) {
        $db->prepare("INSERT INTO chat(message,task_id,created_at,attachments,context,state,project_id,username) VALUES(?,NULL,datetime('now','+9 hours'),'[]',?,'pending',?,?)")
            ->execute([$msg, $msg, $pid, $owner]);
    } else {
        $db->prepare("INSERT INTO chat(message,task_id,created_at,attachments,context,state,project_id) VALUES(?,NULL,datetime('now','+9 hours'),'[]',?,'pending',?)")
            ->execute([$msg, $msg, $pid]);
    }
    $chatId = strict_id($db->lastInsertId()) ?? 0; /* chatCliAuxStrict */
    $logPath = $WEBUI_DATA . '/orchestrator.log'; if (is_link($logPath)) @unlink($logPath); /* auxOrchLogLinkSafe: shell >> must not append through a planted symlink */
    $cmd = 'nohup php ' . escapeshellarg($ORCHESTRATOR) . ' ' . $chatId
        . ' >> ' . escapeshellarg($logPath) . ' 2>&1 &';
    shell_exec($cmd);
    try {
        $db->prepare("INSERT INTO audit(action,detail,created_at) VALUES('chat',?,datetime('now','+9 hours'))")
            ->execute(['kaori chat ' . $chatId]);
    } catch (Throwable $e) {}
    out(['ok' => true, 'chat_id' => $chatId, 'project_id' => $pid]);
}
if ($mode === 'get') {
    $id = strict_id($argv[2] ?? null);
    if ($id === null || $id <= 0) out(['ok' => false, 'error' => 'chat_id不正'], 1);
    $st = db()->prepare('SELECT id,substr(message,1,20000) message,state,mode,substr(viewpoints,1,2000) viewpoints,substr(task_ids,1,2000) task_ids,substr(answer,1,100000) answer,substr(error_text,1,2000) error_text,created_at FROM chat WHERE id=?'); /* chatCliArgRateSafe bounded get */
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) out(['ok' => false, 'error' => 'not found'], 1);
    out(['ok' => true, 'chat' => $row]);
}
out(['ok' => false, 'error' => 'usage: send|get <chat_id>'], 1);
