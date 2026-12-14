<?php
// Shared helpers for MAGI final movie output (Remotion).
// The movie editor is the editor *for* Remotion; editing itself is
// automated by AI (see magi-movie-ai.php), and the final render is
// always Remotion (/usr/local/Auto/magi/remotion/render.mjs).
declare(strict_types=1);

function movie_transitions(): array {
  return ['cut','fade','dip-black','dip-white','wipe-left','wipe-right','wipe-up','wipe-down',
    'wipe-diagonal','wipe-center-h','wipe-center-v','wipe-clock','iris-circle','iris-diamond',
    'iris-box','slide-left','slide-right','slide-up','slide-down','zoom-in','zoom-out'];
}
function movie_sstr($v): string { return is_scalar($v) ? (string)$v : ''; }
function movie_finite_float($v, float $d = 0.0): float { /* movieLibStrict */ return (is_numeric($v) && is_finite((float)$v)) ? (float)$v : $d; }
function movie_strict_int($v, int $d = 0): int { /* movieLibStrict */ if (is_int($v)) return $v; if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= 9007199254740991) return (int)$v; if (is_string($v) && preg_match('/^-?[0-9]{1,15}$/', trim($v))) return (int)trim($v); return $d; }
/* movieBoundedJson: bounded JSON file read, oversize is not partial data */
function movie_json_file(string $path, int $max) { if (is_link($path) || !is_file($path)) return null; /* boundedJsonLinkSafe */ $raw = @file_get_contents($path, false, null, 0, $max + 1);
  if ($raw === false || strlen($raw) > $max) return null; return json_decode($raw, true); }

function movie_edit_sanitize_lib($v): array {
  $cut = ['id'=>'','asset'=>'','duration'=>2.0,'transition'=>'cut','transition_sec'=>0.5,'dialogue'=>'',
    'dialogue_pos'=>'bottom','dialogue_color'=>'#ffffff','dialogue_bg'=>'#000000','dialogue_bg_opacity'=>0.55,'dialogue_size'=>28,'dialogue_font'=>'',
    'dialogue_shadow'=>false,'dialogue_shadow_color'=>'#000000','dialogue_outline'=>false,'dialogue_outline_color'=>'#000000'];
  $d = ['title'=>'','aspect'=>'16:9','cuts'=>[],'bgm'=>'','bgm_volume'=>0.4];
  if (!is_array($v)) return $d;
  $d['title'] = mb_substr(trim(movie_sstr($v['title'] ?? '')), 0, 80);
  if (in_array($v['aspect'] ?? '', ['16:9','9:16','1:1','4:3','3:4','21:9'], true)) $d['aspect'] = $v['aspect'];
  $color = function ($x, $def) { $x = strtolower(trim(movie_sstr($x))); return preg_match('/^#[0-9a-f]{6}$/', $x) ? $x : $def; };
  $num = function ($x, $def, $lo, $hi) { return (is_numeric($x) && is_finite((float)$x)) ? max($lo, min($hi, (float)$x)) : $def; }; /* movieLibNumFiniteDefault: 1e999 cut values fall back, not clamp to max */
  /* bgmAudioAsset: BGM is an audio asset (sha256 hash) attached to the
     whole movie, not to a cut. Volume is a plain 0..1 gain. */
  $bh = strtolower(trim(movie_sstr($v['bgm'] ?? '')));
  $d['bgm'] = preg_match('/^[a-f0-9]{64}$/', $bh) ? $bh : '';
  $d['bgm_volume'] = round($num($v['bgm_volume'] ?? null, 0.4, 0, 1), 2);
  $seenIds = [];
  if (is_array($v['cuts'] ?? null)) foreach ($v['cuts'] as $c) {
    if (!is_array($c)) continue;
    if (count($d['cuts']) >= 100) break;
    $n = $cut;
    $n['id'] = preg_replace('/[^A-Za-z0-9_-]/', '', movie_sstr($c['id'] ?? '')) ?? ''; /* movieLibStrict */
    if ($n['id'] === '' || in_array($n['id'], $seenIds, true)) $n['id'] = 'cut' . (count($d['cuts']) + 1);
    $baseId = $n['id']; $suffix = 2; while (in_array($n['id'], $seenIds, true)) $n['id'] = $baseId . '-' . ($suffix++); $seenIds[] = $n['id'];
    $h = strtolower(trim(movie_sstr($c['asset'] ?? '')));
    $n['asset'] = preg_match('/^[a-f0-9]{64}$/', $h) ? $h : '';
    $n['duration'] = round($num($c['duration'] ?? null, 2.0, 0.5, 60), 1);
    if (in_array($c['transition'] ?? '', movie_transitions(), true)) $n['transition'] = $c['transition'];
    $n['transition_sec'] = round(min($n['duration'], $num($c['transition_sec'] ?? null, 0.5, 0, 3)), 1);
    $n['dialogue'] = mb_substr(movie_sstr($c['dialogue'] ?? ''), 0, 200);
    if (in_array($c['dialogue_pos'] ?? '', ['bottom','top','center','bottom-left','bottom-right','top-left','top-right'], true)) $n['dialogue_pos'] = $c['dialogue_pos'];
    $n['dialogue_color'] = $color($c['dialogue_color'] ?? '', '#ffffff');
    /* dialogueShadowOutline: per-cut subtitle shadow/outline, default off
       (existing data renders exactly as before). Offset/blur/width are
       fixed renderer-side in MagiMovie.tsx. */
    $on = function ($x) { return $x === true || $x === 1 || $x === '1' || $x === 'true'; };
    $n['dialogue_shadow'] = $on($c['dialogue_shadow'] ?? false);
    $n['dialogue_shadow_color'] = $color($c['dialogue_shadow_color'] ?? '', '#000000');
    $n['dialogue_outline'] = $on($c['dialogue_outline'] ?? false);
    $n['dialogue_outline_color'] = $color($c['dialogue_outline_color'] ?? '', '#000000');
    $n['dialogue_bg'] = $color($c['dialogue_bg'] ?? '', '#000000');
    $n['dialogue_bg_opacity'] = round($num($c['dialogue_bg_opacity'] ?? null, 0.55, 0, 1), 2);
    $n['dialogue_size'] = movie_strict_int(round($num($c['dialogue_size'] ?? null, 28, 12, 72))); /* movieLibStrict */
    if (in_array($c['dialogue_font'] ?? null, ['', 'standard', 'notosansjp', 'notoserifjp', 'notosansmono', 'notosans', 'notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'], true)) $n['dialogue_font'] = $c['dialogue_font'];
    $d['cuts'][] = $n;
  }
  return $d;
}

function movie_aspect_size(string $aspect): array {
  return ['16:9'=>[1920,1080],'9:16'=>[1080,1920],'1:1'=>[1080,1080],
    '4:3'=>[1440,1080],'3:4'=>[1080,1440],'21:9'=>[2520,1080]][$aspect] ?? [1920,1080];
}

function movie_asset_file(string $assetsDir, string $hash): ?string {
  if (!preg_match('/^[a-f0-9]{64}$/', $hash)) return null;
  $base = realpath($assetsDir);
  if ($base === false) return null;
  foreach (['png','jpg','jpeg','webp','gif'] as $ext) {
    $real = realpath($base . '/' . $hash . '.' . $ext);
    if ($real !== false && is_file($real) && dirname($real) === $base) return $real;
  }
  return null;
}

/* bgmAudioAsset: same hash-keystore lookup as movie_asset_file, but for
   audio files (BGM). Kept separate so image handling is unchanged. */
function movie_audio_asset_file(string $assetsDir, string $hash): ?string {
  if (!preg_match('/^[a-f0-9]{64}$/', $hash)) return null;
  $base = realpath($assetsDir);
  if ($base === false) return null;
  foreach (['mp3','m4a','aac','wav','ogg','flac'] as $ext) {
    $real = realpath($base . '/' . $hash . '.' . $ext);
    if ($real !== false && is_file($real) && dirname($real) === $base) return $real;
  }
  return null;
}

// Prepare a render job dir: copy cut images, write props.json.
// Returns total seconds. Throws on unusable input.
function movie_render_prepare(string $jobDir, array $movieEdit, bool $subtitles, string $assetsDir, string $subtitleFont = ''): float {
  if (!in_array($subtitleFont, ['', 'notosansjp', 'notoserifjp', 'notosansmono', 'notosans', 'notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'], true)) $subtitleFont = '';
  /* moviePrepareSafe: never trust caller-sanitized shape; casts of arrays warn/corrupt props */
  if (is_link($jobDir)) throw new RuntimeException('ジョブ保存先が不正です'); /* regularFileDirLinkSafe */
  $movieEdit = movie_edit_sanitize_lib($movieEdit);
  $cuts = $movieEdit['cuts'] ?? [];
  if (!is_array($cuts) || !$cuts) throw new RuntimeException('カットがありません');
  $total = 0.0;
  foreach ($cuts as $c) $total += movie_finite_float($c['duration'] ?? 0); /* movieLibStrict */
  if ($total <= 0 || $total > 600) throw new RuntimeException('全体の尺は600秒以内にしてください');
  if (is_link($jobDir . '/cuts')) throw new RuntimeException('カット保存先が不正です'); /* moviePrepareSafe */
  if (!is_dir($jobDir . '/cuts') && !@mkdir($jobDir . '/cuts', 0770, true) && !is_dir($jobDir . '/cuts'))
    throw new RuntimeException('カット保存先を作成できません');
  $jobId = basename($jobDir);
  $propsCuts = [];
  foreach ($cuts as $i => $c) {
    $src = '';
    $hash = movie_sstr($c['asset'] ?? ''); /* movieLibStrict */
    if ($hash !== '') {
      $file = movie_asset_file($assetsDir, $hash);
      if ($file === null) throw new RuntimeException('カット' . ($i + 1) . 'のアセットが見つかりません');
      $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
      $name = 'cut' . ($i + 1) . '.' . $ext;
      $dstCut = $jobDir . '/cuts/' . $name; /* moviePrepareSafe: partial copy must not render */
      if (is_link($dstCut)) @unlink($dstCut);
      if (!@copy($file, $dstCut) || @hash_file('sha256', $dstCut) !== @hash_file('sha256', $file)) { @unlink($dstCut); throw new RuntimeException('カット画像のコピーに失敗しました'); }
      $src = $jobId . '/' . $name;
    }
    $propsCuts[] = [
      'src' => $src,
      'duration' => movie_finite_float($c['duration'] ?? 0), /* movieLibStrict */
      'transition' => movie_sstr($c['transition'] ?? ''), /* movieLibStrict */
      'transition_sec' => movie_finite_float($c['transition_sec'] ?? 0), /* movieLibStrict */
      'dialogue' => movie_sstr($c['dialogue'] ?? ''), /* movieLibStrict */
      'dialogue_pos' => movie_sstr($c['dialogue_pos'] ?? ''), /* movieLibStrict */
      'dialogue_color' => movie_sstr($c['dialogue_color'] ?? ''), /* movieLibStrict */
      'dialogue_bg' => movie_sstr($c['dialogue_bg'] ?? ''), /* movieLibStrict */
      'dialogue_bg_opacity' => movie_finite_float($c['dialogue_bg_opacity'] ?? 0), /* movieLibStrict */
      'dialogue_size' => movie_strict_int($c['dialogue_size'] ?? 28, 28), /* movieLibStrict */
      'dialogue_shadow' => !empty($c['dialogue_shadow']),
      'dialogue_shadow_color' => movie_sstr($c['dialogue_shadow_color'] ?? ''),
      'dialogue_outline' => !empty($c['dialogue_outline']),
      'dialogue_outline_color' => movie_sstr($c['dialogue_outline_color'] ?? ''),
      'dialogue_font' => (in_array($c['dialogue_font'] ?? null, ['standard', 'notosansjp', 'notoserifjp', 'notosansmono', 'notosans', 'notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'], true) ? $c['dialogue_font'] : $subtitleFont),
    ];
  }
  /* bgmAudioAsset: copy the BGM audio asset into the job dir (verified
     like cut images) and point props at it. No bgm -> empty src, and the
     composition renders video-only exactly as before. */
  $bgmSrc = '';
  $bgmVolume = 0.4;
  $bgmHash = strtolower(trim(movie_sstr($movieEdit['bgm'] ?? ''))); /* movieLibStrict */
  if ($bgmHash !== '') {
    $bgmFile = movie_audio_asset_file($assetsDir, $bgmHash);
    if ($bgmFile === null) throw new RuntimeException('BGMのアセットが見つかりません');
    if (is_link($jobDir . '/audio')) throw new RuntimeException('BGM保存先が不正です');
    if (!is_dir($jobDir . '/audio') && !@mkdir($jobDir . '/audio', 0770, true) && !is_dir($jobDir . '/audio'))
      throw new RuntimeException('BGM保存先を作成できません');
    $bext = strtolower(pathinfo($bgmFile, PATHINFO_EXTENSION));
    $bdst = $jobDir . '/audio/bgm.' . $bext;
    if (is_link($bdst)) @unlink($bdst);
    if (!@copy($bgmFile, $bdst) || @hash_file('sha256', $bdst) !== @hash_file('sha256', $bgmFile)) { @unlink($bdst); throw new RuntimeException('BGMのコピーに失敗しました'); }
    $bgmSrc = $jobId . '/audio/bgm.' . $bext;
    $bgmVolume = movie_finite_float($movieEdit['bgm_volume'] ?? 0.4); /* movieLibStrict */
    if ($bgmVolume < 0 || $bgmVolume > 1) $bgmVolume = 0.4;
  }
  [$w, $h] = movie_aspect_size(movie_sstr($movieEdit['aspect'] ?? '16:9')); /* movieLibStrict */
  $props = ['title' => movie_sstr($movieEdit['title'] ?? ''), /* movieLibStrict */ 'width' => $w, 'height' => $h,
    'fps' => 30, 'subtitles' => $subtitles, 'cuts' => $propsCuts,
    'bgm' => $bgmSrc, 'bgm_volume' => $bgmVolume];
  if (is_link($jobDir . '/props.json')) @unlink($jobDir . '/props.json'); /* regularFileDirLinkSafe: never write props through a symlink */
  $propsJson = json_encode($props, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  // movieLibWriteVerify: partial props would render with stale/default cuts
  if ($propsJson === false || @file_put_contents($jobDir . '/props.json', $propsJson) !== strlen($propsJson))
    throw new RuntimeException('props.json write failed');
  return $total;
}

function movie_status_write(string $jobDir, array $patch): void {
  if (is_link($jobDir)) return; /* regularFileDirLinkSafe */
  $path = $jobDir . '/status.json';
  $cur = movie_json_file($path, 65536); /* movieBoundedJson */
  if (!is_array($cur)) $cur = [];
  $next = array_merge($cur, $patch, ['updated_at' => date('c')]);
  // movieStatusTmpUnique: concurrent status writers shared one tmp name
  $tmp = $path . '.tmp' . getmypid() . '-' . bin2hex(random_bytes(4));
  $statusJson = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  // movieLibWriteVerify: never rename a partial/failed status into place
  if ($statusJson === false || @file_put_contents($tmp, $statusJson) !== strlen($statusJson)) { @unlink($tmp); return; }
  if (!@rename($tmp, $path)) @unlink($tmp);
}
