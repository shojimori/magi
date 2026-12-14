<?php

// 稼働中のMAGI WebUI全クライアントへ強制リロード(webui.reload)を配信する。
// 使い方: php app/reload-webui.php [理由]
// デーモン(127.0.0.1:4510)へローカル接続して発火する。ブラウザ側(/notify)は
// 通知専用のため、この発火はローカルCLIと認証済みAPI経由でのみ可能。

require_once dirname(__DIR__) . '/paths.php';

class ReloadWebui
{
    public const daemon_host = '127.0.0.1';
    public const daemon_port = 4510;
    public const client_secret_path = MAGI_CLIENT_SECRET;
    public const event_sent = 'webui.reload.sent';
    public const event_webui_reload = 'webui.reload';
    public const timeout_sec = 5;
    public const __end = null;


    public function clientSecret()
    {
        /* reloadClientSecretLog: same guards as the daemon side (no symlink, bounded read, token charset); the value is never printed or logged */
        $raw = is_link(self::client_secret_path) ? false : @file_get_contents(self::client_secret_path, false, null, 0, 8193);
        if ($raw === false || strlen($raw) > 8192) {
            return null;
        }
        $v = trim($raw);
        return preg_match('#^[A-Za-z0-9._~+/=:-]{1,4096}$#', $v) ? $v : null;
    }

    public function writeAll($sock, $data)
    {
        /* reloadWsSafe: full write, never a truncated handshake/frame */
        $sent = 0;
        $total = strlen($data);
        while ($sent < $total) {
            $n = @fwrite($sock, substr($data, $sent));
            if ($n === false || $n === 0) {
                return false;
            }
            $sent += $n;
        }
        return true;
    }

    public function main($argv)
    {
        if (count($argv) > 2) { fwrite(STDERR, "usage: reload-webui.php [reason]\n"); return 2; } /* reloadArgStrict: extra args must not be silently ignored */
        $reason = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $argv[1] ?? 'manual') ?? 'manual', 0, 2000); /* reloadArgStrict: no control-char injection / UTF-8 split in broadcast reason */
        $sock = @stream_socket_client('tcp://' . self::daemon_host . ':' . self::daemon_port, $errno, $errstr, self::timeout_sec);
        if ($sock === false) {
            fwrite(STDERR, 'daemon connect failed: ' . mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $errstr) ?? '', 0, 500) . ' (' . __LINE__ . ")\n"); /* reloadArgStrict: errstr must not inject log lines */
            return 1;
        }
        stream_set_timeout($sock, self::timeout_sec);
        $key = base64_encode(random_bytes(16));
        $clientSecret = $this->clientSecret();
        if ($clientSecret === null) {
            fwrite(STDERR, 'client secret unavailable (' . __LINE__ . ")\n");
            fclose($sock);
            return 1;
        }
        if (!$this->writeAll($sock, "GET / HTTP/1.1\r\nHost: " . self::daemon_host . ':' . self::daemon_port . "\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: " . $key . "\r\nSec-WebSocket-Version: 13\r\nX-Magi-Client-Secret: " . $clientSecret . "\r\n\r\n")) {
            fwrite(STDERR, 'daemon handshake write failed (' . __LINE__ . ")\n");
            fclose($sock);
            return 1;
        }
        $buf = '';
        while (strpos($buf, "\r\n\r\n") === false && strlen($buf) <= 65536) {
            $chunk = fread($sock, 4096);
            if ($chunk === '' || $chunk === false) {
                break;
            }
            $buf .= $chunk;
        }
        if (strpos($buf, "\r\n\r\n") === false || !preg_match('#^HTTP/\S+ 101\b#', $buf)) { /* reloadHandshakeStrict: a partial 101 header without terminator must not be parsed as frame data */
            fwrite(STDERR, 'daemon handshake failed (' . __LINE__ . ")\n");
            fclose($sock);
            return 1;
        }
        $data = substr($buf, strpos($buf, "\r\n\r\n") + 4);
        $payload = json_encode(['type' => self::event_webui_reload, 'reason' => $reason], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($payload === false) { fwrite(STDERR, 'payload encode failed (' . __LINE__ . ")\n"); fclose($sock); return 1; } /* reloadHandshakeStrict: strlen(false) is a TypeError */
        $len = strlen($payload); /* reloadHandshakeStrict */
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
        if (!$this->writeAll($sock, $head . $mask . $masked)) {
            fwrite(STDERR, 'daemon frame write failed (' . __LINE__ . ")\n");
            fclose($sock);
            return 1;
        }
        $deadline = time() + self::timeout_sec;
        $result = null;
        while (time() < $deadline) {
            $chunk = fread($sock, 65536);
            if ($chunk === '' || $chunk === false) {
                if (feof($sock)) {
                    break;
                }
                continue;
            }
            $data .= $chunk;
            if (strlen($data) > 1048576) {
                break;
            }
            while (strlen($data) >= 2) {
                $fin = (ord($data[0]) & 0x80) !== 0;
                $opcode = ord($data[0]) & 0x0f;
                $maskedFrame = (ord($data[1]) & 0x80) !== 0;
                $payLen = ord($data[1]) & 0x7f;
                $offset = 2;
                if ($payLen === 126) {
                    if (strlen($data) < 4) {
                        break;
                    }
                    $payLen = unpack('n', substr($data, 2, 2))[1];
                    $offset = 4;
                } elseif ($payLen === 127) {
                    if (strlen($data) < 10) {
                        break;
                    }
                    $parts = unpack('N2', substr($data, 2, 8));
                    if ($parts[1] !== 0) {
                        break 2;
                    }
                    $payLen = $parts[2];
                    $offset = 10;
                }
                if ($payLen > 1048576) {
                    break 2;
                }
                $maskKey = '';
                if ($maskedFrame) {
                    if (strlen($data) < $offset + 4) {
                        break;
                    }
                    $maskKey = substr($data, $offset, 4);
                    $offset += 4;
                }
                if (strlen($data) < $offset + $payLen) {
                    break;
                }
                $frame = substr($data, $offset, $payLen);
                if ($maskedFrame) {
                    for ($i = 0; $i < $payLen; $i++) {
                        $frame[$i] = $frame[$i] ^ $maskKey[$i % 4];
                    }
                }
                $data = substr($data, $offset + $payLen);
                if ($opcode === 0 || $opcode === 1 || $opcode === 2) {
                    $frag = ($frag ?? '') . $frame;
                    if (strlen($frag) > 1048576) {
                        break 2;
                    }
                    if (!$fin) {
                        continue;
                    }
                    $frame = $frag;
                    $frag = '';
                } else {
                    continue;
                }
                $msg = json_decode($frame, true);
                if (is_array($msg) && ($msg['event'] ?? '') === self::event_sent) {
                    $result = $msg;
                    break 2;
                }
            }
        }
        fclose($sock);
        if ($result === null) {
            fwrite(STDERR, 'no ack from daemon (' . __LINE__ . ")\n");
            return 1;
        }
        $clients = $result['clients'] ?? 0; $clients = (is_int($clients) || (is_string($clients) && preg_match('/^[0-9]{1,9}$/', trim($clients)))) ? max(0,(int)$clients) : 0; /* reloadClientsStrict */
        echo self::event_webui_reload . ' sent to ' . $clients . " client(s)\n";
        return 0;
    }
}

$app = new ReloadWebui();
exit($app->main($argv));
