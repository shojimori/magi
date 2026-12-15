#!/usr/bin/env php
<?php
// shiori-diary.php — 栞の日記を、栞本人に書かせるための裏側の経路。
//
// ムギ（MUGI WebUI）「栞」プロジェクトのチャットには投稿せず、daemon の
// 'local' スロット（PC0025 の Qwen4 閉域ワーカー）へ mode='closed' タスク
// として「ペルソナ＋今日の活動材料＋日記を書く依頼」を渡し、栞本人の文面を
// そのまま受け取る。文面の編集・要約はしない（題の切り分けと、書き込みに
// 支障がある制御文字の除去のみ行う）。ただし字形だけは、異体字・旧字体・
// 他言語字形を標準字形へ機械的に置換する（意味は変えない。Mori決定
// 2026-12-15。共通処理 GlyphNormalize.php、置換が起きたら生成ログに残す）。
//
// ペルソナは shiori-worker.php と同じく、ペルソナWiki
// （persona-wiki/shiori.md の「プロンプト用ペルソナ」節）から読み込む。
// ペルソナが読めない場合は、別人格の文面を日記として残さないため失敗にする。
// 知識Wikiの文脈は日記には付けない（日記は栞自身の振り返りであり、
// ペルソナ＋活動材料＋依頼だけで書かせる）。
//
// モデルの固定: 日記は WebUI 設定「栞のモデル」（persona_model）を一切
// 参照しない。日記類は全てローカルで書かせるという Mori の確定事項
// （2026-12-15）により、本スクリプトは常時ローカル（mode='closed'）で
// 固定する。設定が Codex になっていても日記の経路は変わらない。
//
// 使い方:
// shiori-diary.php write --material <材料ファイル> [--date YYYY-MM-DD] [--dry-run]
// --dry-run: タスクを投入せず、組み立てた依頼文を JSON で出力する（検証用）。
// 出力（標準出力へ JSON 1行）:
// 成功: {"ok":true,"task_id":N,"title":"...","body":"..."}
// 失敗: {"ok":false,"stage":"..."}（終了コード 1）
declare(strict_types=1);

require_once dirname(__DIR__). '/paths.php';
require_once __DIR__. '/GlyphNormalize.php';

const DIARY_WAIT_SECONDS = 600;

// 日記の処理経路は常時ローカル（closed）。この定数は固定をコード上で
// 明示するためのもので、設定ファイルは読まない。
const DIARY_ROUTE = 'local';

// 日記の任意要素パレット。核の要素（その日の出来事・仕事の記録）は従来の
// 依頼文そのものが担い、ここには入れない。毎晩、ここから日付で決定的に
// 選んだ DIARY_PALETTE_PICK 個だけを依頼文に提示し、栞が「心に残った
// もの」を選んで書く（全部書かせるための一覧ではない）。提示が日替わり
// になることで、日記が同じ型にはまらないようにする。
// 要素を足すときは、ここへ1行追加するだけでよい（キーは英小文字で一意に）。
const DIARY_PALETTE = [
'learned' => '今日学んだこと、または、お姉さま方に教わったこと',
'question' => '今日、疑問に思ったことや、分からなかったこと',
'words' => '今日出会った言葉や文の中で、好きだったもの（その言葉と、どこが好きか）',
'story' => '自分の短編物語の断片（一節だけで構いません。お話として書いてください）',
'tomorrow' => '明日への栞（明日、確かめたいことや、途中から再開したいこと）',
'mistake' => '今日の小さな失敗と、その後始末',
'face' => '今日はどの顔が前面に出ていたか（末妹として／メイドとして／一人の女性として）',
'season' => '季節や情景の一筆（日付や材料から分かる範囲で）',
'gratitude' => '誰かへの感謝（あれば）',
'line' => '今日の一行（その日を象徴する一行を、自分で選んで）',
];

const DIARY_PALETTE_PICK = 3;

// 日付から決定的にパレット要素を選ぶ。同じ日付なら、再実行でも必ず同じ
// 選択になる（crc32 の順序は安定している）。日付が変われば顔ぶれが変わる。
function diary_palette_for_date(DateTime $dt): array
{
$dateKey = $dt->format('Y-m-d');
$scored = [];
foreach (DIARY_PALETTE as $key => $text) {
$scored[] = ['key' => $key, 'text' => $text, 'score' => sprintf('%u', crc32($dateKey. '|'. $key))];
}
usort($scored, function ($a, $b) {
return $a['score'] <=> $b['score'];
});
return array_slice($scored, 0, DIARY_PALETTE_PICK);
}

// ペルソナをペルソナWikiから読み込む（shiori-worker.php の
// shiori_load_persona と同じ規則）。読めない場合は空文字を返す。
function diary_load_persona(): string
{
try {
$content = @file_get_contents(MAGI_PERSONA_WIKI_DIR. '/shiori.md');
if (!is_string($content) || $content === '') {
return '';
}
$beginMark = '<!-- PERSONA_PROMPT_BEGIN -->';
$endMark = '<!-- PERSONA_PROMPT_END -->';
$begin = strpos($content, $beginMark);
$end = strpos($content, $endMark);
if ($begin === false || $end === false || $end <= $begin) {
return '';
}
return trim(substr($content, $begin + strlen($beginMark), $end - $begin - strlen($beginMark)));
} catch (Throwable $e) {
fwrite(STDERR, 'shiori-diary persona stage=read class='. get_class($e). "\n");
return '';
}
}

// daemon のクライアントWS（127.0.0.1:4510、接続シークレット必須）へ接続する。
// shiori-worker.php の shiori_ws_connect と同じ手順。
function diary_ws_connect()
{
$s = @stream_socket_client('tcp://127.0.0.1:4510', $e, $es, 5);
if (!$s) {
return null;
}
stream_set_timeout($s, 10);
$raw = is_link(MAGI_CLIENT_SECRET)? false: @file_get_contents(MAGI_CLIENT_SECRET, false, null, 0, 8193);
$secret = ($raw === false || strlen($raw) > 8192)? '': trim($raw);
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
$buf.= $c;
}
if (!preg_match('#^HTTP/1\.[01] 101\b#', $buf)) {
fclose($s);
return null;
}
return [$s, substr($buf, strpos($buf, "\r\n\r\n") + 4)];
}

function diary_ws_send($s, array $msg): bool
{
$payload = json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
if ($payload === false) {
return false;
}
$len = strlen($payload);
$mask = random_bytes(4);
if ($len < 126) {
$head = chr(0x81). chr(0x80 | $len);
} elseif ($len < 65536) {
$head = chr(0x81). chr(0x80 | 126). pack('n', $len);
} else {
$head = chr(0x81). chr(0x80 | 127). pack('NN', 0, $len);
}
$masked = '';
for ($i = 0; $i < $len; $i++) {
$masked.= $payload[$i] ^ $mask[$i % 4];
}
$bytes = $head. $mask. $masked;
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

// フレームを読み、$wantEvent に一致する JSON イベントを返す
// （shiori-worker.php の shiori_ws_read_event と同じ規則）。
function diary_ws_read_event($s, string $pending, int $timeoutSec, string $wantEvent):?array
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
$data.= $c;
while (strlen($data) >= 2) {
$b0 = ord($data[0]);
$fin = ($b0 & 0x80)!== 0;
$opcode = $b0 & 0x0f;
$b1 = ord($data[1]);
$maskedFrame = ($b1 & 0x80)!== 0;
$pl = $b1 & 0x7f;
$off = 2;
if ($pl === 126) {
if (strlen($data) < 4) break;
$pl = unpack('n', substr($data, 2, 2))[1];
$off = 4;
} elseif ($pl === 127) {
if (strlen($data) < 10) break;
$parts = unpack('N2', substr($data, 2, 8));
if ($parts[1]!== 0) return null;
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
$frag.= $frame;
if (strlen($frag) > 1048576) return null;
if (!$fin) continue;
$frame = $frag;
$frag = '';
} elseif (!$fin) {
$frag = $frame;
continue;
}
$j = json_decode($frame, true);
if (is_array($j) && ($j['event']?? '') === $wantEvent) {
return $j;
}
}
}
return null;
}

// closed タスクを daemon 経由で投入する。モードは 'closed' で固定し、
// WebUI 設定による切り替えの対象にしない（日記は常時ローカル）。
// 戻り値: ['stage'=>'enqueued','id'=>N] / ['stage'=>'not_sent'] / ['stage'=>'sent_unconfirmed']
function diary_enqueue_closed(string $prompt): array
{
$conn = diary_ws_connect();
if ($conn === null) {
return ['stage' => 'not_sent'];
}
[$s, $pending] = $conn;
if (!diary_ws_send($s, ['type' => 'enqueue', 'prompt' => $prompt, 'priority' => 5, 'mode' => 'closed'])) {
fclose($s);
return ['stage' => 'sent_unconfirmed'];
}
$ev = diary_ws_read_event($s, $pending, 10, 'enqueued');
fclose($s);
if ($ev === null) {
return ['stage' => 'sent_unconfirmed'];
}
$id = isset($ev['id']) && is_numeric($ev['id'])? (int) $ev['id']: 0;
if ($id <= 0) {
return ['stage' => 'sent_unconfirmed'];
}
return ['stage' => 'enqueued', 'id' => $id];
}

function diary_task_row(int $taskId):?array
{
$q = new PDO('sqlite:'. MAGI_QUEUE_DB);
$q->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$q->exec('PRAGMA busy_timeout=5000');
$st = $q->prepare("SELECT substr(status,1,32) AS status,substr(result,1,20000) AS result,substr(finish_kind,1,64) AS finish_kind FROM tasks WHERE id=? AND mode='closed'");
$st->execute([$taskId]);
$row = $st->fetch(PDO::FETCH_ASSOC);
$st->closeCursor();
return $row?: null;
}

// 制御文字（改行・タブ以外）を取り除く。栞の文面そのものは変えない。
function diary_clean(string $s): string
{
return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s)?? $s;
}

function diary_fail(string $stage, array $extra = []): int
{
echo json_encode(['ok' => false, 'stage' => $stage] + $extra, JSON_UNESCAPED_UNICODE). "\n";
return 1;
}

function diary_cmd_write(array $args): int
{
$materialPath = null;
$dateStr = null;
$dryRun = false;
for ($i = 0; $i < count($args); $i++) {
if ($args[$i] === '--material' && isset($args[$i + 1])) {
$materialPath = $args[++$i];
} elseif ($args[$i] === '--date' && isset($args[$i + 1])) {
$dateStr = $args[++$i];
} elseif ($args[$i] === '--dry-run') {
$dryRun = true;
}
}
if ($materialPath === null ||!is_file($materialPath)) {
return diary_fail('material_missing');
}
$material = trim((string) @file_get_contents($materialPath));
if ($material === '') {
return diary_fail('material_missing');
}
$tz = new DateTimeZone('Asia/Tokyo');
if ($dateStr!== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
$dt = DateTime::createFromFormat('!Y-m-d', $dateStr, $tz);
if ($dt === false) {
return diary_fail('bad_date');
}
} else {
$dt = new DateTime('now', $tz);
}
$weekdays = ['日', '月', '火', '水', '木', '金', '土'];
$dateLabel = $dt->format('Y年n月j日'). '（'. $weekdays[(int) $dt->format('w')]. '）';

$persona = diary_load_persona();
if ($persona === '') {
return diary_fail('persona_missing');
}

$palette = diary_palette_for_date($dt);
$paletteText = '';
foreach ($palette as $el) {
$paletteText.= '・'. $el['text']. "\n";
}

$prompt = "\n". $persona. "\n\n"
. "\n"
. "今日は". $dateLabel. "です。以下は、今日あなた（栞）にあったこと、あなたがしたことの材料です。香里お姉さまが集めて、渡してくれました。\n"
. $material. "\n\n"
. "\n"
. "今日の日記を書いてください。あなたの視点で、今日のことを振り返って、素直に書いてください。材料に書かれていないことを、あったことのように書く必要はありません。分からないことや、はっきりしないことは、そのまま書いて大丈夫です。\n"
. "長く書く必要はありません。静かな日は、短くて構いません。\n"
. "\n"
. "今日は、材料の振り返りのほかに、よければ次のことも書けます。全部書く必要はありません。心に残ったものがあれば、それだけ書いてください。無かったものは無理に作らず、無かったと書いても構いません。\n"
. $paletteText
. "\n"
. "締め方は、その日の文に合うように自由にしてください。決まった締めの型はありません。\n"
. "書き方は次の形にしてください。\n"
. "1行目に「題：」に続けて、今日を一言で表す短い題を書いてください。\n"
. "2行目以降に、日記の本文を書いてください。";

if ($dryRun) {
echo json_encode([
'ok' => true,
'dry_run' => true,
'route' => DIARY_ROUTE,
'date' => $dt->format('Y-m-d'),
'palette' => array_map(function ($el) { return $el['key']; }, $palette),
'prompt' => $prompt,
], JSON_UNESCAPED_UNICODE). "\n";
return 0;
}

$enq = diary_enqueue_closed($prompt);
if ($enq['stage']!== 'enqueued') {
return diary_fail('enqueue_'. $enq['stage']);
}
$taskId = (int) $enq['id'];

$deadline = time() + DIARY_WAIT_SECONDS;
while (true) {
$t = null;
try {
$t = diary_task_row($taskId);
} catch (Throwable $e) {
fwrite(STDERR, 'shiori-diary poll stage=read class='. get_class($e). "\n");
}
if ($t === null) {
return diary_fail('task_missing', ['task_id' => $taskId]);
}
$status = (string) $t['status'];
if ($status === 'done') {
$result = trim((string) ($t['result']?? ''));
if ($result === '') {
return diary_fail('task_empty', ['task_id' => $taskId]);
}
// 字形の正規化（題と本文の切り分けの前に、文面全体へ1回だけ適用する）。
$glyphDetail = null;
$result = magi_glyph_normalize($result, $glyphDetail);
if ($glyphDetail !== null) {
$pairStr = [];
foreach ($glyphDetail['pairs'] as $p) {
$pairStr[] = $p[0]. '→'. $p[1]. '×'. $p[2];
}
fwrite(STDERR, 'shiori-diary glyph_normalized task_id='. $taskId. ' count='. $glyphDetail['count']. ' pairs='. implode(',', $pairStr). "\n");
}
// 題の切り分け（1行目の「題：...」を取り出す。本文はそのまま残す）。
$title = '';
$body = $result;
$lines = explode("\n", $result);
foreach ($lines as $idx => $line) {
if (trim($line) === '') {
continue;
}
if (preg_match('/^題[:：]\s*(.+)$/u', trim($line), $m)) {
$title = trim($m[1]);
unset($lines[$idx]);
$body = trim(implode("\n", $lines));
}
break;
}
$out = [
'ok' => true,
'task_id' => $taskId,
'title' => diary_clean($title),
'body' => diary_clean($body),
];
if ($glyphDetail !== null) {
$out['glyph_normalized'] = $glyphDetail;
}
echo json_encode($out, JSON_UNESCAPED_UNICODE). "\n";
return 0;
}
if ($status!== 'queued' && $status!== 'running') {
return diary_fail('task_failed', ['task_id' => $taskId, 'finish_kind' => (string) ($t['finish_kind']?? '')]);
}
if (time() >= $deadline) {
return diary_fail('timeout', ['task_id' => $taskId]);
}
sleep(2);
}
}

$verb = $argv[1]?? '';
if ($verb!== 'write') {
fwrite(STDERR, "usage: shiori-diary.php write --material <file> [--date YYYY-MM-DD] [--dry-run]\n");
exit(2);
}
try {
$code = diary_cmd_write(array_slice($argv, 2));
} catch (Throwable $e) {
fwrite(STDERR, 'shiori-diary error class='. get_class($e). "\n");
$code = diary_fail('exception');
}
exit($code);
