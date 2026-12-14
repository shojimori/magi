<?php

// MAGI パス定義の唯一の正本。
// ソースの所在はこのファイルの位置（リポジトリ構成）から算出し、
// データ・設定の所在はここでのみ切り替える（他ファイルに絶対パスを書かない）。
//
// 移行段階:
//   工程3（ソース切替）: データ・設定は旧実体（/home/muse/codex-coproc 配下）を指す。
//   工程5（データ移行）: データは /var/magi、固定設定・秘密は /etc/magi へ切り替える。

define('MAGI_ROOT', dirname(__DIR__));
define('MAGI_PHP_DIR', MAGI_ROOT . '/PHP');
define('MAGI_WWW_DIR', MAGI_ROOT . '/WWW');
define('MAGI_REMOTION_DIR', MAGI_ROOT . '/remotion');
define('MAGI_TTS_LIB', MAGI_ROOT . '/tts/lib');
define('MAGI_WIKI_DIR', MAGI_ROOT . '/wiki');

// データ・設定（工程3時点: 旧実体）
define('MAGI_QUEUE_DB', '/home/muse/codex-coproc/queue.sqlite3');
define('MAGI_CONFIG_FILE', '/home/muse/codex-coproc/webui-config.json');
define('MAGI_RATE_LIMIT_CONFIG', '/home/muse/codex-coproc/rate-limit-config.json');
define('MAGI_RATE_LIMIT_STATE', '/home/muse/codex-coproc/rate-limit-state.json');
define('MAGI_STATE_DIR', '/home/muse/codex-coproc/webui-data');
define('MAGI_WEBUI_DB', MAGI_STATE_DIR . '/webui.sqlite3');
define('MAGI_ASSETS_DIR', MAGI_STATE_DIR . '/assets');
define('MAGI_IMAGES_DIR', MAGI_STATE_DIR . '/images');
define('MAGI_VOICE_DIR', MAGI_STATE_DIR . '/voice');
define('MAGI_MOVIE_OUTPUT_DIR', MAGI_STATE_DIR . '/movie-renders');
define('MAGI_UPLOADS_DIR', '/home/muse/codex-coproc/webui-uploads');
define('MAGI_WORKERS_DIR', '/home/muse/codex-coproc');

function magi_worker_dir(int $i): string
{
    return MAGI_WORKERS_DIR . '/worker' . $i;
}

// SPA バージョンは WWW/VERSION の内容を正とする（旧: releases のリンク先名）。
function magi_spa_version(): ?string
{
    $v = @file_get_contents(MAGI_WWW_DIR . '/VERSION');
    if ($v === false) {
        return null;
    }
    $v = trim($v);
    return $v === '' ? null : $v;
}
