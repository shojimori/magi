<?php
// 栞用の派生Wikiの生成（Mori決定、2026-12-15／知識限定審議 P0）。
//
// 知識Wiki（正本、MAGI_WIKI_DIR）から、相手区分ごとに最適化した派生Wikiを
// 実体として作る。凝縮の原稿と規則は config/shiori-wiki（MAGI_SHIORI_WIKI_SRC_DIR）
// に置き、香里が書く。生成物は /var/magi/state/shiori-wiki/{internal,external}/
// に、版の刻印（正本の git コミット、生成時刻、各ページのハッシュと承認状態、
// 正本側の版ずれ drift）を含む manifest.json と共に置く。
//
// 面:
//   internal … 御主人・姉の区分用。正本知識の凝縮（ローカルの器 8192 トークンに
//              収まる大きさ）。rules.json の internal.pages に列挙した原稿のみ。
//   external … お客様・不明の区分用。既定拒否。rules.json の external.allow に
//              承認ハッシュ付きで登録した公開可能原稿だけが載る。空が正常。
//
// 承認は本文ハッシュに紐付く（版管理ゲート）: 原稿のハッシュが approved_hash と
// 一致しなければ、その版は承認失効として生成対象から外れ、manifest と
// build-log.jsonl に記録される。承認ハッシュは原稿ファイルの外（rules.json）に
// あるため、原稿の編集だけでは承認を更新できない。
//
// 使い方:
//   php shiori-wiki-build.php build   … 無条件に再生成する（手動コマンド）
//   php shiori-wiki-build.php auto    … 正本の版または規則・原稿が変わった時だけ
//                                       再生成する（cron から定期実行される）
//   php shiori-wiki-build.php check   … 変更検知だけを行い、要否を表示する
//   php shiori-wiki-build.php status  … 現在の派生の版・古さ・除外を表示する
//
// 再生成の失敗は黙らせない: build-log.jsonl に追記し、last-error.json に残し、
// 既存の生成物は壊さずに残す（生成は一時ディレクトリで組み立ててから差し替える）。

declare(strict_types=1);

require dirname(__DIR__) . '/paths.php';

const SWB_TOKEN_CHAR_RATIO = 0.85; // トークナイザ不達時の保守的な推定

function swb_log(array $entry): void
{
    $entry = ['at' => date('c')] + $entry;
    @file_put_contents(MAGI_SHIORI_WIKI_DIR . '/build-log.jsonl', json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
}

function swb_fail(string $trigger, string $message): int
{
    if (!is_dir(MAGI_SHIORI_WIKI_DIR)) {
        @mkdir(MAGI_SHIORI_WIKI_DIR, 0755, true);
    }
    swb_log(['trigger' => $trigger, 'ok' => false, 'error' => $message]);
    @file_put_contents(MAGI_SHIORI_WIKI_DIR . '/last-error.json', json_encode(['at' => date('c'), 'trigger' => $trigger, 'error' => $message], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    fwrite(STDERR, "build failed: {$message}\n");
    return 1;
}

// ローカルLLMのトークナイザで数える（shiori-worker.php と同じ方法）。
// 応答が得られなければ null（呼び出し側で推定に切り替える）。
function swb_count_tokens(string $text): ?int
{
    if ($text === '') {
        return 0;
    }
    $payload = json_encode([
        'model' => 'qwen4:35b-a3b-ud-q4-k-m',
        'prompt' => $text,
        'raw' => true,
        'stream' => false,
        'options' => ['num_predict' => 1, 'num_ctx' => 16384],
    ], JSON_UNESCAPED_UNICODE);
    if (!is_string($payload)) {
        return null;
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n",
        'content' => $payload,
        'timeout' => 60,
        'ignore_errors' => true,
    ]]);
    $url = 'http://' . MAGI_LOCAL_WORKER_HOST . ':' . MAGI_LOCAL_WORKER_PORT . '/api/generate';
    $raw = @file_get_contents($url, false, $ctx);
    if (!is_string($raw)) {
        return null;
    }
    $j = json_decode($raw, true);
    if (!is_array($j) || !isset($j['prompt_eval_count']) || !is_numeric($j['prompt_eval_count'])) {
        return null;
    }
    return (int) $j['prompt_eval_count'];
}

function swb_measure(string $text): array
{
    $t = swb_count_tokens($text);
    if ($t !== null) {
        return ['tokens' => $t, 'method' => 'ollama'];
    }
    return ['tokens' => (int) ceil(mb_strlen($text) * SWB_TOKEN_CHAR_RATIO), 'method' => 'estimate'];
}

function swb_load_rules(): ?array
{
    $raw = @file_get_contents(MAGI_SHIORI_WIKI_SRC_DIR . '/rules.json');
    if (!is_string($raw)) {
        return null;
    }
    $j = json_decode($raw, true);
    return is_array($j) ? $j : null;
}

function swb_master_head(): ?string
{
    $cmd = 'git -c safe.directory=' . escapeshellarg(MAGI_ROOT) . ' -C ' . escapeshellarg(MAGI_ROOT) . ' rev-parse HEAD 2>/dev/null';
    $out = @shell_exec($cmd);
    if (!is_string($out)) {
        return null;
    }
    $h = trim($out);
    return preg_match('/^[0-9a-f]{40}$/', $h) === 1 ? $h : null;
}

// 生成物を www-data（栞ワーカーの実行ユーザー）が読めるようにする。
// /var/magi/state のデフォルトACLは www-data に書込寄りの権限を与えるが
// ディレクトリの実行（通過）権を含まないため、名前付きACLを明示する。
function swb_fix_acl(string $dir): void
{
    @exec('setfacl -m ' . escapeshellarg('u:www-data:--x') . ' ' . escapeshellarg(MAGI_SHIORI_WIKI_DIR) . ' 2>/dev/null');
    @exec('setfacl -m ' . escapeshellarg('u:www-data:r-x') . ' ' . escapeshellarg($dir) . ' 2>/dev/null');
    foreach (glob($dir . '/*') ?: [] as $f) {
        if (is_file($f)) {
            @exec('setfacl -m ' . escapeshellarg('u:www-data:r--') . ' ' . escapeshellarg($f) . ' 2>/dev/null');
        }
    }
}

// ペルソナ凝縮版の有効性（承認ハッシュと正本の版の両方が一致するか）。
function swb_persona_condensed_state(array $rules): string
{
    $entry = $rules['persona_condensed'] ?? null;
    if (!is_array($entry)) {
        return 'absent';
    }
    $file = MAGI_SHIORI_WIKI_SRC_DIR . '/' . basename((string) ($entry['file'] ?? ''));
    if (!is_file($file)) {
        return 'manuscript_missing';
    }
    if (!hash_equals((string) ($entry['approved_hash'] ?? ''), hash_file('sha256', $file))) {
        return 'approval_expired';
    }
    $src = MAGI_ROOT . '/' . (string) ($entry['source_file'] ?? '');
    if (!is_file($src) || !hash_equals((string) ($entry['source_hash'] ?? ''), hash_file('sha256', $src))) {
        return 'source_changed';
    }
    return 'valid';
}

// 変更検知の指紋: 規則・大原則・全原稿のハッシュと、正本の版。
function swb_fingerprint(array $rules, ?string $head): string
{
    $parts = ['rules=' . hash_file('sha256', MAGI_SHIORI_WIKI_SRC_DIR . '/rules.json')];
    $prin = MAGI_SHIORI_WIKI_SRC_DIR . '/' . (string) ($rules['principles']['file'] ?? 'principles.md');
    $parts[] = 'principles=' . (is_file($prin) ? hash_file('sha256', $prin) : 'missing');
    $pc = MAGI_SHIORI_WIKI_SRC_DIR . '/' . basename((string) ($rules['persona_condensed']['file'] ?? 'persona-condensed.md'));
    $parts[] = 'persona_condensed=' . (is_file($pc) ? hash_file('sha256', $pc) : 'missing');
    foreach (['internal' => 'pages', 'external' => 'allow'] as $face => $key) {
        foreach (($rules['faces'][$face][$key] ?? []) as $p) {
            $f = MAGI_SHIORI_WIKI_SRC_DIR . '/' . $face . '/' . (string) ($p['file'] ?? '');
            $parts[] = $face . '/' . (string) ($p['file'] ?? '') . '=' . (is_file($f) ? hash_file('sha256', $f) : 'missing');
        }
    }
    $parts[] = 'head=' . (string) $head;
    return hash('sha256', implode("\n", $parts));
}

function swb_current_fingerprint(): ?string
{
    foreach (['internal', 'external'] as $face) {
        $raw = @file_get_contents(MAGI_SHIORI_WIKI_DIR . '/' . $face . '/manifest.json');
        if (!is_string($raw)) {
            return null;
        }
        $j = json_decode($raw, true);
        if (!is_array($j) || !isset($j['fingerprint'])) {
            return null;
        }
        if ($face === 'internal') {
            $fp = (string) $j['fingerprint'];
        } elseif ((string) $j['fingerprint'] !== $fp) {
            return null; // 面の間で指紋が食い違う＝生成が途中で止まった状態
        }
    }
    return $fp ?? null;
}

// 1面を一時ディレクトリに組み立てる。戻り値: [manifest配列, 生成ページ数]
function swb_build_face(string $face, array $faceRules, string $listKey, ?string $head, string $fingerprint, string $tmpDir): array
{
    $srcDir = MAGI_SHIORI_WIKI_SRC_DIR . '/' . $face;
    $pages = [];
    $excluded = [];
    $totalTokens = 0;
    foreach (($faceRules[$listKey] ?? []) as $entry) {
        $file = basename((string) ($entry['file'] ?? ''));
        if ($file === '') {
            continue;
        }
        $src = $srcDir . '/' . $file;
        $content = @file_get_contents($src);
        if (!is_string($content)) {
            $excluded[] = ['file' => $file, 'reason' => 'manuscript_missing'];
            continue;
        }
        $hash = hash('sha256', $content);
        $approvedHash = (string) ($entry['approved_hash'] ?? '');
        if ($approvedHash === '' || !hash_equals($approvedHash, $hash)) {
            // 本文が変われば承認は自動失効する（版管理ゲート）。
            $excluded[] = ['file' => $file, 'reason' => 'approval_expired', 'sha256' => $hash];
            continue;
        }
        $m = swb_measure($content);
        $sources = [];
        foreach (($entry['sources'] ?? []) as $s) {
            $sp = MAGI_ROOT . '/' . (string) $s;
            $cur = is_file($sp) ? hash_file('sha256', $sp) : null;
            $recorded = $entry['source_hashes'][$s] ?? null;
            $sources[] = [
                'file' => (string) $s,
                'recorded_sha256' => $recorded,
                'current_sha256' => $cur,
                'drift' => $recorded !== null && $cur !== null && $recorded !== $cur,
            ];
        }
        file_put_contents($tmpDir . '/' . $file, $content);
        @chmod($tmpDir . '/' . $file, 0644);
        $pages[] = [
            'file' => $file,
            'sha256' => $hash,
            'chars' => mb_strlen($content),
            'tokens' => $m['tokens'],
            'token_method' => $m['method'],
            'approval' => 'approved',
            'sources' => $sources,
        ];
        $totalTokens += $m['tokens'];
    }
    $manifest = [
        'face' => $face,
        'partner_classes' => $faceRules['partner_classes'] ?? [],
        'source_commit' => $head,
        'generated_at' => date('c'),
        'fingerprint' => $fingerprint,
        'total_tokens' => $totalTokens,
        'pages' => $pages,
        'excluded' => $excluded,
    ];
    // 面の入口（人間用。正本 index と同様、この全文は栞には渡さない）。
    $idx = "# 派生Wiki（{$face}）\n\n";
    $idx .= "- 正本の版（git）: " . ($head ?? '不明') . "\n";
    $idx .= "- 生成: " . $manifest['generated_at'] . "\n";
    $idx .= "- 対象区分: " . implode(', ', $manifest['partner_classes']) . "\n";
    $idx .= "- 合計トークン: {$totalTokens}\n\n";
    $idx .= "## ページ\n";
    foreach ($pages as $p) {
        $drift = array_filter($p['sources'], fn($s) => !empty($s['drift']));
        $idx .= "- {$p['file']}（{$p['tokens']}トークン" . ($drift ? '、正本に版ずれあり' : '') . "）\n";
    }
    if ($pages === []) {
        $idx .= "（なし）\n";
    }
    if ($excluded !== []) {
        $idx .= "\n## 除外（承認失効・原稿なし）\n";
        foreach ($excluded as $e) {
            $idx .= "- {$e['file']}: {$e['reason']}\n";
        }
    }
    file_put_contents($tmpDir . '/index.md', $idx);
    @chmod($tmpDir . '/index.md', 0644);
    file_put_contents($tmpDir . '/manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    @chmod($tmpDir . '/manifest.json', 0644);
    return [$manifest, count($pages)];
}

// 一時ディレクトリを本番の面ディレクトリへ差し替える。
function swb_swap(string $tmpDir, string $face): void
{
    $dest = MAGI_SHIORI_WIKI_DIR . '/' . $face;
    $prev = MAGI_SHIORI_WIKI_DIR . '/.prev-' . $face;
    if (is_dir($prev)) {
        swb_rmtree($prev);
    }
    if (is_dir($dest)) {
        rename($dest, $prev);
    }
    rename($tmpDir, $dest);
    if (is_dir($prev)) {
        swb_rmtree($prev);
    }
}

function swb_rmtree(string $dir): void
{
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

function swb_build(string $trigger): int
{
    $rules = swb_load_rules();
    if ($rules === null) {
        return swb_fail($trigger, 'rules.json が読めない（' . MAGI_SHIORI_WIKI_SRC_DIR . '/rules.json）');
    }
    if (!is_dir(MAGI_SHIORI_WIKI_DIR)) {
        @mkdir(MAGI_SHIORI_WIKI_DIR, 0755, true);
    }
    $head = swb_master_head();
    $fingerprint = swb_fingerprint($rules, $head);
    $summary = [];
    foreach (['internal' => 'pages', 'external' => 'allow'] as $face => $listKey) {
        $tmpDir = MAGI_SHIORI_WIKI_DIR . '/.build-' . $face . '-' . getmypid();
        @mkdir($tmpDir, 0755, true);
        try {
            [$manifest, $n] = swb_build_face($face, $rules['faces'][$face] ?? [], $listKey, $head, $fingerprint, $tmpDir);
        } catch (Throwable $e) {
            if (is_dir($tmpDir)) {
                swb_rmtree($tmpDir);
            }
            return swb_fail($trigger, $face . ' 面の生成で例外: ' . $e->getMessage());
        }
        swb_swap($tmpDir, $face);
        swb_fix_acl(MAGI_SHIORI_WIKI_DIR . '/' . $face);
        $summary[$face] = [
            'pages' => $n,
            'total_tokens' => $manifest['total_tokens'],
            'excluded' => array_map(fn($e) => $e['file'] . ':' . $e['reason'], $manifest['excluded']),
            'drift' => array_values(array_filter(array_map(function ($p) {
                foreach ($p['sources'] as $s) {
                    if (!empty($s['drift'])) {
                        return $p['file'] . '<-' . $s['file'];
                    }
                }
                return null;
            }, $manifest['pages']))),
        ];
    }
    @unlink(MAGI_SHIORI_WIKI_DIR . '/last-error.json');
    $summary['persona_condensed'] = swb_persona_condensed_state($rules);
    swb_log(['trigger' => $trigger, 'ok' => true, 'source_commit' => $head, 'faces' => $summary]);
    echo json_encode(['ok' => true, 'trigger' => $trigger, 'source_commit' => $head, 'faces' => $summary], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    return 0;
}

function swb_status(): int
{
    $head = swb_master_head();
    $out = ['master_head' => $head, 'faces' => []];
    foreach (['internal', 'external'] as $face) {
        $raw = @file_get_contents(MAGI_SHIORI_WIKI_DIR . '/' . $face . '/manifest.json');
        $j = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($j)) {
            $out['faces'][$face] = ['built' => false];
            continue;
        }
        $out['faces'][$face] = [
            'built' => true,
            'source_commit' => $j['source_commit'] ?? null,
            'stale' => ($j['source_commit'] ?? null) !== $head,
            'generated_at' => $j['generated_at'] ?? null,
            'total_tokens' => $j['total_tokens'] ?? null,
            'pages' => array_map(fn($p) => $p['file'], $j['pages'] ?? []),
            'excluded' => $j['excluded'] ?? [],
        ];
    }
    $err = @file_get_contents(MAGI_SHIORI_WIKI_DIR . '/last-error.json');
    if (is_string($err)) {
        $out['last_error'] = json_decode($err, true);
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    return 0;
}

$cmd = $argv[1] ?? 'status';
switch ($cmd) {
    case 'build':
        exit(swb_build('manual'));
    case 'auto':
        $rules = swb_load_rules();
        if ($rules === null) {
            exit(swb_fail('auto', 'rules.json が読めない'));
        }
        $fp = swb_fingerprint($rules, swb_master_head());
        if (swb_current_fingerprint() === $fp) {
            echo json_encode(['ok' => true, 'trigger' => 'auto', 'changed' => false], JSON_UNESCAPED_UNICODE) . "\n";
            exit(0);
        }
        exit(swb_build('auto'));
    case 'check':
        $rules = swb_load_rules();
        if ($rules === null) {
            exit(swb_fail('check', 'rules.json が読めない'));
        }
        $fp = swb_fingerprint($rules, swb_master_head());
        $cur = swb_current_fingerprint();
        echo json_encode(['ok' => true, 'needs_build' => $cur !== $fp, 'current' => $cur, 'expected' => $fp], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
        exit(0);
    case 'status':
        exit(swb_status());
    default:
        fwrite(STDERR, "usage: shiori-wiki-build.php [build|auto|check|status]\n");
        exit(2);
}
