<?php
/* pwdSetterSafe: bounded stdin, no trim of password spaces, atomic 0640 write */
$line = fgets(STDIN, 4097);
if ($line === false) { fwrite(STDERR, "パスワードを入力してください\n"); exit(1); }
if (strlen($line) >= 4096 && substr($line, -1) !== "\n") { fwrite(STDERR, "パスワードが長すぎます\n"); exit(1); }
$pw = rtrim($line, "\r\n");
if ($pw === '') { fwrite(STDERR, "パスワードを入力してください\n"); exit(1); }
require_once __DIR__ . '/paths.php';
$path = MAGI_CONFIG_FILE;
if (is_link($path)) { fwrite(STDERR, "設定ファイルが不正です\n"); exit(1); } /* pwdSetterLinkSafe: never read/preserve settings through a planted symlink */
$raw = @file_get_contents($path, false, null, 0, 65537);
if ($raw !== false && strlen($raw) > 65536) { fwrite(STDERR, "設定ファイルが大きすぎます\n"); exit(1); }
$c = $raw === false ? [] : json_decode($raw, true);
if (!is_array($c)) { fwrite(STDERR, "設定ファイルが破損しています\n"); exit(1); }
if (!isset($c['username']) || !is_string($c['username']) || $c['username'] === '' || mb_strlen($c['username']) > 128 || preg_match('/[\x00-\x1F\x7F]/u', $c['username'])) $c['username'] = 'magi'; /* pwdUsernameStrict: preserved username beyond the 128-char login cap / with controls can never log in */
$hash = password_hash($pw, PASSWORD_DEFAULT);
if (!is_string($hash) || $hash === '') { fwrite(STDERR, "ハッシュ生成に失敗しました\n"); exit(1); }
$c['password_hash'] = $hash;
$json = json_encode($c, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
if ($json === false) { fwrite(STDERR, "設定の生成に失敗しました\n"); exit(1); }
$tmp = @tempnam(dirname($path), '.tmp-');
if ($tmp === false || dirname($tmp) !== dirname($path)) { if ($tmp !== false) @unlink($tmp); fwrite(STDERR, "一時ファイルを作成できません\n"); exit(1); }
if (!@chmod($tmp, 0640)) { @unlink($tmp); fwrite(STDERR, "一時ファイルの権限を設定できません\n"); exit(1); } /* pwdChmodStrict: tempnam is 0600; a silently failed chmod leaves config unreadable by www-data */
if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $path)) {
    @unlink($tmp); fwrite(STDERR, "設定を書き込めません\n"); exit(1);
}
if (!@chmod($path, 0640)) { fwrite(STDERR, "設定ファイルの権限を設定できません（パスワードは更新済み）\n"); exit(1); } /* pwdChmodStrict: do not report success when the web process may not read the config */
echo "設定しました\n";
