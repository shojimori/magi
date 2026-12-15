#!/usr/bin/env php
<?php
// shiori-picture-diary.php — 栞の日記を「絵日記」にするための裏側の経路。
//
// Mori の許可（2026-12-15）により、栞の日記に AI 生成の挿絵を添えた
// 「絵日記」の形を認める。先の MAGI 審議（magi-shiori-instagram-plan）で
// 内部制作が採択された絵日記を、実際の日記へ適用するもの。
//
// 分担と境界:
// - 日記本文: 従来どおり shiori-diary.php がローカル経路（mode='closed'、
//   PC0025 の Qwen4）で栞本人に書かせる。本スクリプトは本文を書かない。
// - 挿絵のプロンプト: 本文の確定後、その場面の絵のプロンプトを栞本人に
//   書かせる（本スクリプトの prompt 段）。これも mode='closed' 固定で、
//   日記本文は閉域の外へ出ない。生成側へ渡るのは、栞が「絵にするため」
//   に書いたプロンプト文だけである（本文そのものは渡らない）。
// - 画像生成: 既存の確立した経路（MAGI WebUI チャットの画像生成、
//   Codex ワーカー）を使う。呼び出し側（夜間フロー）が彼女のプロンプトを
//   原文のまま渡す。本スクリプトは画像生成そのものは行わない。
// - 組み立て: 本スクリプトの build 段が、本文（テキスト）＋挿絵（画像）
//   ＋彼女のプロンプトを、1日分の絵日記として保存する。
//
// 絶対条件（Mori のルール）:
// - 文字を画像に焼き込まない。本文はテキストとして残し、絵は挿絵として
//   分離する。彼女への依頼でも「絵の中に文字を入れない」ことを明示する。
// - 絵は挿絵であり、彼女が撮った写真の体裁にしない（経験の捏造禁止）。
//   保存物にも「AI生成の挿絵」であることを明記する。
// - 彼女の文章（本文・プロンプトとも）改変しない。字形の正規化だけは
//   日記と同じ機械的置換を行う（意味は変えない。GlyphNormalize.php）。
//
// 保存先: /var/magi/state/shiori-picture-diary/<YYYY-MM-DD>/
//   index.html / diary.txt / illustration-prompt.txt / image.<ext> / meta.json
// カレンダーの日記（テキストの終日予定）は従来どおりで、本保存がその対。
//
// ネタ被りの回避（Mori の注文、2026-12-15）: 栞の創作は好きにさせるのが
// 原則だが、唯一の条件として「過去2週間以内に同じネタは使わない」。
// build の完了時に、その日の題材（場面）を topic-history.json へ日付つきで
// 記録し（14日を超えた記録は落とす）、prompt 段では過去2週間の題材を
// 彼女へ渡して、重なりを避けるよう依頼文に明記する。
//
// 使い方:
// shiori-picture-diary.php prompt --diary <日記JSONファイル> [--date YYYY-MM-DD] [--dry-run]
//   日記JSONは shiori-diary.php write の出力（{"title":..,"body":..}）。
//   出力: {"ok":true,"task_id":N,"date":"..","scene":"..","prompt":".."}
// shiori-picture-diary.php build --date YYYY-MM-DD --diary <日記JSONファイル>
//     --prompt <prompt段の出力JSONファイル> --image <生成画像ファイル>
//     [--image-chat N] [--image-source <id>]
//   出力: {"ok":true,"dir":"..","html":"..","image":".."}
declare(strict_types=1);

require_once dirname(__DIR__). '/paths.php';
require_once __DIR__. '/GlyphNormalize.php';

const PICDIARY_WAIT_SECONDS = 600;
const PICDIARY_DIR = '/var/magi/state/shiori-picture-diary';
const PICDIARY_TOPIC_DAYS = 14;

// 絵日記の保存先ルート（テスト用に環境変数で差し替え可）。
function pic_base_dir(): string
{
$env = getenv('SHIORI_PICDIARY_DIR');
if (is_string($env) && $env !== '' && !is_link($env)) {
return $env;
}
return PICDIARY_DIR;
}

function pic_topic_history_path(): string
{
return pic_base_dir(). '/topic-history.json';
}

// 題材の記録（topic-history.json）を読む。$refDate（Y-m-d）から見て過去
// PICDIARY_TOPIC_DAYS 日以内、かつ $refDate より前の日付のエントリだけを
// 日付の古い順に返す。読めない・壊れている場合は空（記録なしに倒す）。
function pic_topic_history_recent(string $refDate): array
{
$path = pic_topic_history_path();
if (is_link($path) || !is_file($path)) {
return [];
}
$raw = @file_get_contents($path);
$j = is_string($raw)? json_decode($raw, true): null;
if (!is_array($j) || !is_array($j['entries']?? null)) {
return [];
}
$tz = new DateTimeZone('Asia/Tokyo');
$ref = DateTime::createFromFormat('!Y-m-d', $refDate, $tz);
if ($ref === false) {
return [];
}
$out = [];
foreach ($j['entries'] as $e) {
if (!is_array($e) || !isset($e['date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $e['date'])) {
continue;
}
$d = DateTime::createFromFormat('!Y-m-d', (string) $e['date'], $tz);
if ($d === false) {
continue;
}
$age = intdiv($ref->getTimestamp() - $d->getTimestamp(), 86400);
if ($age < 1 || $age > PICDIARY_TOPIC_DAYS) {
continue;
}
$out[] = [
'date' => (string) $e['date'],
'scene' => trim((string) ($e['scene']?? '')),
'prompt_excerpt' => trim((string) ($e['prompt_excerpt']?? '')),
];
}
usort($out, function (array $a, array $b): int {
return strcmp($a['date'], $b['date']);
});
return $out;
}

// 題材を記録する（build の完了時に呼ぶ）。同日のエントリは新しい記録で
// 置き換え、記録日から見て PICDIARY_TOPIC_DAYS 日を超えたものは落とす。
// 失敗しても絵日記自体は失敗にしない（STDERR に残すだけ）。
function pic_topic_history_record(string $date, string $scene, string $promptText): bool
{
try {
$path = pic_topic_history_path();
$entries = [];
if (!is_link($path) && is_file($path)) {
$raw = @file_get_contents($path);
$j = is_string($raw)? json_decode($raw, true): null;
if (is_array($j) && is_array($j['entries']?? null)) {
$entries = $j['entries'];
}
}
$tz = new DateTimeZone('Asia/Tokyo');
$ref = DateTime::createFromFormat('!Y-m-d', $date, $tz);
$kept = [];
foreach ($entries as $e) {
if (!is_array($e) || !isset($e['date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $e['date'])) {
continue;
}
if ((string) $e['date'] === $date) {
continue; // 同日は下の新しい記録で置き換える
}
if ($ref !== false) {
$d = DateTime::createFromFormat('!Y-m-d', (string) $e['date'], $tz);
if ($d !== false) {
$age = intdiv($ref->getTimestamp() - $d->getTimestamp(), 86400);
if ($age > PICDIARY_TOPIC_DAYS || $age < -PICDIARY_TOPIC_DAYS) {
continue; // 古すぎる（または未来すぎる）記録は落とす
}
}
}
$kept[] = $e;
}
$kept[] = [
'date' => $date,
'scene' => $scene,
'prompt_excerpt' => mb_substr($promptText, 0, 200),
'recorded_at' => (new DateTime('now', $tz))->format('Y-m-d H:i:s'),
];
usort($kept, function (array $a, array $b): int {
return strcmp((string) $a['date'], (string) $b['date']);
});
$json = json_encode(['entries' => $kept], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
if (!is_string($json)) {
return false;
}
$tmp = $path. '.tmp.'. getmypid();
if (@file_put_contents($tmp, $json. "\n") === false || !@rename($tmp, $path)) {
@unlink($tmp);
fwrite(STDERR, "shiori-picture-diary topic_history stage=write failed\n");
return false;
}
@chmod($path, 0664);
return true;
} catch (Throwable $e) {
fwrite(STDERR, 'shiori-picture-diary topic_history class='. get_class($e). "\n");
return false;
}
}

// ペルソナをペルソナWikiから読み込む（shiori-diary.php の diary_load_persona
// と同じ規則）。読めない場合は空文字を返す。
function pic_load_persona(): string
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
fwrite(STDERR, 'shiori-picture-diary persona stage=read class='. get_class($e). "\n");
return '';
}
}

// daemon のクライアントWS（127.0.0.1:4510、接続シークレット必須）へ接続する。
// shiori-diary.php の diary_ws_connect と同じ手順。
function pic_ws_connect()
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

function pic_ws_send($s, array $msg): bool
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
// （shiori-diary.php の diary_ws_read_event と同じ規則）。
function pic_ws_read_event($s, string $pending, int $timeoutSec, string $wantEvent):?array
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

// closed タスクを daemon 経由で投入する（日記と同じく 'closed' 固定）。
function pic_enqueue_closed(string $prompt): array
{
$conn = pic_ws_connect();
if ($conn === null) {
return ['stage' => 'not_sent'];
}
[$s, $pending] = $conn;
if (!pic_ws_send($s, ['type' => 'enqueue', 'prompt' => $prompt, 'priority' => 5, 'mode' => 'closed'])) {
fclose($s);
return ['stage' => 'sent_unconfirmed'];
}
$ev = pic_ws_read_event($s, $pending, 10, 'enqueued');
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

function pic_task_row(int $taskId):?array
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
function pic_clean(string $s): string
{
return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s)?? $s;
}

function pic_fail(string $stage, array $extra = []): int
{
echo json_encode(['ok' => false, 'stage' => $stage] + $extra, JSON_UNESCAPED_UNICODE). "\n";
return 1;
}

// 日記JSON（shiori-diary.php write の出力）を読む。JSONでなければ全文を本文とする。
function pic_read_diary(string $path):?array
{
$raw = @file_get_contents($path);
if (!is_string($raw) || trim($raw) === '') {
return null;
}
$j = json_decode(trim($raw), true);
if (is_array($j) && isset($j['body'])) {
return ['title' => trim((string) ($j['title']?? '')), 'body' => trim((string) $j['body'])];
}
return ['title' => '', 'body' => trim($raw)];
}

function pic_parse_date(?string $dateStr, DateTimeZone $tz):?DateTime
{
if ($dateStr!== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
$dt = DateTime::createFromFormat('!Y-m-d', $dateStr, $tz);
return $dt === false? null: $dt;
}
return new DateTime('now', $tz);
}

function pic_arg(array $args, string $name):?string
{
for ($i = 0; $i < count($args); $i++) {
if ($args[$i] === $name && isset($args[$i + 1])) {
return $args[$i + 1];
}
}
return null;
}

// prompt 段: 日記本文を閉域の中で栞に見せ、挿絵の場面選びと
// 絵のプロンプトを栞本人に書かせる。こちらは構想を書き換えない。
function pic_cmd_prompt(array $args): int
{
$diaryPath = pic_arg($args, '--diary');
$dateStr = pic_arg($args, '--date');
$dryRun = in_array('--dry-run', $args, true);
if ($diaryPath === null ||!is_file($diaryPath)) {
return pic_fail('diary_missing');
}
$diary = pic_read_diary($diaryPath);
if ($diary === null || $diary['body'] === '') {
return pic_fail('diary_missing');
}
$tz = new DateTimeZone('Asia/Tokyo');
$dt = pic_parse_date($dateStr, $tz);
if ($dt === null) {
return pic_fail('bad_date');
}
$weekdays = ['日', '月', '火', '水', '木', '金', '土'];
$dateLabel = $dt->format('Y年n月j日'). '（'. $weekdays[(int) $dt->format('w')]. '）';

$persona = pic_load_persona();
if ($persona === '') {
return pic_fail('persona_missing');
}

$titleLine = $diary['title']!== ''? '題：'. $diary['title']. "\n": '';
// 過去2週間に使った題材（ネタ被りの回避。Mori の唯一の注文）。
// 彼女の選択の自由は保ち、この一点だけ避けるよう依頼文に明記する。
$recentTopics = pic_topic_history_recent($dt->format('Y-m-d'));
$recentBlock = '';
if ($recentTopics !== []) {
$lines = [];
foreach ($recentTopics as $e) {
$rd = DateTime::createFromFormat('!Y-m-d', $e['date'], $tz);
$label = $rd !== false? $rd->format('n月j日'): $e['date'];
$sc = $e['scene']!== ''? $e['scene']: $e['prompt_excerpt'];
if ($sc !== '') {
$lines[] = '・'. $label. '：'. $sc;
}
}
if ($lines !== []) {
$recentBlock = "\nなお、御主人から一つだけお願いがあります。ネタが被らないよう、過去2週間に挿絵の題材にしたものは、今回は選ばないでください。それ以外は、あなたの好きに選んで構いません。過去2週間に使った題材は、次のとおりです。\n"
. implode("\n", $lines). "\n";
}
}
$prompt = "\n". $persona. "\n\n"
. "\n"
. "今日は". $dateLabel. "です。あなた（栞）が書いた今日の日記に、挿絵を1枚添えて「絵日記」にすることになりました。挿絵の構想は、書き手であるあなた自身に決めてほしいのです。\n\n"
. "以下が、今日のあなたの日記です。\n"
. $titleLine
. $diary['body']. "\n\n"
. "この日記の中から、挿絵にしたい場面を一つ選んでください。そして、その場面を絵にするための「絵のプロンプト」（絵を描くための指示文）を、あなた自身の言葉で書いてください。\n"
. "・プロンプトには、描いてほしいもの（何が、どこで、どんな様子か）、色や光、全体の雰囲気を、具体的に書いてください。\n"
. "・絵は写真ではなく挿絵（イラスト）です。絵の中に文字は入れません。文字を描く指示はしないでください。\n"
. "・選んだ場面は、実際にあったこととして日記に書いた範囲から選んでください。\n"
. $recentBlock
. "書き方は次の形にしてください。\n"
. "1行目に「場面：」に続けて、選んだ場面を短く書いてください。\n"
. "2行目以降に「プロンプト：」に続けて、絵のプロンプトを書いてください。";

if ($dryRun) {
echo json_encode(['ok' => true, 'dry_run' => true, 'date' => $dt->format('Y-m-d'), 'recent_topics' => $recentTopics, 'prompt' => $prompt], JSON_UNESCAPED_UNICODE). "\n";
return 0;
}

$enq = pic_enqueue_closed($prompt);
if ($enq['stage']!== 'enqueued') {
return pic_fail('enqueue_'. $enq['stage']);
}
$taskId = (int) $enq['id'];

$deadline = time() + PICDIARY_WAIT_SECONDS;
while (true) {
$t = null;
try {
$t = pic_task_row($taskId);
} catch (Throwable $e) {
fwrite(STDERR, 'shiori-picture-diary poll stage=read class='. get_class($e). "\n");
}
if ($t === null) {
return pic_fail('task_missing', ['task_id' => $taskId]);
}
$status = (string) $t['status'];
if ($status === 'done') {
$result = trim((string) ($t['result']?? ''));
if ($result === '') {
return pic_fail('task_empty', ['task_id' => $taskId]);
}
// 字形の正規化（日記と同じ機械的置換のみ。意味は変えない）。
$glyphDetail = null;
$result = magi_glyph_normalize($result, $glyphDetail);
if ($glyphDetail !== null) {
$pairStr = [];
foreach ($glyphDetail['pairs'] as $p) {
$pairStr[] = $p[0]. '→'. $p[1]. '×'. $p[2];
}
fwrite(STDERR, 'shiori-picture-diary glyph_normalized task_id='. $taskId. ' count='. $glyphDetail['count']. ' pairs='. implode(',', $pairStr). "\n");
}
// 場面とプロンプトの切り分け（彼女の文面はそのまま残す）。
$scene = '';
$promptText = $result;
$lines = explode("\n", $result);
$promptStart = null;
foreach ($lines as $idx => $line) {
$tl = trim($line);
if ($scene === '' && preg_match('/^場面[:：]\s*(.*)$/u', $tl, $m)) {
$scene = trim($m[1]);
continue;
}
if (preg_match('/^プロンプト[:：]\s*(.*)$/u', $tl, $m)) {
$rest = array_slice($lines, $idx);
$rest[0] = $m[1];
$promptText = trim(implode("\n", $rest));
$promptStart = $idx;
break;
}
}
if ($promptStart === null && $scene!== '') {
// 「場面：」だけがあった場合は、それ以外の全文をプロンプトとする。
$kept = [];
foreach ($lines as $line) {
if (preg_match('/^場面[:：]/u', trim($line))) {
continue;
}
$kept[] = $line;
}
$promptText = trim(implode("\n", $kept));
}
$out = [
'ok' => true,
'task_id' => $taskId,
'date' => $dt->format('Y-m-d'),
'scene' => pic_clean($scene),
'prompt' => pic_clean($promptText),
'recent_topics' => $recentTopics,
];
if ($glyphDetail !== null) {
$out['glyph_normalized'] = $glyphDetail;
}
echo json_encode($out, JSON_UNESCAPED_UNICODE). "\n";
return 0;
}
if ($status!== 'queued' && $status!== 'running') {
return pic_fail('task_failed', ['task_id' => $taskId, 'finish_kind' => (string) ($t['finish_kind']?? '')]);
}
if (time() >= $deadline) {
return pic_fail('timeout', ['task_id' => $taskId]);
}
sleep(2);
}
}

// build 段: 本文（テキスト）＋挿絵（画像）＋彼女のプロンプトを、
// 1日分の絵日記として組み立てて保存する。文字は画像に入れず、
// HTML のネイティブテキストとして残す。
function pic_cmd_build(array $args): int
{
$dateStr = pic_arg($args, '--date');
$diaryPath = pic_arg($args, '--diary');
$promptPath = pic_arg($args, '--prompt');
$imagePath = pic_arg($args, '--image');
$imageChat = pic_arg($args, '--image-chat');
$imageSource = pic_arg($args, '--image-source');
if ($dateStr === null ||!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
return pic_fail('bad_date');
}
if ($diaryPath === null ||!is_file($diaryPath) || $promptPath === null ||!is_file($promptPath) || $imagePath === null ||!is_file($imagePath)) {
return pic_fail('input_missing');
}
$diary = pic_read_diary($diaryPath);
if ($diary === null || $diary['body'] === '') {
return pic_fail('diary_missing');
}
$pj = json_decode(trim((string) @file_get_contents($promptPath)), true);
if (!is_array($pj) ||!isset($pj['prompt']) || trim((string) $pj['prompt']) === '') {
return pic_fail('prompt_missing');
}
$scene = trim((string) ($pj['scene']?? ''));
$promptText = trim((string) $pj['prompt']);
$promptTaskId = isset($pj['task_id'])? (int) $pj['task_id']: 0;

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = (string) $finfo->file($imagePath);
$ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'][$mime]?? null;
if ($ext === null) {
return pic_fail('image_bad_type', ['mime' => $mime]);
}

$dir = pic_base_dir(). '/'. $dateStr;
if (!is_dir($dir) &&!@mkdir($dir, 0775, true) &&!is_dir($dir)) {
return pic_fail('mkdir_failed', ['dir' => $dir]);
}
$imageName = 'image.'. $ext;
if (!@copy($imagePath, $dir. '/'. $imageName)) {
return pic_fail('image_copy_failed');
}
@chmod($dir. '/'. $imageName, 0644);

// 本文テキスト（そのまま。題＋本文）。
$diaryTxt = ($diary['title']!== ''? '題：'. $diary['title']. "\n\n": ''). $diary['body']. "\n";
file_put_contents($dir. '/diary.txt', $diaryTxt);

// 彼女のプロンプト（原文のまま併記する）。
$promptTxt = ($scene!== ''? '場面：'. $scene. "\n": ''). 'プロンプト：'. $promptText. "\n";
file_put_contents($dir. '/illustration-prompt.txt', $promptTxt);

$tz = new DateTimeZone('Asia/Tokyo');
$dt = DateTime::createFromFormat('!Y-m-d', $dateStr, $tz);
$weekdays = ['日', '月', '火', '水', '木', '金', '土'];
$dateLabel = $dt->format('Y年n月j日'). '（'. $weekdays[(int) $dt->format('w')]. '）';

$esc = function (string $s): string {
return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
$paras = '';
foreach (preg_split('/\n{2,}/', $diary['body']) as $para) {
$para = trim($para);
if ($para === '') {
continue;
}
$paras.= '<p>'. nl2br($esc($para)). "</p>\n";
}
$titleHtml = $diary['title']!== ''? '<h2 class="diary-title">'. $esc($diary['title']). "</h2>\n": '';
$sceneHtml = $scene!== ''? '<p><span class="label">選んだ場面</span>'. $esc($scene). "</p>\n": '';
$html = '<!DOCTYPE html>' . "\n"
. '<html lang="ja">' . "\n"
. '<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
. '<title>栞の絵日記｜'. $esc($dateLabel). "</title>\n"
. '<style>body{font-family:"Hiragino Mincho ProN","Yu Mincho",serif;background:#f7f3ea;color:#2b2620;margin:0;padding:24px;line-height:1.9}.wrap{max-width:720px;margin:0 auto;background:#fffdf7;border:1px solid #e2d9c6;padding:32px 28px}h1{font-size:20px;margin:0 0 4px}.date{color:#8a7f68;font-size:13px;margin-bottom:20px}.diary-title{font-size:18px;border-left:4px solid #7e1f31;padding-left:10px;margin:18px 0}p{margin:0 0 1em}figure{margin:24px 0;text-align:center}figure img{max-width:100%;height:auto;border:1px solid #e2d9c6}figcaption{font-size:12px;color:#8a7f68;margin-top:6px}section.prompt{margin-top:32px;border-top:1px dashed #cbbfa5;padding-top:16px;font-size:14px}section.prompt h3{font-size:15px;margin:0 0 8px}.label{color:#7e1f31;margin-right:8px}footer{margin-top:32px;font-size:12px;color:#8a7f68;border-top:1px solid #e2d9c6;padding-top:12px}</style></head>' . "\n"
. "<body><div class=\"wrap\">\n"
. "<h1>栞の絵日記</h1>\n"
. '<div class="date">'. $esc($dateLabel). "</div>\n"
. $titleHtml
. '<figure><img src="'. $esc($imageName). '" alt="栞の日記の挿絵（AI生成画像）"><figcaption>挿絵：AI生成画像（栞本人が書いたプロンプトをもとに生成したもので、写真ではありません）</figcaption></figure>' . "\n"
. $paras
. "<section class=\"prompt\"><h3>栞が書いた挿絵のプロンプト</h3>\n"
. $sceneHtml
. '<p>'. nl2br($esc($promptText)). "</p></section>\n"
. "<footer>本文は栞本人が書いた日記を、そのまま掲載しています。絵は挿絵として添えたAI生成画像で、本文の文字は画像には含まれていません。</footer>\n"
. "</div></body></html>\n";
file_put_contents($dir. '/index.html', $html);

$meta = [
'date' => $dateStr,
'title' => $diary['title'],
'prompt_task_id' => $promptTaskId,
'scene' => $scene,
'image_file' => $imageName,
'image_chat_id' => $imageChat!== null? (int) $imageChat: null,
'image_source_id' => $imageSource,
'routes' => [
'diary' => 'local (closed, PC0025 Qwen4) via shiori-diary.php',
'illustration_prompt' => 'written by Shiori herself, local (closed) via shiori-picture-diary.php prompt',
'image_generation' => 'MAGI WebUI chat image generation (Codex worker); only her illustration prompt text leaves the closed domain, never the diary body',
],
'built_at' => (new DateTime('now', $tz))->format('Y-m-d H:i:s'),
];
// ネタ被りの回避のため、その日の題材を記録する（失敗しても build は成功扱い）。
$meta['topic_history_recorded'] = pic_topic_history_record($dateStr, $scene, $promptText);
file_put_contents($dir. '/meta.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT). "\n");

echo json_encode(['ok' => true, 'dir' => $dir, 'html' => $dir. '/index.html', 'image' => $dir. '/'. $imageName, 'topic_history_recorded' => $meta['topic_history_recorded']], JSON_UNESCAPED_UNICODE). "\n";
return 0;
}

$verb = $argv[1]?? '';
try {
if ($verb === 'prompt') {
$code = pic_cmd_prompt(array_slice($argv, 2));
} elseif ($verb === 'build') {
$code = pic_cmd_build(array_slice($argv, 2));
} else {
fwrite(STDERR, "usage: shiori-picture-diary.php prompt --diary <file> [--date YYYY-MM-DD] [--dry-run]\n       shiori-picture-diary.php build --date YYYY-MM-DD --diary <file> --prompt <file> --image <file> [--image-chat N] [--image-source <id>]\n");
$code = 2;
}
} catch (Throwable $e) {
fwrite(STDERR, 'shiori-picture-diary error class='. get_class($e). "\n");
$code = pic_fail('exception');
}
exit($code);
