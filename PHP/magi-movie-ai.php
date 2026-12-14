<?php
// AI-automated movie editing -> Remotion final output (Mori 2026-12-14).
// The movie editor is the editor *for* Remotion, but the editing work
// itself is automated: an AI worker decides the cut structure, durations,
// wipes and dialogue from the instruction + available assets, the result
// is saved as the project's movie_edit, then Remotion renders the final
// movie. Usage: php magi-movie-ai.php <jobDir>
// jobDir/ai.json: {instruction, project_id, username, aspect,
//   duration_sec, subtitles, assets:[{hash,name,prompt}]}
declare(strict_types=1);
require_once __DIR__ . '/paths.php';
require __DIR__ . '/magi-movie-lib.php';

$WEBUI_DATA = MAGI_STATE_DIR;
$QUEUE_DB = MAGI_QUEUE_DB;
$jobDir = $argv[1] ?? '';
/* movieBoundedJson: only job dirs under movie-renders, one arg only */
$jobReal = $jobDir === '' ? false : realpath($jobDir);
$renderRoot = realpath(MAGI_MOVIE_OUTPUT_DIR);
if (count($argv) !== 2 || $jobReal === false || $renderRoot === false
    || strpos($jobReal, $renderRoot . '/') !== 0 || !is_dir($jobReal)) {
  fwrite(STDERR, "usage: magi-movie-ai.php <jobDir>\n"); exit(2); }
$jobDir = $jobReal;
$ai = movie_json_file($jobDir . '/ai.json', 1048576); /* movieBoundedJson */
if (!is_array($ai)) { movie_status_write($jobDir, ['state' => 'error', 'error' => 'ai.json不正']); exit(1); }

function daemon_enqueue(string $prompt, int $priority = 5): ?int {
  $GLOBALS['movieAiEnqueueStage'] = ''; $GLOBALS['movieAiEnqueueWaitEnd'] = ''; /* movieAiEnqueueStageRecord: unlike the orchestrator's copy of this function (retry wrapper, stage global, outcome record since round 214), this single-attempt copy returned the same null for every failure -- connect, handshake write, handshake response, payload encode, frame write, oversize frame and an unconfirmed wait were indistinguishable, and the caller could only report the bare 'デーモン接続失敗'; the failing stage and the wait-end reason are now recorded in $GLOBALS for the caller's trace. The single attempt and every return value are unchanged */
  $s = @stream_socket_client('tcp://127.0.0.1:4510', $e, $es, 5);
  if (!$s) { $GLOBALS['movieAiEnqueueStage'] = 'connect'; /* movieAiEnqueueStageRecord */ return null; }
  stream_set_timeout($s, 5);
  $key = base64_encode(random_bytes(16));
  $csRaw = is_link(MAGI_CLIENT_SECRET) ? false : @file_get_contents(MAGI_CLIENT_SECRET, false, null, 0, 8193);
  $clientSecret = ($csRaw === false || strlen($csRaw) > 8192) ? '' : trim($csRaw);
  if (!preg_match('#^[A-Za-z0-9._~+/=:-]{1,4096}$#', $clientSecret)) { fclose($s); $GLOBALS['movieAiEnqueueStage'] = 'client_secret'; /* movieAiEnqueueStageRecord: an unreadable or malformed client secret fails the attempt before the handshake; the value is never logged */ return null; }
  $writeAll = function (string $bytes) use ($s): bool { // movieAiWsSafe: partial fwrite must not truncate
    $off = 0; $n = strlen($bytes);
    while ($off < $n) { $w = @fwrite($s, substr($bytes, $off)); if ($w === false || $w === 0) return false; $off += $w; }
    return true; };
  if (!$writeAll("GET / HTTP/1.1\r\nHost: 127.0.0.1:4510\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nX-Magi-Client-Secret: $clientSecret\r\n\r\n")) { fclose($s); $GLOBALS['movieAiEnqueueStage'] = 'handshake_write'; /* movieAiEnqueueStageRecord */ return null; }
  $buf = '';
  while (strpos($buf, "\r\n\r\n") === false) { if (strlen($buf) > 65536) break; $c = fread($s, 4096); if ($c === '' || $c === false) break; $buf .= $c; }
  if (!preg_match('#^HTTP/1\.[01] 101\b#', $buf)) { fclose($s); $GLOBALS['movieAiEnqueueStage'] = 'handshake_response'; /* movieAiEnqueueStageRecord */ return null; } // movieAiWsSafe
  $pending = substr($buf, strpos($buf, "\r\n\r\n") + 4);
  $payload = json_encode(['type' => 'enqueue', 'prompt' => $prompt, 'priority' => $priority], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); // movieAiWsSafe
  if ($payload === false) { fclose($s); $GLOBALS['movieAiEnqueueStage'] = 'payload_encode'; /* movieAiEnqueueStageRecord */ return null; }
  $len = strlen($payload); $mask = random_bytes(4);
  if ($len < 126) $head = chr(0x81) . chr(0x80 | $len);
  elseif ($len < 65536) $head = chr(0x81) . chr(0x80 | 126) . pack('n', $len);
  else $head = chr(0x81) . chr(0x80 | 127) . pack('NN', 0, $len);
  $masked = '';
  for ($i = 0; $i < $len; $i++) $masked .= $payload[$i] ^ $mask[$i % 4];
  if (!$writeAll($head . $mask . $masked)) { fclose($s); $GLOBALS['movieAiEnqueueStage'] = 'frame_write'; /* movieAiEnqueueStageRecord */ return null; } // movieAiWsSafe
  $data = $pending; $deadline = time() + 10; $result = null; $frag = '';
  while (time() < $deadline) {
    $c = fread($s, 65536);
    if ($c === '' || $c === false) { if (feof($s)) break; continue; }
    $data .= $c;
    while (strlen($data) >= 2) {
      $b0 = ord($data[0]); $fin = ($b0 & 0x80) !== 0; $opcode = $b0 & 0x0f;
      $b1 = ord($data[1]); $maskedFrame = ($b1 & 0x80) !== 0; $pl = $b1 & 0x7f; $off = 2;
      if ($pl === 126) { if (strlen($data) < 4) break; $pl = unpack('n', substr($data, 2, 2))[1]; $off = 4; }
      elseif ($pl === 127) { if (strlen($data) < 10) break; $parts = unpack('N2', substr($data, 2, 8)); if ($parts[1] !== 0) { fclose($s); $GLOBALS['movieAiEnqueueStage'] = 'frame_len_field'; /* movieAiEnqueueStageRecord */ return null; } $pl = $parts[2]; $off = 10; } // movieAiWsSafe
      $maskKey = '';
      if ($maskedFrame) { if (strlen($data) < $off + 4) break; $maskKey = substr($data, $off, 4); $off += 4; }
      if ($pl > 1048576) { fclose($s); $GLOBALS['movieAiEnqueueStage'] = 'frame_too_large'; /* movieAiEnqueueStageRecord */ return null; }
      if (strlen($data) < $off + $pl) break;
      $frame = substr($data, $off, $pl); $data = substr($data, $off + $pl);
      if ($maskedFrame) for ($i = 0; $i < $pl; $i++) $frame[$i] = $frame[$i] ^ $maskKey[$i % 4];
      if ($opcode === 9 || $opcode === 10) continue;
      if ($opcode === 0) { $frag .= $frame; if (!$fin) continue; $frame = $frag; $frag = ''; }
      elseif (!$fin) { $frag = $frame; continue; }
      $j = json_decode($frame, true);
      if (is_array($j) && ($j['event'] ?? '') === 'enqueued') { $idv = $j['id'] ?? null; /* movieAiEnqueuedIdSafe */
        $result = (is_int($idv) && $idv > 0) ? $idv : ((is_string($idv) && preg_match('/^[1-9][0-9]{0,17}$/', $idv)) ? (int)$idv : null); if ($result === null) $GLOBALS['movieAiEnqueueStage'] = 'enqueued_id'; /* movieAiEnqueueStageRecord: an enqueued event arrived but its id was unusable, which is a different failure from the wait ending with no event at all */ break 2; }
    }
  }
  if ($result === null && ($GLOBALS['movieAiEnqueueStage'] ?? '') === '') { $GLOBALS['movieAiEnqueueStage'] = 'unconfirmed'; $GLOBALS['movieAiEnqueueWaitEnd'] = feof($s) ? 'eof' : 'timeout'; } /* movieAiEnqueueStageRecord: the wait ended with no usable enqueued event (the daemon closed the connection, the 10s deadline expired, or the event's id was unusable); which of those it was survived only in this record */
  fclose($s);
  return $result ?: null;
}

try {
  $instruction = mb_substr(trim(movie_sstr($ai['instruction'] ?? '')), 0, 2000);
  if ($instruction === '') throw new RuntimeException('指示が空です');
  $pid = is_int($ai['project_id'] ?? null) ? $ai['project_id'] : 0;
  $aspect = in_array($ai['aspect'] ?? '', ['16:9','9:16','1:1','4:3','3:4','21:9'], true) ? $ai['aspect'] : '16:9';
  $durationSec = (int) max(3.0, min(600.0, (is_numeric($ai['duration_sec'] ?? null) && is_finite((float)$ai['duration_sec'])) ? (float)$ai['duration_sec'] : 30.0)); /* movieAiDurationOverflowSafe: clamp before cast */ /* movieAiDurationFiniteDefault: (int)INF is undefined, fall back to 30 */
  $subtitles = !in_array($ai['subtitles'] ?? true, [false, 0, '0', 'false', 'off', 'no', ''], true); /* movieAiSubtitleBoolStrict: string 'false' must not enable subtitles */
  $assets = [];
  foreach (is_array($ai['assets'] ?? null) ? $ai['assets'] : [] as $a) {
    if (!is_array($a)) continue;
    $h = strtolower(movie_sstr($a['hash'] ?? ''));
    if (!preg_match('/^[a-f0-9]{64}$/', $h)) continue;
    $assets[] = ['hash' => $h, 'name' => mb_substr(movie_sstr($a['name'] ?? ''), 0, 80),
      'prompt' => mb_substr(movie_sstr($a['prompt'] ?? ''), 0, 200)];
    if (count($assets) >= 60) break;
  }
  $assetList = '';
  foreach ($assets as $a) $assetList .= "- {$a['hash']} 名前:{$a['name']} 内容:{$a['prompt']}\n";
  if ($assetList === '') $assetList = "（アセットなし。assetは空文字にしてセリフだけのカットにすること）\n";
  $trans = implode('/', movie_transitions());

  movie_status_write($jobDir, ['state' => 'ai-planning', 'progress' => 0, 'error' => '']);
  $prompt = "議題: ムービーAI自動編集\n"
    . "あなたは映像編集者です。次の指示で、Remotionで最終出力するムービーの編集（カット構成・各カットの尺・ワイプ等の切替・セリフとその位置・カラー）を自動で決めてください。\n\n"
    . "指示:\n{$instruction}\n\n"
    . "条件: 全体の尺は約{$durationSec}秒（合計が±10%以内）、縦横比{$aspect}、字幕は" . ($subtitles ? 'オン' : 'オフ') . "。\n"
    . "使える画像アセット（assetにはこのhashだけを使うこと。同じアセットの再利用可）:\n{$assetList}\n"
    . "回答は次のJSONだけとし、説明・前置き・コードフェンスを付けないこと:\n"
    . '{"title":"タイトル","aspect":"' . $aspect . '","cuts":[{"asset":"hashまたは空文字","duration":2.0,'
    . '"transition":"次のカットへの切替","transition_sec":0.5,"dialogue":"セリフ","dialogue_pos":"bottom",'
    . '"dialogue_color":"#ffffff","dialogue_bg":"#000000","dialogue_bg_opacity":0.55,"dialogue_size":28}]}' . "\n"
    . "transitionは {$trans} のいずれか。dialogue_posは bottom/top/center/bottom-left/bottom-right/top-left/top-right のいずれか。"
    . "durationは0.5〜60、transition_secは0〜3。起承転結と締めを意識し、セリフは短くすること。";
  $taskId = daemon_enqueue($prompt, 5);
  if ($taskId === null) { fwrite(STDERR, 'movie ai enqueue failed stage=' . ($GLOBALS['movieAiEnqueueStage'] ?? 'unknown') . ' wait_end=' . ((($GLOBALS['movieAiEnqueueWaitEnd'] ?? '') !== '') ? $GLOBALS['movieAiEnqueueWaitEnd'] : 'na') . "\n"); /* movieAiEnqueueFailLog: the job's status.json and the caller's error output carried only 'デーモン接続失敗', so a refused connection, a rejected handshake and an unconfirmed wait were indistinguishable for the movie path; the stage now reaches this process's STDERR (the channel its catch already reports on). The exception and the status text are unchanged */ throw new RuntimeException('デーモン接続失敗'); }
  movie_status_write($jobDir, ['state' => 'ai-planning', 'task_id' => $taskId]);

  $db = new PDO('sqlite:file:' . $QUEUE_DB . '?mode=ro');
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $deadline = time() + 900;
  $waitStart = time(); $lastStatus = 'missing'; $missingLogged = false; $cancelledLogged = false; /* movieAiWaitTimeoutBreakdownLog: the wait's last-seen task state is kept so a timeout can name it; the loop's exit conditions (done / failed only) are unchanged */
  $result = null;
  while (time() < $deadline) {
    $st = $db->prepare('SELECT status,result,error FROM tasks WHERE id=?');
    $st->execute([$taskId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if (!$row) { $lastStatus = 'missing'; if (!$missingLogged) { $missingLogged = true; fwrite(STDERR, "movie ai wait: task $taskId is not in the queue table (missing); treating it as pending\n"); } /* movieAiWaitMissingLog: a task row that never appears (wrong id, pruned queue) pends exactly like a queued task, so the job waited out the full 900s and reported a plain timeout with no trace that the task did not exist */ }
    else { $lastStatus = movie_sstr($row['status'] ?? ''); /* movieAiStrict */ if ($lastStatus === 'cancelled' && !$cancelledLogged) { $cancelledLogged = true; fwrite(STDERR, "movie ai wait: task $taskId is cancelled; this wait ends only on done/failed, so it will run to the deadline\n"); } /* movieAiWaitCancelledLog: a cancelled task is neither done nor failed, so the wait silently ran the full 900s and the job reported a timeout instead of the cancellation; tracing only -- ending the wait on cancelled is a behaviour change and stays pending judgement */ }
    if ($row && $row['status'] === 'done') { $result = movie_sstr($row['result'] ?? ''); /* movieAiStrict */ break; }
    if ($row && $row['status'] === 'failed') throw new RuntimeException('AI編集タスク失敗: ' . mb_substr(movie_sstr($row['error'] ?? ''), 0, 200) /* movieAiStrict */);
    sleep(3);
  }
  if ($result === null) { fwrite(STDERR, 'movie ai wait timeout after ' . (time() - $waitStart) . "s task=$taskId last_status=$lastStatus\n"); /* movieAiWaitTimeoutBreakdownLog: the timeout exception named neither the task's last state (queued, running or missing were indistinguishable) nor how long the wait ran; the exception message is unchanged */ throw new RuntimeException('AI編集がタイムアウトしました'); }

  // Extract the JSON object from the worker answer.
  $start = strpos($result, '{');
  $end = strrpos($result, '}');
  if ($start === false || $end === false || $end <= $start) throw new RuntimeException('AIの回答からJSONを取得できませんでした');
  $plan = json_decode(substr($result, $start, $end - $start + 1), true);
  if (!is_array($plan)) throw new RuntimeException('AIの回答JSONが不正です');
  $allowed = array_column($assets, 'hash');
  if (is_array($plan['cuts'] ?? null)) foreach ($plan['cuts'] as &$c) {
    if (is_array($c) && !in_array(strtolower(movie_sstr($c['asset'] ?? '')), $allowed, true)) $c['asset'] = '';
  }
  unset($c);
  // bgmAudioAsset: BGM is chosen by the caller (project/editor via
  // ai.json), not by the AI plan; carry it through sanitize so it is
  // saved into the project's movie_edit and reaches the render props.
  if (isset($ai['bgm'])) $plan['bgm'] = $ai['bgm'];
  if (isset($ai['bgm_volume'])) $plan['bgm_volume'] = $ai['bgm_volume'];
  $movieEdit = movie_edit_sanitize_lib($plan);
  if (!$movieEdit['cuts']) throw new RuntimeException('AIがカットを作れませんでした');
  $movieEdit['aspect'] = $aspect;
  $planTotal = 0.0; foreach ($movieEdit['cuts'] as $c) $planTotal += $c['duration'];
  if ($planTotal > 0 && ($planTotal < $durationSec * 0.9 || $planTotal > $durationSec * 1.1)) {
    $factor = $durationSec / $planTotal;
    foreach ($movieEdit['cuts'] as &$c) {
      $c['duration'] = round(max(0.5, min(60, $c['duration'] * $factor)), 1);
      $c['transition_sec'] = round(min($c['duration'], $c['transition_sec']), 1);
    }
    unset($c);
  }
  $editJson = json_encode($movieEdit, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  // movieAiEditWriteVerify: partial edit must not strand the job
  if ($editJson === false || @file_put_contents($jobDir . '/movie_edit.json', $editJson) !== strlen($editJson))
    throw new RuntimeException('movie_edit.json write failed');

  // Save as the project's movie_edit (editor reflects the AI edit).
  // The temp entry (pid=0) is shared by every account: only the
  // operator's own jobs may write it.
  $opCfg = movie_json_file(MAGI_CONFIG_FILE, 65536); /* movieBoundedJson */
  $sharedEntryWritable = $pid > 0
    || (is_string($ai['username'] ?? null) ? $ai['username'] : '')
       === (is_array($opCfg) && is_string($opCfg['username'] ?? null) ? $opCfg['username'] : 'magi');
  $settingsPath = $WEBUI_DATA . '/settings.json';
  $lockPath = $WEBUI_DATA . '/settings.lock'; /* auxLockLinkSafe: symlink/FIFO lock must not lock external file or block */
  $lock = (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) ? false : @fopen($lockPath, 'c'); /* movieAiSettingsLockSafe */
  if ($lock && (is_link($lockPath) || !is_file($lockPath))) { fclose($lock); $lock = false; }
  if (!$lock || !flock($lock, LOCK_EX)) { if ($lock) fclose($lock); $lock = false; }
  $store = movie_json_file($settingsPath, 8388608); /* movieBoundedJson */
  if (!is_array($store)) { if ($lock) { flock($lock, LOCK_UN); fclose($lock); } throw new RuntimeException('設定ファイルが破損しています'); }
  if ($lock !== false && $sharedEntryWritable && is_array($store)) { /* movieAiSettingsLockSafe */
    if (!is_array($store['project_settings'] ?? null)) $store['project_settings'] = [];
    if (!is_array($store['project_settings'][movie_sstr($pid) /* movieAiStrict */] ?? null)) $store['project_settings'][movie_sstr($pid) /* movieAiStrict */] = [];
    $store['project_settings'][movie_sstr($pid) /* movieAiStrict */]['movie_edit'] = $movieEdit;
    $total = 0.0;
    foreach ($movieEdit['cuts'] as $c) $total += $c['duration'];
    if ($total > 0) $store['project_settings'][movie_sstr($pid) /* movieAiStrict */]['movie_duration_sec'] = max(1, min(3600, movie_strict_int(round($total)))) /* movieAiStrict */;
    $tmp = @tempnam(dirname($settingsPath), '.tmp-'); /* movieAiSettingsLockSafe: predictable tmp follows symlinks */
    $json = json_encode($store, JSON_INVALID_UTF8_SUBSTITUTE);
    if ($tmp !== false && dirname($tmp) === dirname($settingsPath) && $json !== false && @file_put_contents($tmp, $json) === strlen($json)) {
      $perm = @fileperms($settingsPath); @chmod($tmp, $perm === false ? 0644 : ($perm & 0777));
      if (!@rename($tmp, $settingsPath)) @unlink($tmp);
    } elseif ($tmp !== false) @unlink($tmp);
  }
  if ($lock) { flock($lock, LOCK_UN); fclose($lock); }

  movie_status_write($jobDir, ['state' => 'bundling', 'progress' => 0, 'cuts' => count($movieEdit['cuts'])]);
  movie_render_prepare($jobDir, $movieEdit, $subtitles, MAGI_ASSETS_DIR, in_array($ai['subtitle_font'] ?? null, ['', 'notosansjp', 'notoserifjp', 'notosansmono', 'notosans', 'notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'], true) ? $ai['subtitle_font'] : '');
  if (is_link($jobDir . '/render.log')) @unlink($jobDir . '/render.log'); /*movieJobLinkSafe*/
  $cmd = 'HOME=' . escapeshellarg($jobDir) . ' /usr/bin/node '
    . escapeshellarg(MAGI_REMOTION_DIR . '/render.mjs') . ' ' . escapeshellarg($jobDir)
    . ' >> ' . escapeshellarg($jobDir . '/render.log') . ' 2>&1';
  exec($cmd, $out, $code);
  if ($code !== 0) {
    $st = movie_json_file($jobDir . '/status.json', 65536); /* movieBoundedJson */
    if (($st['state'] ?? '') !== 'error') movie_status_write($jobDir, ['state' => 'error', 'error' => 'Remotion書き出しに失敗しました']);
    exit(1);
  }
  echo "done\n";
} catch (Throwable $e) {
  movie_status_write($jobDir, ['state' => 'error', 'error' => mb_substr($e->getMessage(), 0, 500)]);
  fwrite(STDERR, $e->getMessage() . "\n");
  exit(1);
}
