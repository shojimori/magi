<?php
// MAGI WebUI chat orchestrator: chat担当 settings (viewpoints/rounds/cap) from
// webui-data/settings.json. Default 1 viewpoint = one worker answers directly
// (Mori 2026-12-13). >1 viewpoints = debate rounds + integration answer.
// Usage: php magi-chat-orchestrator.php <chat_id>
declare(strict_types=1);

require_once __DIR__ . '/paths.php';
$WEBUI_DB = MAGI_WEBUI_DB;
$QUEUE_DB = MAGI_QUEUE_DB;
$DATA_DIR = MAGI_STATE_DIR;
require_once __DIR__ . '/magi-movie-lib.php';

/* orchBoundedJson: strict chat_id, 1.9 must not round to chat 1 */
$chatIdRaw = $argv[1] ?? '';
if (count($argv) !== 2 || !preg_match('/^[1-9][0-9]{0,17}$/', (string)$chatIdRaw)) { fwrite(STDERR, "chat_id required\n"); exit(1);}
$chatId = (int)$chatIdRaw;

function wdb(): PDO {
global $WEBUI_DB;
$p = new PDO('sqlite:'. $WEBUI_DB);
$p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$p->exec('PRAGMA busy_timeout=10000');
return $p;
}
function qdb(): PDO {
global $QUEUE_DB;
$p = new PDO('sqlite:file:'. $QUEUE_DB. '?mode=ro');
$p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$p->exec('PRAGMA busy_timeout=10000');
return $p;
}
function sstr($v): string { return is_scalar($v) ? (string)$v : ''; }
/* orchBoundedJson: bounded JSON file read, oversize is not partial data */
function orch_json_file(string $path, int $max) { $GLOBALS['orch_json_file_reason'] = 'not_file'; if (is_link($path)) { $GLOBALS['orch_json_file_reason'] = 'link'; return null; } /* boundedJsonLinkSafe */ if (!is_file($path)) return null; $raw = @file_get_contents($path, false, null, 0, $max + 1);
if ($raw === false) { $GLOBALS['orch_json_file_reason'] = 'read'; return null; } if (strlen($raw) > $max) { $GLOBALS['orch_json_file_reason'] = 'too_large'; return null; } $d = json_decode($raw, true); if (json_last_error() !== JSON_ERROR_NONE) { $GLOBALS['orch_json_file_reason'] = 'decode'; return null; } $GLOBALS['orch_json_file_reason'] = is_array($d) ? 'ok' : 'not_array'; return $d; }
function orch_json_file_reason(): string { return sstr($GLOBALS['orch_json_file_reason'] ?? ''); } /* orchJsonFileReason: the shared null return hid which failure occurred; callers can now read the reason of the last orch_json_file call */
function inum_strict($v, int $d = 0): int { if (is_int($v)) return $v; if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= 9007199254740991) return (int)$v; if (is_string($v)) { $t = trim($v); if (preg_match('/^-?[0-9]{1,15}$/', $t)) return (int)$t; } return $d; }
function orch_lock_open(string $path) { /* auxLockLinkSafe: symlink/FIFO lock must not lock external file or block on fopen */
if (is_link($path) || (file_exists($path) && !is_file($path))) return false; $h = @fopen($path, 'c');
if ($h && (is_link($path) || !is_file($path))) { fclose($h); return false; } return $h; }
function boolval_strict($v, bool $d = true): bool { if (is_bool($v)) return $v; if (is_numeric($v)) { $f = (float)$v; return is_finite($f) ? $f != 0.0 : $d; } /* orchBoolFiniteSafe: '1e999' must not read as true */ if (is_string($v)) { $t = strtolower(trim($v)); if (in_array($t, ['true','1','on','yes'], true)) return true; if (in_array($t, ['false','0','off','no',''], true)) return false; } return $d; }
function logmsg(string $m): void { echo date('Y-m-d H:i:s'), ' ', $m, PHP_EOL;}

// Shared secret for the daemon client face (4510 write paths). Read fresh on
// every attempt with the same guards the daemon applies (no symlink, bounded
// read, token charset); null when unavailable, and the caller then fails the
// attempt instead of connecting without it. The value is never logged.
function daemon_client_secret(): ?string {
  $p = MAGI_CLIENT_SECRET;
  $raw = is_link($p) ? false : @file_get_contents($p, false, null, 0, 8193);
  if ($raw === false || strlen($raw) > 8192) return null;
  $v = trim($raw);
  return preg_match('#^[A-Za-z0-9._~+/=:-]{1,4096}$#', $v) ? $v : null;
}

// Minimal WS client to daemon 127.0.0.1:4510 (localhost only).
function daemon_enqueue_once(string $prompt, int $priority = 5): ?int {
$GLOBALS['orchEnqueueFailStage'] = 'connect'; /* orchEnqueueFailStageLog: record the stage that failed most recently so the retry wrapper can report it when every attempt fails */
$GLOBALS['orchEnqueueWaitEnd'] = ''; /* orchEnqueueWaitEndReason: reset per attempt; the receive-cap break records 'oversize' and the wait end records 'eof' or 'timeout', so the retry wrapper can name why an unconfirmed attempt ended instead of repeating the stage global, whose last value on the null path is whatever the frame loop set speculatively while parsing */
$s = @stream_socket_client('tcp://127.0.0.1:4510', $e, $es, 5);
if (!$s) { logmsg('daemon enqueue connect failed errno=' . $e . ' errstr=' . $es); /* orchEnqueueConnectErrnoLog: the connect errno/errstr were discarded and only stage=connect reached the retry-exhaustion log, so a refused connection was indistinguishable from a timeout */ return -1; }
stream_set_timeout($s, 15);
$key = base64_encode(random_bytes(16));
$clientSecret = daemon_client_secret();
if ($clientSecret === null) { logmsg('daemon enqueue client secret unavailable'); $GLOBALS['orchEnqueueFailStage'] = 'client_secret'; /* orchEnqueueClientSecretLog: without a readable client secret the attempt fails before the handshake is written; connecting anyway would be rejected by the daemon and would hide a broken secret file behind a generic handshake failure */ fclose($s); return -1; }
$writeAll = function (string $bytes) use ($s): bool { // orchWsSafe: partial fwrite must not truncate
  $off = 0; $n = strlen($bytes);
  while ($off < $n) { $w = @fwrite($s, substr($bytes, $off)); if ($w === false || $w === 0) return false; $off += $w; }
  return true; };
$GLOBALS['orchEnqueueFailStage'] = 'handshake_write'; /* orchEnqueueFailStageLog */
$reqHead = "GET / HTTP/1.1\r\nHost: 127.0.0.1:4510\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nX-Magi-Client-Secret: $clientSecret\r\n\r\n";
/* orchEnqueueStartLineLog (request side): the handshake request head is one fixed literal whose start-line elements (method, request target, HTTP version) and header elements (Host, Upgrade, Connection, Sec-WebSocket-Version) were never re-checked after construction, and the Sec-WebSocket-Key was never checked to be the base64 encoding of a 16-byte nonce even though the expected Sec-WebSocket-Accept is derived from it; the Host value also duplicates the connect target as a separate literal, so a one-sided edit of any element would be sent with no trace. Tracing only (first occurrence per reason within this process): the bytes written are exactly the bytes constructed; the key value itself is never logged. */
$rqFire = function (string $rqReason, string $rqMsg): void {
    if (!isset($GLOBALS['orchEnqueueRequestSeen'][$rqReason])) {
        $GLOBALS['orchEnqueueRequestSeen'][$rqReason] = true;
        logmsg($rqMsg);
    }
};
if (strpos($reqHead, "GET / HTTP/1.1\r\n") !== 0) { $rqFire('request_line', 'daemon enqueue request start line diverged from GET / HTTP/1.1'); } /* orchEnqueueRequestLineLog: the request start line (method, request target, HTTP version) was never re-checked after the request head was constructed, so a diverged start line would be sent with no trace */
if (strpos($reqHead, "\r\nHost: 127.0.0.1:4510\r\n") === false || strpos($reqHead, "\r\nUpgrade: websocket\r\n") === false || strpos($reqHead, "\r\nConnection: Upgrade\r\n") === false || strpos($reqHead, "\r\nSec-WebSocket-Version: 13\r\n") === false) { $rqFire('request_head', 'daemon enqueue request header elements diverged from the expected Host/Upgrade/Connection/Version values'); } /* orchEnqueueRequestHeadLog: the request header elements were never re-checked after construction; the Host value duplicates the connect target written separately at connect time, so a one-sided edit would be sent with no trace */
$rqKeyRaw = base64_decode($key, true);
if ($rqKeyRaw === false || strlen($rqKeyRaw) !== 16 || strlen($key) !== 24) { $rqFire('request_key', 'daemon enqueue request Sec-WebSocket-Key is not the base64 encoding of a 16-byte nonce len=' . strlen($key)); } /* orchEnqueueRequestKeyLog: the key sent in the request was never checked to be a base64-encoded 16-byte nonce even though the expected accept value is derived from it; only its length is logged, never the value */
if (!$writeAll($reqHead)) { logmsg('daemon enqueue handshake request write failed'); /* orchEnqueueWriteFailPointLog: a failed write of the handshake request returned -1 with no trace at the failure point; only the stage name could reach the retry-exhaustion log, and only when every attempt failed, so a transient write failure followed by a successful retry was completely invisible */ fclose($s); return -1; }
$buf = '';
while (strpos($buf, "\r\n\r\n") === false) { if (strlen($buf) > 65536) break; $c = fread($s, 4096); if ($c === '' || $c === false) break; $buf.= $c;}
$GLOBALS['orchEnqueueFailStage'] = 'handshake_response'; /* orchEnqueueFailStageLog */
if (strpos($buf, "\r\n\r\n") === false && !preg_match('#^HTTP/1\.[01] 101\b#', $buf)) logmsg('daemon enqueue handshake response incomplete: ' . (strlen($buf) > 65536 ? 'too_large' : (feof($s) ? 'eof' : 'no_data')) . ' len=' . strlen($buf)); /* orchEnqueueHandshakeIncompleteLog: a handshake response whose headers never completed was indistinguishable from a complete non-101 response */
if (strpos($buf, "\r\n\r\n") !== false && !preg_match('#^HTTP/1\.[01] 101\b#', $buf)) logmsg('daemon enqueue handshake rejected: ' . mb_substr(strstr($buf, "\r\n", true) ?: '', 0, 120)); /* orchEnqueueHandshakeRejectedLog: a complete non-101 handshake response was indistinguishable from a truncated one; record its status line */
if (!preg_match('#^HTTP/1\.[01] 101\b#', $buf)) { fclose($s); return -1; } // orchWsSafe
/* orchEnqueueHandshakeAcceptLog: a 101 response was once trusted on its status line alone; the Sec-WebSocket-Accept value is now compared with the key that was sent, the response's own Upgrade/Connection headers are checked, and an extension or subprotocol the orchestrator never offered fails verification. Each violation is still traced (first occurrence per reason within this process), and any violation rejects the response: the attempt fails with -1 before the enqueue frame is sent. Header values are logged only when short printable tokens, otherwise as lengths; the sent key itself is never logged. */
$hsPos = strpos($buf, "\r\n\r\n");
$hsHead = $hsPos === false ? $buf : substr($buf, 0, $hsPos);
$hsViol = 0; /* orchEnqueueHandshakeRejectLog: violation count for this attempt's handshake response */
$hsFire = function (string $hsReason, string $hsMsg) use (&$hsViol): void {
    $hsViol++;
    if (!isset($GLOBALS['orchEnqueueHandshakeSeen'][$hsReason])) {
        $GLOBALS['orchEnqueueHandshakeSeen'][$hsReason] = true;
        logmsg($hsMsg);
    }
};
$hsVal = function (string $hsV): string {
    $hsV = trim($hsV);
    return preg_match('/^[\x21-\x7E ]{0,64}$/', $hsV) ? $hsV : 'len=' . strlen($hsV);
};
$hsTokens = function (string $hsV): array {
    return array_map(fn($hsT) => strtolower(trim($hsT)), explode(',', $hsV));
};
$hsExpectedAccept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
$hsAcceptCount = preg_match_all('/^Sec-WebSocket-Accept:/mi', $hsHead, $hsDm);
if ($hsAcceptCount === 0) {
    $hsFire('accept_missing', 'daemon enqueue handshake response lacks a Sec-WebSocket-Accept header (rejected)'); /* orchEnqueueAcceptMissingLog: RFC 6455 requires the 101 response to prove possession of the sent key via Sec-WebSocket-Accept; its absence was accepted with no trace */
} elseif ($hsAcceptCount > 1) {
    $hsFire('accept_dup', 'daemon enqueue handshake response carries duplicate Sec-WebSocket-Accept headers count=' . $hsAcceptCount . '; the first value was used'); /* orchEnqueueAcceptDupLog: with duplicate accept headers the first match silently determined the comparison and the remaining ones were ignored with no trace */
}
if (preg_match('/^Sec-WebSocket-Accept:[ \t]*(.*)$/mi', $hsHead, $hsM)) {
    $hsAccept = trim($hsM[1]);
    $hsRaw = base64_decode($hsAccept, true);
    if ($hsRaw === false || strlen($hsRaw) !== 20) {
        $hsFire('accept_format', 'daemon enqueue handshake response Sec-WebSocket-Accept value is not a base64-encoded 20-byte hash value=' . $hsVal($hsAccept)); /* orchEnqueueAcceptFormatLog: an accept value that is not even the base64 encoding of a 20-byte SHA-1 hash was accepted with no trace */
    } elseif ($hsAccept !== $hsExpectedAccept) {
        $hsFire('accept_mismatch', 'daemon enqueue handshake response Sec-WebSocket-Accept value does not match the sent key value=' . $hsVal($hsAccept)); /* orchEnqueueAcceptMismatchLog: an accept value computed for a different key (or by a peer that never saw the key) was accepted with no trace (the sent key itself is never logged) */
    }
}
if (!preg_match('/^Upgrade:[ \t]*(.*)$/mi', $hsHead, $hsM)) {
    $hsFire('upgrade_missing', 'daemon enqueue handshake response lacks an Upgrade response header (rejected)'); /* orchEnqueueRespUpgradeLog: RFC 6455 requires "Upgrade: websocket" in the 101 response; its absence was accepted with no trace */
} elseif (!in_array('websocket', $hsTokens($hsM[1]), true)) {
    $hsFire('upgrade_invalid', 'daemon enqueue handshake response Upgrade value lacks the websocket token value=' . $hsVal($hsM[1])); /* orchEnqueueRespUpgradeLog: a 101 response naming another protocol in Upgrade was accepted as a WebSocket connection with no trace */
}
if (!preg_match('/^Connection:[ \t]*(.*)$/mi', $hsHead, $hsM)) {
    $hsFire('connection_missing', 'daemon enqueue handshake response lacks a Connection response header (rejected)'); /* orchEnqueueRespConnectionLog: RFC 6455 requires "Connection: Upgrade" in the 101 response; its absence was accepted with no trace */
} elseif (!in_array('upgrade', $hsTokens($hsM[1]), true)) {
    $hsFire('connection_invalid', 'daemon enqueue handshake response Connection value lacks the upgrade token value=' . $hsVal($hsM[1])); /* orchEnqueueRespConnectionLog: a 101 response whose Connection header lacks the upgrade token was accepted as a WebSocket connection with no trace */
}
if (preg_match('/^Sec-WebSocket-Extensions:[ \t]*(.*)$/mi', $hsHead, $hsM)) {
    $hsFire('extensions_unoffered', 'daemon enqueue handshake response carries an unoffered Sec-WebSocket-Extensions value=' . $hsVal($hsM[1])); /* orchEnqueueRespExtensionsLog: the orchestrator never offers an extension, so any extension named in the 101 response was never negotiated; it was accepted with no trace */
}
if (preg_match('/^Sec-WebSocket-Protocol:[ \t]*(.*)$/mi', $hsHead, $hsM)) {
    $hsFire('protocol_unoffered', 'daemon enqueue handshake response carries an unoffered Sec-WebSocket-Protocol value=' . $hsVal($hsM[1])); /* orchEnqueueRespProtocolLog: the orchestrator never offers a subprotocol, so any subprotocol named in the 101 response was never negotiated; it was accepted with no trace */
}
/* orchEnqueueStartLineLog (response side): the gate above checks only the HTTP version digits and the 101 status code at the start of the response; the remaining start-line elements are now also verified -- an HTTP/1.0 status line (RFC 6455 requires HTTP/1.1), a missing or arbitrary reason phrase, a separator after the code that does not parse as a status line, and a bare 101 status line whose header block never terminated each fail verification. Each violation is still traced (first occurrence per reason within this process), and any violation rejects the response together with the header checks above. */
$slLine = strstr($buf, "\r\n", true);
if ($slLine === false) $slLine = $buf;
if (preg_match('#^HTTP/1\.([01]) 101(?: (.*))?$#', $slLine, $slM)) {
    if ($slM[1] === '0') { $hsFire('status_version_http10', 'daemon enqueue handshake response has an HTTP/1.0 status line (rejected)'); } /* orchEnqueueStatusVersionLog: the gate accepts HTTP/1.0 and HTTP/1.1 alike, so a 101 answered over HTTP/1.0 was used as a WebSocket connection with no trace even though RFC 6455 requires HTTP/1.1 */
    $slReason = $slM[2] ?? null;
    if ($slReason === null || trim($slReason) === '') { $hsFire('status_reason_missing', 'daemon enqueue handshake response has no reason phrase in the status line (rejected)'); } /* orchEnqueueStatusReasonMissingLog: a 101 status line with no reason phrase (or only trailing whitespace) was accepted with no trace */
    elseif (trim($slReason) !== 'Switching Protocols') { $hsFire('status_reason_unexpected', 'daemon enqueue handshake response has an unexpected reason phrase value=' . $hsVal($slReason)); } /* orchEnqueueStatusReasonLog: a reason phrase other than "Switching Protocols" was accepted with no trace; the phrase is logged only when a short printable token, otherwise as a length */
} else {
    $hsFire('status_line_form', 'daemon enqueue handshake response status line does not parse as HTTP/1.x 101 plus an optional reason phrase line=' . $hsVal($slLine)); /* orchEnqueueStatusLineFormLog: the gate's word-boundary match also passes separators such as a tab or a dash directly after the 101 code; a start line that does not parse as a status line was accepted with no trace */
}
if (strpos($buf, "\r\n\r\n") === false) { $hsFire('head_unterminated', 'daemon enqueue handshake response is a 101 status line whose header block never terminated (rejected)'); } /* orchEnqueueHeadUnterminatedLog: when the header block never terminated, the gate still matched the status line and the status line bytes themselves flowed into the pending frame buffer; the round-198 incomplete-response trace only fires when the gate does not match, so this path had no trace */
if ($hsViol > 0) { logmsg('daemon enqueue handshake rejected: response verification failed violations=' . $hsViol); /* orchEnqueueHandshakeRejectLog: a 101 response failing any verification (accept, upgrade, connection, unoffered extension/protocol, status-line form) now fails the attempt before the enqueue frame is sent; the per-reason traces above remain first-occurrence, this line fires on every rejection */ fclose($s); return -1; }
$pending = substr($buf, strpos($buf, "\r\n\r\n") + 4);
$payload = json_encode(['type' => 'enqueue', 'prompt' => $prompt, 'priority' => $priority], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); // orchWsSafe
$GLOBALS['orchEnqueueFailStage'] = 'payload_encode'; /* orchEnqueueFailStageLog */
if ($payload === false) { logmsg('daemon enqueue payload encode failed'); /* orchEnqueuePayloadFailPointLog: a failed payload encode returned -1 with no trace at the failure point; only the stage name could reach the retry-exhaustion log, and only when every attempt failed */ fclose($s); return -1; }
$len = strlen($payload); $mask = random_bytes(4);
if ($len < 126) $head = chr(0x81). chr(0x80 | $len);
elseif ($len < 65536) $head = chr(0x81). chr(0x80 | 126). pack('n', $len);
else $head = chr(0x81). chr(0x80 | 127). pack('NN', 0, $len);
$masked = '';
for ($i = 0; $i < $len; $i++) $masked.= $payload[$i] ^ $mask[$i % 4];
$GLOBALS['orchEnqueueFailStage'] = 'frame_write'; /* orchEnqueueFailStageLog */
if (!$writeAll($head. $mask. $masked)) { logmsg('daemon enqueue frame write failed'); /* orchEnqueueWriteFailPointLog: a failed write of the enqueue frame returned -1 with no trace at the failure point; only the stage name could reach the retry-exhaustion log, and only when every attempt failed, so a transient write failure followed by a successful retry was completely invisible */ fclose($s); return -1; }
/* orchEnqueueFrameStartLog: the confirmation-wait loop below parses the daemon's frames itself, and the frames' start elements are now verified: a masked server frame (RFC 6455 forbids a server from masking), reserved bits (RSV1-3) set without any negotiated extension, reserved opcodes (3-7, 11-15), a close frame (opcode 8), a fragmented control frame (control frames must not be fragmented), a payload length encoded with more bytes than necessary, a continuation frame with no fragmented message in progress, and a new data frame arriving mid-fragment each fail verification. Each violation is still traced (first occurrence per reason within this process), and any violation rejects the frame: the attempt fails with -1. */
$frViol = 0; /* orchEnqueueFrameRejectLog: violation count for the frame currently being parsed in this attempt */
$frFire = function (string $frReason, string $frMsg) use (&$frViol): void {
    $frViol++;
    if (!isset($GLOBALS['orchEnqueueFrameSeen'][$frReason])) {
        $GLOBALS['orchEnqueueFrameSeen'][$frReason] = true;
        logmsg($frMsg);
    }
};
/* orchEnqueueEventContentLog: the confirmation-wait loop below reads each reassembled message only for the enqueued acknowledgement, and the content elements of what it accepts were never inventoried: the daemon's enqueued event carries exactly the two fields event and id (app/Daemon.php handleClientMessage), so any further field on an enqueued event was silently ignored; the id was the only element read, and every unusable id (missing, null, boolean, float, array, non-positive integer, malformed string) collapsed to the same -1 with no trace of which element failed; a message whose event type is outside the daemon's client-bound vocabulary (connected, worker.state, task.queued, task.started, task.done, task.failed, task.retry, rate_limit.updated, rate_limit.resumed, rate_limit.safe_stop, webui.reload -- broadcasts this wait legitimately discards) was read and discarded indistinguishably from those broadcasts; the response events cancelled and webui.reload.sent, which the daemon sends only to the client that issued that request and this connection never issues, were likewise discarded; a decoded object with no event field, an event field that is not a string, a valid JSON scalar (which decodes without error, so the decode-failure trace never fired), and an empty message frame (which the decode-failure trace deliberately excludes) each vanished with no trace at all. Each violation is still traced (first occurrence per reason within this process), and any violation now rejects the message: the attempt fails with -1 (an enqueued event with an unusable id already failed the attempt and still does). Event values are logged only when short printable tokens, otherwise as lengths; enqueued extra fields are logged by name only, never by value. */
$evViol = 0; /* orchEnqueueEventRejectLog: violation count for the message currently being read in this attempt */
$evFire = function (string $evReason, string $evMsg) use (&$evViol): void {
    $evViol++;
    if (!isset($GLOBALS['orchEnqueueEventSeen'][$evReason])) {
        $GLOBALS['orchEnqueueEventSeen'][$evReason] = true;
        logmsg($evMsg);
    }
};
$evVal = function (string $evV): string {
    $evV = trim($evV);
    return preg_match('/^[\x21-\x7E ]{0,64}$/', $evV) ? $evV : 'len=' . strlen($evV);
};
$evKnown = ['connected', 'worker.state', 'task.queued', 'task.started', 'task.done', 'task.failed', 'task.retry', 'rate_limit.updated', 'rate_limit.resumed', 'rate_limit.safe_stop', 'webui.reload']; /* orchEnqueueEventContentLog: the daemon's broadcast vocabulary for handshaken clients, from app/Daemon.php (hello, worker-state, task, rate-limit and reload broadcasts); these are legitimately discarded by this wait and stay untraced */
$data = $pending; $deadline = time() + 10; $result = null; $frag = ''; $fragActive = false; /* orchEnqueueFrameStartLog: $fragActive mirrors, for tracing only, whether $frag holds an unfinished message; the processing below still keys off $frag itself */
while (time() < $deadline) {
$c = fread($s, 65536);
if ($c === '' || $c === false) { if (feof($s)) break; continue;}
$data.= $c;
if (strlen($data) > 2097152) { logmsg('daemon enqueue wait receive buffer exceeded cap len=' . strlen($data)); /* orchEnqueueWaitOversizeLog: a wait ended by the 2MB receive cap was recorded as 'timeout' by the wait-end log; trace the oversize break at its failure point */ $GLOBALS['orchEnqueueWaitEnd'] = 'oversize'; /* orchEnqueueWaitEndReason */ break; } // orchWsSafe
while (strlen($data) >= 2) {
$b0 = ord($data[0]); $fin = ($b0 & 0x80) !== 0; $opcode = $b0 & 0x0f;
$b1 = ord($data[1]); $maskedFrame = ($b1 & 0x80) !== 0; $pl = $b1 & 0x7f; $off = 2; $lenMarker = $pl; /* orchEnqueueFrameNonminimalLengthLog: the original length marker is kept because $pl is overwritten with the resolved length below */
if ($pl === 126) { if (strlen($data) < 4) break; $pl = unpack('n', substr($data, 2, 2))[1]; $off = 4;}
elseif ($pl === 127) { if (strlen($data) < 10) break; $parts = unpack('N2', substr($data, 2, 8)); $GLOBALS['orchEnqueueFailStage'] = 'frame_too_large'; /* orchEnqueueFailStageLog */ if ($parts[1] !== 0) { logmsg('daemon enqueue frame length exceeds the 32-bit range'); /* orchEnqueueFrameSizeFailPointLog: a frame length that cannot be represented returned -1 with no trace at the failure point; only the stage name could reach the retry-exhaustion log, and only when every attempt failed */ fclose($s); return -1; } $pl = $parts[2]; $off = 10;}
$maskKey = '';
if ($maskedFrame) { if (strlen($data) < $off + 4) break; $maskKey = substr($data, $off, 4); $off += 4;}
$GLOBALS['orchEnqueueFailStage'] = 'frame_too_large'; /* orchEnqueueFailStageLog */
if ($pl > 1048576) { logmsg('daemon enqueue frame length above the 1MB cap len=' . $pl); /* orchEnqueueFrameSizeFailPointLog: a frame length above the wait loop's cap returned -1 with no trace at the failure point; only the stage name could reach the retry-exhaustion log, and only when every attempt failed */ fclose($s); return -1; }
if (strlen($data) < $off + $pl) break;
$frame = substr($data, $off, $pl); $data = substr($data, $off + $pl);
if ($maskedFrame) for ($i = 0; $i < $pl; $i++) $frame[$i] = $frame[$i] ^ $maskKey[$i % 4];
if ($maskedFrame) $frFire('frame_masked', 'daemon enqueue wait received a masked server frame (rejected) opcode=' . $opcode); /* orchEnqueueFrameMaskedLog: RFC 6455 forbids a server from masking its frames; the wait loop unmasked the frame and processed it as a normal frame with no trace */
$frRsv = $b0 & 0x70;
if ($frRsv !== 0) $frFire('frame_rsv_' . $frRsv, 'daemon enqueue wait received a server frame with reserved bits set (rejected) rsv=' . $frRsv . ' opcode=' . $opcode); /* orchEnqueueFrameRsvLog: RSV1-3 set without any negotiated extension were silently ignored by this inline parser (the daemon's own wsParse has traced them since round 206) */
if (($opcode >= 3 && $opcode <= 7) || $opcode >= 11) $frFire('frame_reserved_opcode_' . $opcode, 'daemon enqueue wait received a server frame with a reserved opcode (rejected) opcode=' . $opcode); /* orchEnqueueFrameReservedOpcodeLog: reserved opcodes 3-7 and 11-15 are neither control frames this loop skips nor continuations, so they fell through to the data path and were JSON-decoded like a text frame with no trace */
if ($opcode === 8) $frFire('frame_close', 'daemon enqueue wait received a server close frame (rejected)'); /* orchEnqueueFrameCloseLog: a close frame was never answered or honoured by the wait loop; its payload went to the JSON decoder like a message and the wait continued until the deadline or EOF with no trace */
if (($opcode === 9 || $opcode === 10) && !$fin) $frFire('frame_fragmented_control', 'daemon enqueue wait received a fragmented control frame (rejected) opcode=' . $opcode); /* orchEnqueueFrameFragmentedControlLog: RFC 6455 forbids fragmenting control frames; the wait loop dropped a fin=0 ping/pong with the same silence as a whole one */
if ($lenMarker === 126 && $pl < 126) $frFire('frame_len_nonminimal_126', 'daemon enqueue wait received a server frame whose payload length used the 126 marker (rejected) for len=' . $pl); /* orchEnqueueFrameNonminimalLengthLog: RFC 6455 requires the minimal number of length bytes; a 126 marker carrying a sub-126 length (or a 127 marker carrying a sub-65536 length) was accepted with no trace */
if ($lenMarker === 127 && $pl < 65536) $frFire('frame_len_nonminimal_127', 'daemon enqueue wait received a server frame whose payload length used the 127 marker (rejected) for len=' . $pl); /* orchEnqueueFrameNonminimalLengthLog */
if ($frViol > 0) { logmsg('daemon enqueue wait rejected a protocol-violating server frame opcode=' . $opcode); /* orchEnqueueFrameRejectLog: a server frame failing any framing verification (masking, RSV, reserved opcode, close, fragmented control, non-minimal length, orphan continuation, interleaved data) now fails the attempt instead of being processed or discarded; the per-reason traces above remain first-occurrence, this line fires on every rejection */ fclose($s); return -1; }
if ($opcode === 9 || $opcode === 10) continue;
if ($opcode === 0) { if (!$fragActive) $frFire('frame_orphan_continuation', 'daemon enqueue wait received a continuation frame with no fragmented message in progress (rejected)'); /* orchEnqueueFrameOrphanContinuationLog: a continuation frame arriving outside any fragmented message was silently accumulated (or, when final, decoded) as if it were the start of a message */ $frag.= $frame; if (!$fin) { $fragActive = true; continue; } $frame = $frag; $frag = ''; $fragActive = false; }
elseif (!$fin) { if ($fragActive) $frFire('frame_interleaved_data', 'daemon enqueue wait received a new non-final data frame while fragments were accumulated (rejected) opcode=' . $opcode); /* orchEnqueueFrameInterleavedDataLog: a new data frame arriving while a fragmented message was in progress silently overwrote the accumulated fragments; a final one was decoded as a complete message while the fragments stayed stranded in $frag for the next continuation */ $fragActive = true; $frag = $frame; continue; }
elseif ($fragActive) $frFire('frame_interleaved_data', 'daemon enqueue wait received a new data frame while fragments remained accumulated (rejected) opcode=' . $opcode); /* orchEnqueueFrameInterleavedDataLog */
if ($frViol > 0) { logmsg('daemon enqueue wait rejected a protocol-violating server frame opcode=' . $opcode); /* orchEnqueueFrameRejectLog: the orphan-continuation and interleaved-data traces fire during reassembly, after the frame-start check, so they are re-checked here before the payload is decoded */ fclose($s); return -1; }
$j = json_decode($frame, true);
if (!is_array($j) && $frame !== '' && json_last_error() !== JSON_ERROR_NONE) $GLOBALS['orchEnqueueDecodeFails'] = ($GLOBALS['orchEnqueueDecodeFails'] ?? 0) + 1; /* orchEnqueueDecodeCountLog: count frame decode failures so the retry wrapper can aggregate them across attempts */
if (!is_array($j) && $frame !== '' && json_last_error() !== JSON_ERROR_NONE) logmsg('daemon enqueue frame decode failed len=' . strlen($frame)); /* orchWsFrameDecodeLog: an undecodable daemon frame was silently ignored while waiting for the enqueued event */
if (!is_array($j)) {
if ($frame === '') $evFire('msg_empty_frame', 'daemon enqueue wait received an empty message frame (rejected)'); /* orchEnqueueEmptyFrameLog: an empty message frame fails JSON decoding, but the decode-failure trace above deliberately excludes empty frames, so an empty frame was the one undecodable input with no trace at all */
elseif (json_last_error() === JSON_ERROR_NONE) $evFire('msg_scalar_' . gettype($j), 'daemon enqueue wait received a valid JSON message that is not an object (rejected) type=' . gettype($j)); /* orchEnqueueScalarMessageLog: a JSON scalar (number, string, boolean, null) decodes without error, so neither the decode-failure trace nor the enqueued check fired and the message vanished with no trace */
} elseif (!array_key_exists('event', $j) || $j['event'] === null) {
$evFire('event_missing', 'daemon enqueue wait received a message with no event field (rejected) fields=' . count($j)); /* orchEnqueueEventMissingLog: a decoded object without an event field (or with a null one) matched nothing and was read and discarded with no trace */
} elseif (!is_string($j['event'])) {
$evFire('event_nonstring_' . gettype($j['event']), 'daemon enqueue wait received a message whose event field is not a string (rejected) type=' . gettype($j['event'])); /* orchEnqueueEventNonstringLog: an event field of a non-string type could never equal the enqueued acknowledgement and was discarded with no trace */
} elseif ($j['event'] === 'enqueued') {
$evExtra = array_values(array_diff(array_keys($j), ['event', 'id']));
if ($evExtra !== []) { $evFire('enqueued_extra_' . implode(',', $evExtra), 'daemon enqueue wait received an enqueued event carrying fields beyond event and id (rejected) fields=' . implode(',', $evExtra)); /* orchEnqueueExtraFieldsLog: the daemon's enqueued event carries exactly event and id; any further field was silently ignored, so a daemon change (or a peer that is not the daemon) adding fields was indistinguishable from the real acknowledgement. Field names only are logged, never values */ logmsg('daemon enqueue wait rejected an enqueued event carrying extra fields fields=' . implode(',', $evExtra)); /* orchEnqueueEventRejectLog: an enqueued event carrying fields beyond event and id now fails the attempt instead of being accepted as the acknowledgement */ fclose($s); return -1; }
$idv = $j['id'] ?? null; /* orchEncodeIdSafe: 1.9/array must not round to a real task */
$GLOBALS['orchEnqueueFailStage'] = 'enqueued_id'; /* orchEnqueueFailStageLog */
$result = (is_int($idv) && $idv > 0) ? $idv : ((is_string($idv) && preg_match('/^[1-9][0-9]{0,17}$/', $idv)) ? (int)$idv : -1);
if ($result === -1) { $evIdReason = !array_key_exists('id', $j) ? 'missing' : ($idv === null ? 'null' : (is_bool($idv) ? 'bool' : (is_float($idv) ? 'float' : (is_array($idv) ? 'array' : (is_int($idv) ? 'nonpositive' : 'string_form'))))); $evFire('enqueued_id_invalid_' . $evIdReason, 'daemon enqueue wait received an enqueued event whose id is unusable reason=' . $evIdReason); } /* orchEnqueueIdInvalidLog: every unusable id collapsed to the same -1 failure, so a missing id, a mistyped id (null/bool/float/array) and an out-of-range id (non-positive integer, malformed string) were indistinguishable beyond the retry-exhaustion stage name */
break 2;
} elseif ($j['event'] === 'cancelled' || $j['event'] === 'webui.reload.sent') {
$evFire('unsolicited_' . $j['event'], 'daemon enqueue wait received a response event this connection never requested (rejected) event=' . $j['event']); /* orchEnqueueUnsolicitedResponseLog: the daemon sends cancelled and webui.reload.sent only to the client that issued that request; this connection only ever sends enqueue, so receiving one means a response was routed to the wrong client, and it was read and discarded with no trace */
} elseif (!in_array($j['event'], $evKnown, true)) {
$evFire('event_unknown_' . $evVal($j['event']), 'daemon enqueue wait received a message with an unknown event type (rejected) event=' . $evVal($j['event'])); /* orchEnqueueUnknownEventLog: an event type outside the daemon's client-bound vocabulary was read and discarded with no trace; the value is logged only when a short printable token, otherwise as a length */
}
if ($evViol > 0) { logmsg('daemon enqueue wait rejected a message failing event-content verification'); /* orchEnqueueEventRejectLog: a message failing event-content verification (empty frame, JSON scalar, missing or non-string event field, unsolicited response event, unknown event type) now fails the attempt instead of being silently discarded; the per-reason traces above remain first-occurrence, this line fires on every rejection */ fclose($s); return -1; }
}
}
if ($result === null && ($GLOBALS['orchEnqueueWaitEnd'] ?? '') === '') $GLOBALS['orchEnqueueWaitEnd'] = feof($s) ? 'eof' : 'timeout'; /* orchEnqueueWaitEndReason: record why the wait ended so the retry wrapper's unconfirmed detail can name it; the receive-cap break has already recorded 'oversize'. The wait-end log line below is unchanged */
if ($result === null) logmsg('daemon enqueue wait ended without enqueued event: ' . (feof($s) ? 'eof' : 'timeout')); /* orchEnqueueWaitEndLog: a wait that ended with no confirmation was indistinguishable between the daemon closing the connection and the deadline expiring */
fclose($s);
return $result;
}


function daemon_enqueue(string $prompt, int $priority = 5): ?int {
$decodeFailsBefore = $GLOBALS['orchEnqueueDecodeFails'] ?? 0; /* orchEnqueueRetryDecodeCountLog: snapshot the counter so the exhaustion log below can aggregate the frame decode failures that occurred across these attempts */
$attemptStages = []; /* orchEnqueueAttemptStagesLog: the fail-stage global is overwritten by every attempt, so when the attempts failed at different stages only the last one reached the exhaustion log; the wrapper now keeps each failed attempt's stage so the breakdown across attempts survives */
for ($i = 0; $i < 6; $i++) {
$r = daemon_enqueue_once($prompt, $priority);
if ($r === null) { $GLOBALS['orchEnqueueOutcome'] = 'unconfirmed'; $GLOBALS['orchEnqueueAttempts'] = $i + 1; /* orchEnqueueOutcomeRecord: record which of the two null outcomes this was (an unconfirmed attempt, returned at once) and on which attempt, so the callers can name the cause in their own log context; the wrapper's return value is unchanged */ logmsg('daemon enqueue unconfirmed: connected but no enqueued event received'); /* orchEnqueueNoConfirmLog: an attempt that connected but never confirmed returned null at once, indistinguishable at the caller from retry exhaustion */ logmsg('daemon enqueue unconfirmed detail attempt=' . ($i + 1) . ' wait_end=' . ((($GLOBALS['orchEnqueueWaitEnd'] ?? '') !== '') ? $GLOBALS['orchEnqueueWaitEnd'] : 'unknown') . ' prior_stages=' . ($attemptStages ? implode(',', $attemptStages) : 'none') . ' decode_fails=' . (($GLOBALS['orchEnqueueDecodeFails'] ?? 0) - $decodeFailsBefore)); /* orchEnqueueUnconfirmedDetailLog: the unconfirmed line above named neither the attempt it happened on, nor why the wait ended (the wait-end reason was logged inside the attempt but never carried into the wrapper's own record), nor the failed attempts that preceded it (their stages vanished with them), nor the frame decode failures the attempts accumulated (only the exhaustion log aggregated those) */ return null; }
if ($r !== -1) { if ($i > 0) logmsg('daemon enqueue succeeded after ' . ($i + 1) . ' attempts failed_stages=' . implode(',', $attemptStages) . ' decode_fails=' . (($GLOBALS['orchEnqueueDecodeFails'] ?? 0) - $decodeFailsBefore)); /* orchEnqueueRetrySuccessLog: a success after failed attempts returned the task id with no trace of the failures that preceded it; for the stages whose failure points log nothing themselves (the write, encode and frame-size stages) a transient failure followed by a successful retry was completely invisible, and the number of attempts a chat task needed was never recorded */ $GLOBALS['orchEnqueueOutcome'] = 'ok'; $GLOBALS['orchEnqueueAttempts'] = $i + 1; /* orchEnqueueOutcomeRecord */ return $r; }
$attemptStages[] = $GLOBALS['orchEnqueueFailStage'] ?? 'unknown'; /* orchEnqueueAttemptStagesLog */
sleep(3);
}
$GLOBALS['orchEnqueueOutcome'] = 'exhausted'; $GLOBALS['orchEnqueueAttempts'] = 6; /* orchEnqueueOutcomeRecord: record which of the two null outcomes this was (all six attempts failed) so the callers can name the cause in their own log context; the wrapper's return value is unchanged */
logmsg('daemon enqueue failed after 6 attempts decode_fails=' . (($GLOBALS['orchEnqueueDecodeFails'] ?? 0) - $decodeFailsBefore) . ' last_stage=' . ($GLOBALS['orchEnqueueFailStage'] ?? 'unknown')); /* orchEnqueueRetryDecodeCountLog: when every attempt failed the caller only saw null; how many frame decode failures were involved and which stage failed last were invisible */
logmsg('daemon enqueue attempt stages: ' . implode(',', $attemptStages)); /* orchEnqueueAttemptStagesLog: the exhaustion line above reports only the last attempt's stage; when the six attempts failed at different stages (a refused connection, then an oversized frame, then a rejected handshake) the earlier stages were overwritten in the stage global and lost */
return null;
}

// Wait until all tasks finish. Returns [id => row] or throws on failure/timeout.
// Per MAGI error rule: on error, abort the debate instead of forcing a summary.
function wait_tasks(array $ids, int $timeoutSec = 1500): array {
$waitStart = time(); /* orchWaitOutcomeRecord: the wait's outcome (ok / failed / cancelled / timeout / empty / query_error), its elapsed seconds and the tasks still pending at an abnormal end are recorded in $GLOBALS so the call sites can name them in their own log context; the return values and exceptions are unchanged */
$missingSeen = []; /* orchWaitMissingTaskLog: a task id with no row in the queue table reads as 'missing' on every poll and pends like a queued task, so a mistyped or never-enqueued id waited out the whole deadline with no trace; the first sighting per id within one wait is now logged */
$deadline = time() + $timeoutSec;
while (true) {
$q = qdb();
$ids = array_values(array_filter(array_map(fn($v) => inum_strict($v, -1), $ids), fn($v) => $v > 0)); /* orchWaitIdsStrict: '1.9' must not wait on task 1 */
if ($ids === []) { $GLOBALS['orchWaitOutcome'] = 'empty'; $GLOBALS['orchWaitElapsed'] = time() - $waitStart; $GLOBALS['orchWaitPending'] = []; /* orchWaitOutcomeRecord */ logmsg('wait_tasks: no valid task ids in the input; returning an empty result'); /* orchWaitEmptyIdsLog: when every input id was invalid the wait returned an empty array at once and the callers read empty answers out of it with no trace that no task was ever waited on */ return []; }
$in = implode(',', $ids);
$rows = [];
try {
foreach ($q->query("SELECT id,status,result,error,worker,started_at,finished_at FROM tasks WHERE id IN ($in)") as $r) { $rid=inum_strict($r['id'],-1); if($rid>0) $rows[$rid] = $r; } /* orchTaskRowIdStrict */
} catch (Throwable $qe) { $GLOBALS['orchWaitOutcome'] = 'query_error'; $GLOBALS['orchWaitElapsed'] = time() - $waitStart; $GLOBALS['orchWaitPending'] = $ids; /* orchWaitOutcomeRecord */ logmsg('wait_tasks poll query failed after ' . (time() - $waitStart) . 's ids=' . implode(',', $ids) . ' class=' . get_class($qe)); /* orchWaitQueryFailLog: a failed poll (locked or corrupt queue database) propagated as a bare database exception, indistinguishable in the chat log from a task failure and with no record of how long the wait had already run; the same exception is rethrown unchanged */ throw $qe; }
$pending = 0;
$pendingDesc = []; /* orchWaitTimeoutBreakdownLog: id:status pairs for every task not done at this poll, so an abnormal end can name exactly what never finished */
foreach ($ids as $id) {
$st = $rows[$id]['status']?? 'missing';
if ($st === 'missing' && !isset($missingSeen[$id])) { $missingSeen[$id] = true; logmsg("wait_tasks task $id is not in the queue table (missing); treating it as pending"); /* orchWaitMissingTaskLog */ }
if ($st!== 'done') { $pending++; $pendingDesc[] = $id. ':'. $st; }
}
foreach ($ids as $id) {
$st = $rows[$id]['status']?? 'missing';
if ($st === 'failed' || $st === 'cancelled') {
$GLOBALS['orchWaitOutcome'] = $st; $GLOBALS['orchWaitElapsed'] = time() - $waitStart; $GLOBALS['orchWaitPending'] = $pendingDesc; /* orchWaitOutcomeRecord */
$others = array_values(array_filter($pendingDesc, fn($d) => !str_starts_with($d, $id. ':'))); if ($others) logmsg("wait_tasks aborting on task $id $st; other tasks still pending: ". implode(',', $others)); /* orchWaitFailPendingLog: the abort discarded the state of every other task in the round (some still running, some never started), so after a failure nobody could tell how far the remaining viewpoints had got; the exception itself is unchanged */
throw new RuntimeException("task $id $st: ". mb_substr(sstr(/* orchStringStrict */ $rows[$id]['error']?? ''), 0, 200));
}
}
if ($pending === 0) { $GLOBALS['orchWaitOutcome'] = 'ok'; $GLOBALS['orchWaitElapsed'] = time() - $waitStart; $GLOBALS['orchWaitPending'] = []; /* orchWaitOutcomeRecord */ return $rows; }
if (time() > $deadline) { $GLOBALS['orchWaitOutcome'] = 'timeout'; $GLOBALS['orchWaitElapsed'] = time() - $waitStart; $GLOBALS['orchWaitPending'] = $pendingDesc; /* orchWaitOutcomeRecord */ logmsg('wait_tasks timeout after '. (time() - $waitStart). 's pending: '. implode(',', $pendingDesc)); /* orchWaitTimeoutBreakdownLog: the timeout exception named neither the tasks that never finished nor their last states (queued, running or missing are indistinguishable in '回答がタイムアウトしました'), nor how long the wait ran; the exception message is unchanged */ throw new RuntimeException('回答がタイムアウトしました'); }
sleep(2);
}
}

function update_chat(int $chatId, array $fields): void {
$sets = []; $vals = [];
foreach ($fields as $k => $v) { $sets[] = "$k=?"; $vals[] = $v;}
$vals[] = $chatId;
for ($i = 0; ; $i++) {
try { wdb()->prepare('UPDATE chat SET '. implode(',', $sets). ' WHERE id=?')->execute($vals); return; }
catch (PDOException $e) { if ($i >= 10 || strpos($e->getMessage(), 'locked') === false) throw $e; logmsg('update_chat locked retry attempt=' . ($i + 1) . ' chat=' . $chatId); /* orchUpdateChatLockedRetryLog: locked retries repeated silently up to 10 times over ~20s while the chat state update stalled */ sleep(2); }
}
}


// --- Image artifact collection (Mori 2026-12-13) ---
// Workers save pictures under /workspace (host worker{i}/workspace) or
// /workspace/output (host worker{i}/output) and may mention sandbox: links,
// which the WebUI cannot display. After a chat finishes, copy image files
// referenced in the answer (plus image files created during the tasks) into
// webui-data/images and register them in chat.images so the WebUI shows them
// with the click copy/download menu. www-data needs traverse-only ACL on
// worker{i} dirs (setfacl -m u:www-data:--x); codex-home stays 700.
function collect_chat_images(array $taskRows, array $texts): array {
global $DATA_DIR;
$imageDir = MAGI_IMAGES_DIR;
/* orchCollectDirSafe: planted symlink/mkdir failure must not redirect collected images; worker names are workerN only */
if (is_link($imageDir) || (!is_dir($imageDir) && !@mkdir($imageDir, 0770, true) && !is_dir($imageDir))) return [];
$workers = [];
foreach ($taskRows as $r) if (is_string($r['worker'] ?? null) && preg_match('/^worker[0-9]+$/', $r['worker'])) $workers[$r['worker']] = true;
$workers = array_keys($workers);
$candidates = []; // host path => display name
$mentioned = false;
$addCandidate = function (string $hostPath, string $name) use (&$candidates): void {
if (count($candidates) >= 64) return; /* orchCollectBounded */
if (!preg_match('#^' . preg_quote(MAGI_WORKERS_DIR, '#') . '/worker[0-9]+/(workspace|output)/#', $hostPath)) return;
$real = realpath($hostPath);
if ($real === false || !is_file($real)) return;
if (!preg_match('#^' . preg_quote(MAGI_WORKERS_DIR, '#') . '/worker[0-9]+/(workspace|output)/#', $real)) return;
$candidates[$real] = $name;
};
// 1) Paths mentioned in the answer text.
foreach ($texts as $text) {
if (!preg_match_all('#(?:sandbox:)?(/workspace/[^\s\)\]"\'<>]+\.(?:png|jpe?g|webp|gif))#i', sstr($text) /* orchStringStrict */, $mm)) continue;
foreach ($mm[1] as $wp) {
$wp = urldecode($wp);
if (strpos(basename($wp), 'reference-') === 0) continue;
$mentioned = true;
foreach ($workers as $w) {
if (strpos($wp, '/workspace/output/') === 0) $host = MAGI_WORKERS_DIR. "/$w/output/". substr($wp, strlen('/workspace/output/'));
else $host = MAGI_WORKERS_DIR. "/$w/workspace/". substr($wp, strlen('/workspace/'));
$addCandidate($host, basename($wp));
}
}
}
// 2) Image files created while the tasks ran (worker may not mention a path).
// Only as a fallback: when a path was mentioned, the created-during scan
// would also pick up images from parallel chats on the same worker.
if (!$candidates && !$mentioned) foreach ($taskRows as $r) {
$w = is_string($r['worker'] ?? null) ? $r['worker'] : ''; /* orchCollectDirSafe */
if (!preg_match('/^worker[0-9]+$/', $w)) continue;
$from = strtotime(sstr(/* orchStringStrict */ $r['started_at']?? ''));
$to = strtotime(sstr(/* orchStringStrict */ $r['finished_at']?? ''));
if ($from === false || $to === false || $to < $from) continue; /*orchCollectWindowSafe: invalid window must not collect every old image*/
/* orchCollectBounded: stream worker dirs with a scan cap; glob loaded every entry into memory */
$scanned = 0;
foreach ([MAGI_WORKERS_DIR. "/$w/workspace", MAGI_WORKERS_DIR. "/$w/output"] as $base) {
$dh = is_link($base) ? false : @opendir($base); if ($dh === false) continue;
while (($en = readdir($dh)) !== false) {
if ($en === '.' || $en === '..') continue;
if (++$scanned > 5000) break;
$paths = [$base. '/'. $en];
if (!is_link($base. '/'. $en) && is_dir($base. '/'. $en)) {
$dh2 = @opendir($base. '/'. $en);
if ($dh2 !== false) { while (($en2 = readdir($dh2)) !== false) {
if ($en2 === '.' || $en2 === '..') continue;
if (++$scanned > 5000) break;
$paths[] = $base. '/'. $en. '/'. $en2; } closedir($dh2); } }
foreach ($paths as $f) {
if (is_link($f) || !is_file($f) || !preg_match('/\.(png|jpe?g|webp|gif)$/i', $f)) continue;
if (strpos(basename($f), 'reference-') === 0) continue;
$mt = filemtime($f);
if ($mt !== false && $mt >= $from - 5 && $mt <= $to + 5) $addCandidate($f, basename($f));
}
if ($scanned > 5000) break;
}
closedir($dh);
if ($scanned > 5000) break;
}
}
$images = []; $seen = [];
foreach ($candidates as $host => $name) {
if (count($images) >= 8) break;
$size = filesize($host);
if ($size === false || $size <= 0 || $size > 30 * 1024 * 1024) continue;
$mime = sstr(@mime_content_type($host)) /* orchStringStrict */;
$ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'][$mime] ?? null;
if ($ext === null) continue;
$sha = hash_file('sha256', $host);
if ($sha === false || isset($seen[$sha])) continue;
$seen[$sha] = true;
$id = bin2hex(random_bytes(16)). '.'. $ext;
if (!@copy($host, $imageDir. '/'. $id) || @hash_file('sha256', $imageDir. '/'. $id) !== $sha) { @unlink($imageDir. '/'. $id); continue; } /* orchCopyVerify: partial copy must not be registered */
@chmod($imageDir. '/'. $id, 0644);
$disp = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?? '_'; /* orchPregNullStrict */
if (!preg_match('/\.(png|jpe?g|webp|gif)$/i', $disp)) $disp.= '.'. $ext;
$images[] = ['id' => $id, 'name' => $disp];
logmsg("collected image $name -> $id ($size bytes)");
}
return $images;
}


// --- Prompt completion + composition-hash reference (Mori 2026-12-13, MAGI consult tasks 340-345) ---
// Keystore: webui-data/image-refs.json keyed by composition hash
// sha256(normalized user message + '|' + ratio); touch and px size excluded so
// the same composition is shared across touches. Each entry carries metadata
// (name/prompt/ratio/touch/size/chat/state) and may be extended via meta.
function comp_key(string $message, string $ratio): string {
$norm = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $message) ?? $message)); // orchUtf8PregSafe
return hash('sha256', $norm. '|'. $ratio);
}
function refs_path(): string { global $DATA_DIR; return $DATA_DIR. '/image-refs.json'; }
function refs_load(): array { $p = refs_path(); $j = orch_json_file($p, 8388608); if (is_array($j)) { $GLOBALS['orchRefsLoadFailed'] = false; /* orchRefsSaveSuppress: a successful load clears the save-suppression flag */ return $j; } if (file_exists($p) || is_link($p)) { $GLOBALS['orchRefsLoadFailed'] = true; /* orchRefsSaveSuppress: an existing registry that cannot be loaded suppresses any later save in this process, so a save built on the empty fallback can never overwrite entries the load could not see */ logmsg('refs load failed: existing image-refs.json unreadable or invalid; treating as empty'); } else { $GLOBALS['orchRefsLoadFailed'] = false; /* orchRefsSaveSuppress: no registry file is a legitimate empty registry, not a load failure */ } /* orchRefsLoadFailLog: a failed load was indistinguishable from an empty registry, and a later save could silently drop existing references */ return []; } /* orchBoundedJson */
function refs_save(array $refs): bool {
if (!empty($GLOBALS['orchRefsLoadFailed'])) { logmsg('refs save suppressed: the registry load failed earlier in this process, so the in-memory set may be incomplete'); /* orchRefsSaveSuppressLog: a save following a failed load of an existing registry is now refused outright; before, the save could proceed whenever its own re-read of the file happened to succeed, silently dropping every entry the failed load had not seen */ return false; }
$existing = refs_path();
if (is_link($existing)) return false; /* orchRefsLinkSafe: never read/replace through a planted refs symlink */
if (is_file($existing)) { $raw0 = @file_get_contents($existing, false, null, 0, 8388609); /* orchBoundedJson */
if ($raw0 === false || strlen($raw0) > 8388608) return false;
$raw = trim($raw0);
if ($raw !== '') { json_decode($raw, true); if (json_last_error() !== JSON_ERROR_NONE) { logmsg('refs save blocked: existing image-refs.json is not valid JSON'); /* orchRefsSaveCorruptLog: a save refused over a corrupt existing registry was indistinguishable from other save failures */ return false; } } }
$json = json_encode($refs, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
if ($json === false) return false;
$path = refs_path(); $tmp = @tempnam(dirname($path), '.tmp-');
if ($tmp === false || dirname($tmp) !== dirname($path)) { if ($tmp !== false) @unlink($tmp); return false; } /* orchBoundedJson */
if (@file_put_contents($tmp, $json) !== strlen($json)) { @unlink($tmp); return false; }
$perm0 = is_file($path) ? @fileperms($path) : false;
@chmod($tmp, $perm0 === false ? 0644 : ($perm0 & 0777));
if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
return true;
}
function refs_lock() { global $DATA_DIR; $h = orch_lock_open($DATA_DIR. '/image-refs.lock'); /* auxLockLinkSafe */ /* orchSettingsLockSafe: unlocked refs read-modify-write races */
if (!$h || !flock($h, LOCK_EX)) { if ($h) fclose($h); return false; } return $h; }
function ref_lookup(string $key): ?array {
$refs = refs_load(); $e = $refs[$key] ?? null;
if (!is_array($e) || empty($e['image_file']) || !is_string($e['image_file'])) return null;
global $DATA_DIR;
// Only generated images / saved assets may be distributed as references;
// reject traversal and symlinks escaping those directories.
if (!preg_match('#^(images|assets)/[A-Za-z0-9._-]+$#', $e['image_file'])) return null;
$seg = explode('/', $e['image_file'])[0];
$segBase = $seg === 'images' ? MAGI_IMAGES_DIR : MAGI_ASSETS_DIR;
$base = realpath($segBase);
$path = realpath($segBase. '/'. substr($e['image_file'], strlen($seg) + 1));
if ($base === false || $path === false || !is_file($path)) return null;
if (strpos($path, $base. '/') !== 0) return null;
return [$e, $path];
}
function ref_register(string $key, array $entry): void {
$lock = refs_lock(); if ($lock === false) { logmsg('ref register lock failed key='. substr($key, 0, 12)); return; } /* orchRefRegisterSaveLog: a failed reference registration was silent */
$refs = refs_load();
if (isset($refs[$key]) && ref_lookup($key) !== null) return; // same reference, no chaining; stale entries are replaced
$refs[$key] = $entry;
if (!refs_save($refs)) logmsg('ref register save failed key='. substr($key, 0, 12)); /* orchRefRegisterSaveLog: refs_save reports failure by return value; ignoring it made a failed registration indistinguishable from a stored one */
}
function ref_distribute(string $srcPath, string $key): ?string {
$ext = strtolower(pathinfo($srcPath, PATHINFO_EXTENSION));
if (!in_array($ext, ['png','jpg','jpeg','webp','gif'], true)) $ext = 'png';
$name = 'reference-'. substr($key, 0, 12). '.'. $ext;
$ok = false; $ng = 0; $ngDir = 0;
for ($i = 1; $i <= 9; $i++) {
$wsDir = MAGI_WORKERS_DIR. "/worker$i/workspace";
if (is_link($wsDir) || !is_dir($wsDir)) { $ngDir++; continue; } /* orchRefDistributeDirSafe: a symlinked workspace dir must not redirect reference copies outside */
$dst = $wsDir. "/". $name;
if (is_link($dst)) @unlink($dst); // never copy through a planted symlink
/* orchCopyVerify: truncated reference distribution must not look successful */
if (@copy($srcPath, $dst) && @filesize($dst) === @filesize($srcPath) && @hash_file('sha256', $dst) === @hash_file('sha256', $srcPath)) { @chmod($dst, 0644); $ok = true; } else { @unlink($dst); $ng++; }
}
if ($ng > 0) logmsg('ref distribute partial failure count='. $ng. ' key='. substr($key, 0, 12)); /* orchRefDistributePartialLog: a worker that missed the reference image silently generated without face consistency */
if ($ngDir > 0) logmsg('ref distribute workspace dir missing count='. $ngDir. ' key='. substr($key, 0, 12)); /* orchRefDistributeDirSkipLog: a missing or symlinked worker workspace was skipped silently, so the worker never received the reference */
return $ok ? '/workspace/'. $name : null;
}
// Character face / reference-asset linkage (round2 2026-12-13): distribute the
// cast character's reference image (chosen asset first, else preset face) to
// every worker so generation can keep the same face. Name keeps the
// 'reference-' prefix so image collection never picks it up as a result.
function distribute_named(string $srcPath, string $name): ?string {
$ok = false; $ng = 0; $ngDir = 0;
for ($i = 1; $i <= 9; $i++) {
$wsDir = MAGI_WORKERS_DIR. "/worker$i/workspace";
if (is_link($wsDir) || !is_dir($wsDir)) { $ngDir++; continue; } /* orchRefDistributeDirSafe: a symlinked workspace dir must not redirect reference copies outside */
$dst = $wsDir. "/". $name;
if (is_link($dst)) @unlink($dst); // never copy through a planted symlink
/* orchCopyVerify: truncated reference distribution must not look successful */
if (@copy($srcPath, $dst) && @filesize($dst) === @filesize($srcPath) && @hash_file('sha256', $dst) === @hash_file('sha256', $srcPath)) { @chmod($dst, 0644); $ok = true; } else { @unlink($dst); $ng++; }
}
if ($ng > 0) logmsg('named distribute partial failure count='. $ng. ' name='. $name); /* orchRefDistributePartialLog: a worker that missed the named reference image silently generated without it */
if ($ngDir > 0) logmsg('named distribute workspace dir missing count='. $ngDir. ' name='. $name); /* orchRefDistributeDirSkipLog: a missing or symlinked worker workspace was skipped silently, so the worker never received the named reference */
return $ok ? '/workspace/'. $name : null;
}
function character_ref_rule(array $ch): string {
global $DATA_DIR;
$id = preg_replace('/[^A-Za-z0-9_-]/', '', sstr(/* orchStringStrict */ $ch['id'] ?? '')) ?? ''; /* orchPregNullStrict */
if ($id === '') return '';
$src = null; $kind = '';
$hash = preg_replace('/[^a-f0-9]/', '', strtolower(sstr(/* orchStringStrict */ $ch['reference_asset'] ?? ''))) ?? ''; /* orchPregNullStrict */
if (strlen($hash) === 64) {
$assetsBase = realpath(MAGI_ASSETS_DIR);
foreach (['png','jpg','jpeg','webp','gif'] as $ext) {
$f = $DATA_DIR. '/assets/'. $hash. '.'. $ext; $real = realpath($f);
if ($assetsBase !== false && $real !== false && is_file($real) && dirname($real) === $assetsBase) { $src = $real; $kind = '参考画像アセット'; break; } }
}
if ($src === null) {
$face = basename(sstr(/* orchStringStrict */ $ch['face'] ?? ''));
if (preg_match('/^[A-Za-z0-9_-]+\.png$/', $face)) {
$p = MAGI_WWW_DIR. '/faces/'. $face;
if (is_file($p)) { $src = $p; $kind = '顔画像'; }
}
}
if ($src === null) return '';
$mime = sstr(@mime_content_type($src)) /* orchStringStrict */;
$ext = ['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp','image/gif'=>'gif'][$mime] ?? null;
if ($ext === null) return '';
// Content-addressed name: parallel chats / a changed reference asset must
// not overwrite the file another worker is about to read.
$digest = substr(sstr(@hash_file('sha256', $src)) /* orchStringStrict */, 0, 12);
$path = distribute_named($src, 'reference-char-'. $id. '-'. $digest. '.'. $ext);
if (!$path) return '';
return 'キャラクター「'. mb_substr(sstr(/* orchStringStrict */ $ch['name'] ?? ''), 0, 40). '」の'. $kind. ' '. $path
. ' をimagegenの参考画像入力として使い、同じ顔立ち・髪型・服装の特徴を維持すること。参考画像の背景・構図・ポーズは継承せず、今回の指示とタッチに従うこと。';
}

// Remove sandbox:/workspace links from the answer once images are displayed.
function clean_image_links(string $answer): string {
$answer = preg_replace('/!\[[^\]]*\]\(\s*(?:sandbox:)?\/workspace\/[^)]+\)/u', '', $answer) ?? $answer; // orchUtf8PregSafe
$answer = preg_replace('/\[[^\]]*\]\(\s*(?:sandbox:)?\/workspace\/[^)]+\)/u', '', $answer) ?? $answer; // orchUtf8PregSafe
$answer = preg_replace('#sandbox:/workspace/[^\s\)\]]+#u', '', $answer) ?? $answer; // orchUtf8PregSafe
$answer = preg_replace('#/workspace/[^\s\)\]]+\.(?:png|jpe?g|webp|gif)#iu', '', $answer) ?? $answer; // orchUtf8PregSafe
$answer = preg_replace("/\n{3,}/", "\n\n", $answer) ?? $answer; /* orchPregNullStrict */
return trim($answer);
}

$VIEWPOINTS = [
'チャット' => '質問に直接、結論先行で簡潔に回答する。全体の利益の最大化、誰も損をしない形を意識する。',
'推進' => 'メリット・可能性・前に進める価値を最大化する。譲れない条件: 機会損失を避けること。',
'慎重・リスク' => '失敗・損失・安全・炎上を回避する。譲れない条件: 取り返しのつかない失敗を避けること。',
'利用者・現場' => '使う人と現場の負担・体験を最優先する。譲れない条件: 現場が回らない案は不可。',
'コスト・実行可能性' => '費用・時間・実装の容易さを最優先する。譲れない条件: 実行できない案は不可。',
'長期・倫理' => '長期の利益・信頼・倫理を最優先し、誰も損をしない形を探す。譲れない条件: 信頼を損なう案は不可。',
];

function image_touches(): array { return [
'photo' => ['写真', 'Photorealistic photography, realistic lighting, lifelike textures, natural color reproduction'],
'pencil' => ['鉛筆スケッチ', 'Graphite pencil sketch, monochrome, visible pencil strokes, delicate cross-hatching, textured paper'],
'manga' => ['白黒マンガ', 'Japanese black-and-white manga, expressive ink outlines, screentone shading, solid blacks, no text or panels'],
'anime' => ['アニメ塗り', 'Japanese 2D anime illustration, clean outlines, flat colors, hard-edged cel shading'],
'picturebook' => ['絵本風（色鉛筆）', "Children's picture book illustration, colored pencil strokes, soft rounded shapes, gentle hand-drawn textures"],
'watercolor' => ['水彩画', 'Transparent watercolor painting, translucent washes, soft bleeding edges, visible paper grain'],
'oil' => ['油彩画', 'Traditional oil painting, thick impasto, expressive brushstrokes, rich opaque colors, canvas texture'],
'pastel' => ['パステル調（淡色）', 'Soft pastel color palette, light muted tones, airy colors, gentle contrast, soft gradients'],
'flat' => ['フラットイラスト', 'Flat vector illustration, simplified geometric shapes, solid color fills, no gradients, no texture'],
'pixel' => ['ドット絵', 'Retro pixel art, visible pixel grid, limited color palette, crisp pixel edges, no anti-aliasing'],
'clay3d' => ['3Dクレイ風', 'Stylized 3D clay render, matte modeling clay, rounded forms, subtle handmade textures, soft lighting']]; }
function chat_settings($pid = null): array {
if ($pid === null) $pid = $GLOBALS['CHAT_PROJECT_ID'] ?? 0;
global $DATA_DIR;
$d = ['chat_viewpoints' => 1, 'chat_rounds' => 1, 'chat_cap' => 4000, 'image_template' => null, 'image_touch' => null, 'movie_duration_sec' => 30, 'movie_subtitles' => true, 'movie_subtitle_font' => '', 'character' => null, 'story_characters' => null, 'bgm' => null, 'story' => null, 'voice' => null, 'movie_edit' => null];
$j = orch_json_file($DATA_DIR. '/settings.json', 8388608); /* orchBoundedJson */
// Project-following settings overlay (MAGI classification 2026-12-13):
// definitions stay common; production conditions come from the chat's project.
if (is_array($j) && is_array($j['project_settings'] ?? null)) {
$pidStrict = inum_strict($pid, 0); $entry = $pidStrict > 0 ? ($j['project_settings'][(string)$pidStrict] ?? null) : null; /* orchPidStrict: tampered pid must not overlay another project */
if (is_array($entry)) foreach (['chat_viewpoints','chat_rounds','chat_cap','image_template_id','image_touch_id','movie_duration_sec','movie_subtitles','movie_subtitle_font','character_id','bgm_id','story','voice','movie_edit'] as $k)
if (array_key_exists($k, $entry)) $j[$k] = $entry[$k];
}
if (is_array($j)) foreach (['chat_viewpoints','chat_rounds','chat_cap'] as $k) { $iv = inum_strict($j[$k] ?? null, PHP_INT_MIN); if ($iv !== PHP_INT_MIN) $d[$k] = $iv; }
if (is_array($j) && is_array($j['image_templates'] ?? null)) {
foreach ($j['image_templates'] as $t) {
if (is_array($t) && ($t['id'] ?? '') === ($j['image_template_id'] ?? '')) {
$ratio = sstr($t['ratio'] ?? '');
$d['image_template'] = ['name' => mb_substr(sstr($t['name'] ?? ''), 0, 40),
'ratio' => preg_match('/^([0-9]{1,2}):([0-9]{1,2})$/', $ratio, $rm) && (int)$rm[1] > 0 && (int)$rm[2] > 0 ? $ratio : '',
'width' => max(0, min(4096, inum_strict($t['width'] ?? null, 0))),
'height' => max(0, min(4096, inum_strict($t['height'] ?? null, 0)))];
break; } } }
$tid = is_array($j) ? sstr($j['image_touch_id'] ?? '') : '';
if ($tid !== '' && is_array($j) && is_array($j['image_touches'] ?? null)) {
foreach ($j['image_touches'] as $t) {
if (is_array($t) && ($t['id'] ?? '') === $tid && trim(sstr($t['prompt'] ?? '')) !== '') {
$d['image_touch'] = ['name' => mb_substr(sstr($t['name'] ?? ''), 0, 40), 'prompt' => mb_substr(sstr($t['prompt']), 0, 500)];
break; } } }
if ($tid !== '' && $d['image_touch'] === null && !(is_array($j) && isset($j['image_touches'])) && isset(image_touches()[$tid])) $d['image_touch'] = ['name' => image_touches()[$tid][0], 'prompt' => image_touches()[$tid][1]];
if (is_array($j)) { $iv = inum_strict($j['movie_duration_sec'] ?? null, PHP_INT_MIN); if ($iv !== PHP_INT_MIN) $d['movie_duration_sec'] = max(1, min(3600, $iv)); }
if (is_array($j) && isset($j['movie_subtitles'])) $d['movie_subtitles'] = boolval_strict($j['movie_subtitles'], true);
if (is_array($j) && in_array($j['movie_subtitle_font'] ?? null, ['', 'notosansjp', 'notoserifjp', 'notosansmono', 'notosans', 'notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'], true)) $d['movie_subtitle_font'] = $j['movie_subtitle_font'];
$bid = is_array($j) ? sstr($j['bgm_id'] ?? '') : '';
if ($bid !== '' && is_array($j) && !is_array($j['bgm_presets'] ?? null)) {
$bgmDefaults = ['auto'=>['おまかせ','映像の内容と感情に自然に合うBGMを積極的に選定する。歌声のないインストゥルメンタル。'],'none'=>['BGMなし','背景音楽を一切使用しない。セリフ・環境音・効果音のみ。'],'daily'=>['日常','ジャンル:アコースティックポップ、ムード:穏やかで親しみやすい、テンポ:約100BPM、楽器:アコースティックギターとピアノ。歌声なし。'],'healing'=>['癒やし','ジャンル:アンビエント、ムード:安らぎと温かさ、テンポ:約65BPM、楽器:柔らかいピアノとシンセパッド。歌声なし。'],'happy'=>['楽しい','ジャンル:ポップ、ムード:明るく軽快、テンポ:約125BPM、楽器:リズミカルなギターとドラム。歌声なし。'],'emotional'=>['感動','ジャンル:オーケストラ、ムード:希望と高揚感、テンポ:約80BPM、楽器:ピアノと弦楽器が徐々に壮大になる。歌声なし。'],'sad'=>['切ない','ジャンル:ピアノバラード、ムード:哀愁と寂しさ、テンポ:約70BPM、楽器:繊細なピアノと静かな弦楽器。歌声なし。'],'tension'=>['緊張','ジャンル:サスペンス、ムード:不安と緊迫、テンポ:約105BPM、楽器:低音弦楽器と規則的なパーカッション。歌声なし。'],'action'=>['迫力','ジャンル:シネマティックロック、ムード:疾走感と勇壮さ、テンポ:約145BPM、楽器:力強いエレキギター・ドラム・大太鼓。歌声なし。'],'fantasy'=>['幻想的','ジャンル:ファンタジー、ムード:神秘と浮遊感、テンポ:約75BPM、楽器:ハープと幻想的なシンセパッド。歌声なし。'],'cool'=>['クール','ジャンル:エレクトロニック、ムード:洗練・都会的、テンポ:約115BPM、楽器:電子音と重低音のベース。歌声なし。'],'comical'=>['コミカル','ジャンル:コミカル、ムード:おどけた明るさ、テンポ:約120BPM、楽器:ピチカート弦と木管楽器。歌声なし。'],'horror'=>['ホラー','ジャンル:ダークアンビエント、ムード:不気味で恐怖、テンポ:約55BPM、楽器:不協和音と持続する低音ドローン。歌声なし。'],'japanese'=>['和風','ジャンル:和風、ムード:和の情緒、テンポ:約85BPM、楽器:箏・尺八・和太鼓。歌声なし。']];
if (isset($bgmDefaults[$bid])) $d['bgm'] = ['name' => $bgmDefaults[$bid][0], 'prompt' => $bgmDefaults[$bid][1]]; }
if ($bid !== '' && is_array($j) && is_array($j['bgm_presets'] ?? null)) {
foreach ($j['bgm_presets'] as $t) {
if (is_array($t) && ($t['id'] ?? '') === $bid && trim(sstr($t['prompt'] ?? '')) !== '') {
$d['bgm'] = ['name' => mb_substr(sstr($t['name'] ?? ''), 0, 40), 'prompt' => mb_substr(sstr($t['prompt']), 0, 500)]; break; } } }
if (is_array($j) && is_array($j['story'] ?? null)) $d['story'] = $j['story'];
if (is_array($j) && is_array($j['voice'] ?? null)) $d['voice'] = $j['voice'];
if (is_array($j) && is_array($j['movie_edit'] ?? null)) $d['movie_edit'] = $j['movie_edit'];
if (is_array($j) && is_array($j['characters'] ?? null)) {
foreach ($j['characters'] as $c) {
if (is_array($c) && ($c['id'] ?? '') === ($j['character_id'] ?? '') && trim(sstr($c['name'] ?? '')) !== '') {
$d['character'] = $c; break; } }
if (is_array($j['story'] ?? null) && array_key_exists('character_ids', $j['story']) && is_array($j['story']['character_ids'])) {
$d['story_characters'] = []; $seenCast = [];
foreach ($j['story']['character_ids'] as $cid) {
if (count($d['story_characters']) >= 2) break;
if (!is_string($cid) && !is_int($cid)) continue;
$cid = sstr($cid); /* orchStringStrict */ if (isset($seenCast[$cid])) continue; $seenCast[$cid] = true;
foreach ($j['characters'] as $c) {
if (is_array($c) && ($c['id'] ?? '') === $cid && trim(sstr($c['name'] ?? '')) !== '') { $d['story_characters'][] = $c; break; } } } } }
$d['chat_viewpoints'] = max(1, min(5, $d['chat_viewpoints']));
$d['chat_rounds'] = max(1, min(3, $d['chat_rounds']));
$d['chat_cap'] = max(500, min(10000, $d['chat_cap']));
return $d;
}

// Final movie output is Remotion; the movie editor is the editor for
// Remotion, but editing itself is AI-automated (Mori 2026-12-14): the
// worker decides cuts/durations/wipes/dialogue and generates cut images,
// then this builds movie_edit, saves it to the project, and renders the
// final movie with Remotion.
function is_movie_request(string $msg): bool {
return (bool)preg_match('/(動画|ムービー|映像|アニメーション|CM)/u', $msg)
  && (bool)preg_match('/(作|生成|出力|編集|描|ください|して|ほしい)/u', $msg)
  && !preg_match('/(とは|方法|できるか|可能か|について教えて|どう思)/u', $msg);
}
function movie_auto_final(array $chat, array $cs, array $images, string $answer): ?string {
global $DATA_DIR;
try {
if (!$images) return null;
// Register collected cut images as assets (hash keystore).
$byName = []; $hashes = [];
foreach ($images as $img) {
$src = MAGI_IMAGES_DIR. '/'. basename(sstr(/* orchStringStrict */ $img['id'] ?? ''));
if (is_link($src) || !is_file($src)) continue; /* orchAssetLinkSafe */
$hash = hash_file('sha256', $src);
if ($hash === false) continue;
$ext = strtolower(pathinfo($src, PATHINFO_EXTENSION));
if (is_link(MAGI_ASSETS_DIR) || (!is_dir(MAGI_ASSETS_DIR) && !@mkdir(MAGI_ASSETS_DIR, 0770, true) && !is_dir(MAGI_ASSETS_DIR))) continue; /* orchCollectDirSafe */
$dst = $DATA_DIR. '/assets/'. $hash. '.'. $ext;
if (is_link($dst)) @unlink($dst); /* orchAssetLinkSafe: never copy through a planted symlink */
/* orchCopyVerify: an existing partial asset file must be replaced, not kept forever */
if ((!is_file($dst) || @hash_file('sha256', $dst) !== $hash) && (!@copy($src, $dst) || @hash_file('sha256', $dst) !== $hash)) { @unlink($dst); continue; }
try { wdb()->prepare("INSERT INTO assets(hash,name,image_id,prompt,ratio,touch,size,meta,created_at) VALUES(?,?,?,?,?,?,?,?,datetime('now','+9 hours')) ON CONFLICT(hash) DO NOTHING")
  ->execute([$hash, mb_substr(sstr(/* orchStringStrict */ $img['name'] ?? ''), 0, 80), sstr(/* orchStringStrict */ $img['id'] ?? ''), mb_substr(sstr($chat['message'] ?? '') /* orchStringStrict */, 0, 500), '', '', '', '{}']); } catch (Throwable $e) { logmsg('movie auto asset register error class='. get_class($e)); } /* orchAssetInsertLog: a failed asset registration was swallowed while the hash still entered the movie edit, leaving a reference to an unregistered asset with no trace */
$byName[basename(sstr(/* orchStringStrict */ $img['name'] ?? ''))] = $hash;
$hashes[] = $hash;
}
if (!$hashes) return null;
// Parse the worker's storyboard JSON if present; else equal split.
$plan = null;
$start = strpos($answer, '{'); $end = strrpos($answer, '}');
if ($start !== false && $end !== false && $end > $start) {
  $plan = json_decode(substr($answer, $start, $end - $start + 1), true);
  if (!is_array($plan) && json_last_error() !== JSON_ERROR_NONE) logmsg('movie auto plan decode failed; equal split fallback'); /* orchPlanDecodeLog: a malformed storyboard JSON silently degraded the auto-edit to an equal split */
}
$cuts = [];
if (is_array($plan['cuts'] ?? null)) foreach ($plan['cuts'] as $c) {
if (!is_array($c)) continue;
$imgName = basename(movie_sstr($c['image'] ?? ($c['src'] ?? '')));
$hash = $byName[$imgName] ?? '';
if ($hash === '' && preg_match('/^[a-f0-9]{64}$/', strtolower(movie_sstr($c['asset'] ?? '')))) $hash = strtolower(movie_sstr($c['asset']));
if ($hash === '' && isset($hashes[count($cuts)])) $hash = $hashes[count($cuts)];
$c['asset'] = $hash;
$cuts[] = $c;
}
if (!$cuts) {
$mdur = (is_numeric($cs['movie_duration_sec'] ?? null) && is_finite((float)$cs['movie_duration_sec'])) ? max(1, min(3600, (float)$cs['movie_duration_sec'])) : 30; /* orchMovieDurFiniteSafe: (int)INF is undefined */
$each = max(0.5, round($mdur / count($hashes), 1));
foreach ($hashes as $h) $cuts[] = ['asset' => $h, 'duration' => $each, 'transition' => 'fade',
  'transition_sec' => 0.5, 'dialogue' => '', 'dialogue_pos' => 'bottom',
  'dialogue_color' => '#ffffff', 'dialogue_bg' => '#000000', 'dialogue_bg_opacity' => 0.55, 'dialogue_size' => 28];
}
$aspect = is_array($plan) && in_array($plan['aspect'] ?? '', ['16:9','9:16','1:1','4:3','3:4','21:9'], true)
  ? $plan['aspect'] : sstr(/* orchStringStrict */ $cs['movie_edit']['aspect'] ?? '16:9');
$movieEdit = movie_edit_sanitize_lib(['title' => is_array($plan) ? ($plan['title'] ?? '') : '',
  'aspect' => $aspect, 'cuts' => $cuts,
  /* bgmAudioAsset: an AI re-edit rebuilds movie_edit from the worker
     plan; carry over a BGM already set on the project so it is not
     silently dropped (and the render keeps its audio). */
  'bgm' => is_array($cs['movie_edit'] ?? null) ? ($cs['movie_edit']['bgm'] ?? '') : '',
  'bgm_volume' => is_array($cs['movie_edit'] ?? null) ? ($cs['movie_edit']['bgm_volume'] ?? 0.4) : 0.4]);
if (!$movieEdit['cuts']) return null;
$pid = max(0, inum_strict($chat['project_id'] ?? 0, 0)); /* orchPidStrict: movie_edit must not be saved into project 1 from '1.9' */
// Save as the project's movie_edit so the editor shows the AI edit.
// The temp entry (pid=0) is shared by every account: only the
// operator's own chats may write it.
$opCfg = orch_json_file(MAGI_CONFIG_FILE, 65536); /* orchBoundedJson */
$sharedEntryWritable = $pid > 0
  || sstr($chat['username'] ?? '') === (is_array($opCfg) ? sstr($opCfg['username'] ?? 'magi') : 'magi');
$settingsPath = $DATA_DIR. '/settings.json';
$lock = orch_lock_open($DATA_DIR. '/settings.lock'); /* auxLockLinkSafe */ /* orchSettingsLockSafe: never write settings unlocked */
if (!$lock || !flock($lock, LOCK_EX)) { if ($lock) fclose($lock); $lock = false; }
$store = orch_json_file($settingsPath, 8388608); /* orchBoundedJson */
if ($lock !== false && $sharedEntryWritable && is_array($store)) { /* orchSettingsLockSafe */
if (!is_array($store['project_settings'] ?? null)) $store['project_settings'] = [];
if (!is_array($store['project_settings'][sstr($pid) /* orchStringStrict */] ?? null)) $store['project_settings'][sstr($pid) /* orchStringStrict */] = [];
$store['project_settings'][sstr($pid) /* orchStringStrict */]['movie_edit'] = $movieEdit;
$total0 = 0.0; foreach ($movieEdit['cuts'] as $c) $total0 += $c['duration'];
if ($total0 > 0) $store['project_settings'][sstr($pid) /* orchStringStrict */]['movie_duration_sec'] = max(1, min(3600, inum_strict(round($total0)))) /* orchRoundStrict */;
$tmp = @tempnam(dirname($settingsPath), '.tmp-'); /* orchSettingsLockSafe: predictable tmp name follows planted symlinks */
$json = json_encode($store, JSON_INVALID_UTF8_SUBSTITUTE);
if ($tmp !== false && dirname($tmp) === dirname($settingsPath) && $json !== false && @file_put_contents($tmp, $json) === strlen($json)) {
$perm = @fileperms($settingsPath); @chmod($tmp, $perm === false ? 0644 : ($perm & 0777));
if (!@rename($tmp, $settingsPath)) { logmsg('movie auto settings save rename failed'); @unlink($tmp); } /* orchMovieSettingsSaveLog: a failed settings save was silent while the render continued with the edit unsaved */
} elseif ($tmp !== false) { logmsg('movie auto settings save write failed'); @unlink($tmp); } /* orchMovieSettingsSaveLog */
}
if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
// Render the final movie with Remotion.
$jobId = date('YmdHis'). '-'. bin2hex(random_bytes(6));
$jobDir = MAGI_MOVIE_OUTPUT_DIR. '/'. $jobId;
/* orchJobDirSafe: a planted symlink or failed mkdir must not redirect render output */
if (is_link(MAGI_MOVIE_OUTPUT_DIR)) { logmsg('movie auto render dir is a symlink'); return null; }
if (!is_dir(MAGI_MOVIE_OUTPUT_DIR) && !@mkdir(MAGI_MOVIE_OUTPUT_DIR, 0770, true) && !is_dir(MAGI_MOVIE_OUTPUT_DIR)) {
  logmsg('movie auto render dir create failed'); return null; }
if (is_link($jobDir) || !@mkdir($jobDir, 0770, true)) { logmsg('movie auto job dir create failed'); return null; }
$owner = sstr($chat['username'] ?? '');
if ($owner === '') { $cfg = orch_json_file(MAGI_CONFIG_FILE, 65536); /* orchBoundedJson */ $owner = is_array($cfg) ? sstr($cfg['username'] ?? 'magi') : 'magi'; }
$metaJson = json_encode(['username' => $owner, 'project_id' => $pid,
  'kind' => 'chat-ai', 'created_at' => date('c')], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
$editJson = json_encode($movieEdit, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
// orchMovieJobWriteVerify: partial meta/edit must not create a ghost job
if ($metaJson === false || $editJson === false
  || @file_put_contents($jobDir. '/meta.json', $metaJson) !== strlen($metaJson)
  || @file_put_contents($jobDir. '/movie_edit.json', $editJson) !== strlen($editJson)) {
  logmsg('movie auto job write failed'); return null; }
movie_status_write($jobDir, ['state' => 'bundling', 'progress' => 0, 'error' => '', 'cuts' => count($movieEdit['cuts'])]);
movie_render_prepare($jobDir, $movieEdit, boolval_strict($cs['movie_subtitles'] ?? true, true), MAGI_ASSETS_DIR, sstr($cs['movie_subtitle_font'] ?? '')); /* orchSubtitleBoolStrict: string 'false' must not enable subtitles */
if (is_link($jobDir. '/render.log')) @unlink($jobDir. '/render.log'); /*movieJobLinkSafe*/
$cmd = 'HOME='. escapeshellarg($jobDir). ' /usr/bin/node '. MAGI_REMOTION_DIR. '/render.mjs '
  . escapeshellarg($jobDir). ' >> '. escapeshellarg($jobDir. '/render.log'). ' 2>&1';
exec($cmd, $out, $code);
if ($code !== 0 || !is_file($jobDir. '/output.mp4')) {
logmsg('movie auto render failed job '. $jobId);
return null;
}
$total = 0.0; foreach ($movieEdit['cuts'] as $c) $total += $c['duration'];
return '最終動画をRemotionで書き出しました（'. count($movieEdit['cuts']). 'カット／約'. round($total, 1). '秒）。'
  . "\nダウンロード: ?api=movie_download&dl=1&id=". $jobId
  . "\nカット構成・尺・ワイプ・セリフはAIが決め、ムービー編集に保存済みです。";
} catch (Throwable $e) {
logmsg('movie auto final error: '. $e->getMessage());
return null;
}
}

function classify(string $q): array {
$st = chat_settings($GLOBALS['CHAT_PROJECT_ID'] ?? 0);
if ($st['chat_viewpoints'] <= 1) return ['mode' => 'single', 'viewpoints' => ['チャット'], 'rounds' => 1, 'cap' => $st['chat_cap']];
$all = ['推進', '慎重・リスク', '利用者・現場', 'コスト・実行可能性', '長期・倫理'];
return ['mode' => 'debate', 'viewpoints' => array_slice($all, 0, $st['chat_viewpoints']), 'rounds' => $st['chat_rounds'], 'cap' => $st['chat_cap']];
}

$lock = orch_lock_open($DATA_DIR. '/orchestrator-'. $chatId. '.lock'); /* auxLockLinkSafe */
if (!$lock ||!flock($lock, LOCK_EX | LOCK_NB)) { logmsg("chat $chatId already orchestrated"); exit(0);}

try {
$st = wdb()->prepare('SELECT * FROM chat WHERE id=?');
$st->execute([$chatId]);
$chat = $st->fetch(PDO::FETCH_ASSOC);
$st->closeCursor(); unset($st);
if (!$chat) throw new RuntimeException('chat not found');
if (in_array($chat['state']?? '', ['done', 'error'], true)) { logmsg("chat $chatId already {$chat['state']}"); exit(0);}

$GLOBALS['CHAT_PROJECT_ID'] = max(0, inum_strict($chat['project_id'] ?? 0, 0)); /* orchPidStrict */
$context = sstr($chat['context'] ?? $chat['message'] ?? ''); /* orchContextTypeSafe */
if (mb_strlen($context) > 30000) $context = mb_substr($context, 0, 30000). "\n（以下省略）";
$topic = trim((string)strtok(sstr($chat['message'] ?? ''), "\n")); /* orchContextTypeSafe */
$topic = mb_substr(preg_replace('/\s+/u', ' ', $topic) ?? $topic, 0, 60); // orchUtf8PregSafe
if ($topic === '') $topic = 'チャット質問';

// Translation-only preset channel: single worker, translation output only.
$isTranslate = false;
if (!empty($chat['project_id'])) {
try { $st2 = wdb()->prepare("SELECT kind FROM projects WHERE id=?"); $st2->execute([max(0, inum_strict($chat['project_id'] ?? 0, 0))]); /* orchPidStrict */
$isTranslate = ($st2->fetchColumn() === 'translate'); $st2->closeCursor(); } catch (Throwable $e) { logmsg('translate kind check error class='. get_class($e)); } /* orchTranslateKindLog: a failed kind read silently treated a translation channel as a normal chat */
}
$isMovie = !$isTranslate && is_movie_request(sstr($chat['message'] ?? '')); /* orchContextTypeSafe */
$plan = $isTranslate
? ['mode' => 'single', 'viewpoints' => ['翻訳'], 'rounds' => 1, 'cap' => 10000]
: ($isMovie ? ['mode' => 'single', 'viewpoints' => ['チャット'], 'rounds' => 1, 'cap' => 10000]
: classify(sstr($chat['message'] ?? ''))); /* orchContextTypeSafe */
if ($isTranslate) { $topic = '翻訳'; $context = trim(preg_replace('/^\[添付ファイル:.*\]$/mu', '', $context) ?? $context); /*orchUtf8PregSafe*/ }
$names = $plan['viewpoints'];
logmsg("chat $chatId mode={$plan['mode']} viewpoints=". count($names). " rounds={$plan['rounds']}");
$namesJson = json_encode($names, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); /* orchEncodeIdSafe */
if ($namesJson === false) logmsg("chat $chatId viewpoints encode failed"); /* orchViewpointsEncodeLog: a failed encode was stored as a non-string value with no trace */
update_chat($chatId, [
'state' => 'discussing', 'mode' => $plan['mode'],
'viewpoints' => $namesJson, 'rounds' => $plan['rounds'],
]);

$cs = chat_settings(); $tpl = $cs['image_template']; $touch = $cs['image_touch'];
$touchRule = $touch ? "絵・画像の生成では、指示に別のタッチ指定が無い限り、選択中のタッチ「{$touch['name']}」（{$touch['prompt']}）で生成すること。" : '';
$tplRule = ($tpl && $tpl['width'] > 0 && $tpl['height'] > 0)
? "絵・画像の生成では、指示に別の指定が無い限り、選択中テンプレート「{$tpl['name']}」の縦横比{$tpl['ratio']}、サイズ{$tpl['width']}×{$tpl['height']}pxで生成すること。"
: '';
$completeRule = 'プロンプト補完の匙加減（再現性最優先）: ユーザーの指定は項目ごとに判定し、明示指定はそのまま固定、指定から必然的に決まる暗黙指定は必要最小限に確定、未指定の項目だけを固定値で埋めること。補完対象は構図・配置・被写体の個数（主1、副は指定がなければ追加しない）・向き・姿勢・カメラ・光源方向・背景の最小要素。物語・感情・小物・人物属性など意味を増やす補完は禁止。ユーザー指定と固定構図ルールが衝突したらユーザー指定を優先し、衝突した項目と従属項目だけ固定ルールを解除すること。';
$compKey = comp_key(sstr($chat['message'] ?? ''), sstr($tpl['ratio'] ?? '')); /* orchContextTypeSafe */
$refRule = '';
$refHit = $isTranslate ? null : ref_lookup($compKey);
if ($refHit) { $refPath = ref_distribute($refHit[1], $compKey);
if ($refPath) $refRule = '参考画像 '. $refPath. ' が同じ指示の最初の絵である。参考画像の構図・被写体の配置・大きさ・カメラ位置・画角・余白を維持し、'. '参考画像の画風・筆致・線・着彩・質感は継承せず、今回指定のタッチで全面的に描き直すこと。imagegenの参考画像入力として使うこと。'; }
$compRule = '構図は自由度なしで固定すること: カメラは被写体の正面・目の高さ、画角は標準レンズ（35mm相当）で固定。水平線または背景の境界は画面高さの55%の位置。主被写体は画面左1/3に大きく配置し、副被写体は画面右1/3に配置、画面中央は空ける。光源は画面中央奥・水平線の位置。前景は画面下1/4。同じ指示・同じサイズでは、タッチを変えても構図・被写体の配置と大きさ・カメラ位置・画角・水平線位置・光源方向を一切変えず、変えてよいのはタッチ（描法・質感・色調）だけである。';
$charRule = '';
$castList = $cs['story_characters'] ?? null;
if ($castList === null && !empty($cs['character'])) $castList = [$cs['character']];
if (is_array($castList)) {
if (count($castList) === 0) $charRule = 'ストーリー設定の登場キャラクターは0人である。絵コンテ・動画・静止画の生成では、指示に別の指定が無い限り登場人物を出さないこと。';
else { $charRule = 'ストーリー設定で選んだ登場キャラクターは'. count($castList). '人である。絵コンテ・動画・静止画の生成では、指示に別の指定が無い限り、この'. count($castList). '人だけを登場人物とし、別の人物を追加しないこと。';
foreach ($castList as $ch) {
$look = trim(sstr($ch['appearance_preset'] ?? ''). ' '. sstr($ch['appearance_custom'] ?? ($ch['features'] ?? '')));
$voice = trim(sstr($ch['voice_preset'] ?? ''). ' '. sstr($ch['voice_custom'] ?? ''));
$charRule .= 'キャラクター「'. mb_substr(sstr($ch['name'] ?? ''), 0, 40). '」: 見た目は「'. mb_substr($look, 0, 1000). '」、性格は「'. mb_substr(sstr($ch['personality'] ?? ''), 0, 1000). '」、プロフィールは「'. mb_substr(sstr($ch['profile'] ?? ''), 0, 1000). '」、演技・振る舞い／維持したい特徴は「'. mb_substr(sstr($ch['acting'] ?? ''), 0, 1000). '」、音声は動画の発話時のみ「'. mb_substr($voice, 0, 1000). '」とすること（静止画では音声を使わない）。'; }
if (!$isTranslate) foreach ($castList as $ch) $charRule .= character_ref_rule($ch);
$charRule .= 'カスタム指定はプリセットより優先する。管理メモは生成に使わない。'; } }
$bgmRule = !empty($cs['bgm']) ? 'BGM設定（'.$cs['bgm']['name'].'）: ムービー・動画・アニメーション映像の生成では、指示に別の指定が無い限りBGMは次の指定とすること。'.$cs['bgm']['prompt'].' BGM音源をAIで作る場合は、利用可能な生成手段またはコードによる音声合成で作り、/workspace/output/ 配下に保存してパスを回答に書くこと。有料の外部音楽生成APIは無断で使わないこと。静止画のみの生成ではBGM指示を画像に反映しないこと。' : '';
$storyRule = '';
if (!empty($cs['story']) && is_array($cs['story'])) { $sb = $cs['story'];
$cutTxt = (($sb['cut'] ?? '自動') === 'カット数指定') ? 'カット数'. max(1, min(200, inum_strict($sb['cut_count'] ?? null, 12))). 'カット' : 'カット割り「'. mb_substr(sstr($sb['cut'] ?? '自動'), 0, 40). '」';
$storyRule = 'ストーリーボード設定: 静止画・動画・絵コンテの生成では、指示に別の指定が無い限り、演出プリセット「'. mb_substr(sstr($sb['preset'] ?? 'おまかせ'), 0, 40). '」、'. $cutTxt. '、ショット構成「'. mb_substr(sstr($sb['shot'] ?? '自動'), 0, 40). '」、カメラワーク「'. mb_substr(sstr($sb['camera'] ?? '自動'), 0, 40). '」とすること。カット割りの目安は、ゆったり=1カット6〜10秒、標準=3〜5秒、テンポ重視=1〜2秒とし、全体の尺からカット数を決めること。原則1カットにつき主要なカメラ動作は1種類まで。制作手順は、まず全体のプロット（起承転結・商品の見せ場・締め）を先に確定してからカット表を切り、各カットは複数のワーカーに手分けさせて並行生成できるよう、カットごとに独立した生成指示（共通の画風・登場キャラクター・衣装・色調・前後カットとの接続）として明記すること。カット生成を始める前にプロットとカット表を変更しないこと。'
. (trim(sstr($sb['direction'] ?? '')) !== '' ? '構図・演出指示: '. mb_substr(trim(sstr($sb['direction'] ?? '')), 0, 2000). '。' : ''); }
$voiceRule = '';
if (!empty($cs['voice']) && is_array($cs['voice'])) { $vc = $cs['voice'];
$vp = mb_substr(trim(sstr($vc['preset'] ?? '')), 0, 40); $vcu = mb_substr(trim(sstr($vc['custom'] ?? '')), 0, 1000);
$vsp = max(0.5, min(2.0, (is_numeric($vc['speed'] ?? null) && is_finite((float)$vc['speed'])) ? (float)$vc['speed'] : 1.0)); /* orchNumFiniteDefault: 1e999 speed falls back, not clamp */
if (($vp !== '' && $vp !== '未指定') || $vcu !== '') $voiceRule = 'ボイス設定: ムービー・動画・音声の生成では、指示に別の指定が無い限り、ナレーション等の声は'. ($vp !== '' && $vp !== '未指定' ? '「'. $vp. '」' : ''). ($vcu !== '' ? '（'. $vcu. '）' : ''). '、話速は'. rtrim(rtrim(number_format($vsp, 1), '0'), '.'). '倍とすること。キャラクターの台詞はキャラクター設定の音声指定を優先すること。静止画のみの生成では反映しないこと。'; }
$movieRule = '最終動画出力はRemotionを使う。ムービー編集モードはRemotion用のエディタだが、編集作業自体はAIで自動化する。'. 'ムービー・動画・アニメーション映像の生成では、指示に別の指定が無い限り、全体の尺は'. $cs['movie_duration_sec']. '秒、字幕は'. ($cs['movie_subtitles'] ? 'オン（字幕を付ける）' : 'オフ（字幕を付けない）'). 'とすること。' . (($cs['movie_subtitle_font'] ?? '') !== '' ? '字幕・セリフのフォントは' . (['notosansjp'=>'Noto Sans JP','notoserifjp'=>'Noto Serif JP','notosansmono'=>'Noto Sans Mono','notosans'=>'Noto Sans','notoserif'=>'Noto Serif','notosansmonocjkjp'=>'Noto Sans Mono CJK JP','zenmarugothic'=>'Zen Maru Gothic','mplusrounded'=>'M PLUS Rounded 1c','kosugimaru'=>'Kosugi Maru','hachimarupop'=>'Hachi Maru Pop','mochiypopone'=>'Mochiy Pop One','kiwimaru'=>'Kiwi Maru','yuseimagic'=>'Yusei Magic','kaiseidecol'=>'Kaisei Decol','mplus1p'=>'M PLUS 1p','bizudpgothic'=>'BIZ UDPGothic','delagothicone'=>'Dela Gothic One','darumadrop'=>'Darumadrop One','dotgothic16'=>'DotGothic16','kleeone'=>'Klee One','yomogi'=>'Yomogi','zenkurenaido'=>'Zen Kurenaido','yujisyuku'=>'Yuji Syuku','yujiboku'=>'Yuji Boku','yujimai'=>'Yuji Mai','newtegomin'=>'New Tegomin','reggaeone'=>'Reggae One','rampartone'=>'Rampart One','shipporiminchob1'=>'Shippori Mincho B1','zenoldmincho'=>'Zen Old Mincho'][$cs['movie_subtitle_font']] ?? '標準') . 'とすること。' : '');
if (!empty($cs['movie_edit']['cuts']) && is_array($cs['movie_edit']['cuts'])) {
$me = $cs['movie_edit']; $transJa = ['cut'=>'カット','fade'=>'フェード','dip-black'=>'黒フェード','dip-white'=>'白フェード','wipe-left'=>'左からのワイプ','wipe-right'=>'右からのワイプ','wipe-up'=>'下からのワイプ','wipe-down'=>'上からのワイプ','wipe-diagonal'=>'斜めワイプ','wipe-center-h'=>'両開き横ワイプ（中央から左右へ）','wipe-center-v'=>'両開き縦ワイプ（中央から上下へ）','wipe-clock'=>'時計回りワイプ','iris-circle'=>'円形アイリス','iris-diamond'=>'ひし形アイリス','iris-box'=>'四角アイリス','slide-left'=>'プッシュ（左へ押し出す）','slide-right'=>'プッシュ（右へ押し出す）','slide-up'=>'プッシュ（上へ押し出す）','slide-down'=>'プッシュ（下へ押し出す）','zoom-in'=>'ズームイン切替','zoom-out'=>'ズームアウト切替'];
$posJa = ['bottom'=>'下中央','top'=>'上中央','center'=>'中央','bottom-left'=>'左下','bottom-right'=>'右下','top-left'=>'左上','top-right'=>'右上'];
$movieRule .= 'ムービー編集モードの編集データがある。動画・絵コンテの生成では、指示に別の指定が無い限り次のカット構成を厳密に守ること。縦横比は'. mb_substr(sstr($me['aspect'] ?? '16:9'), 0, 10). '。';
foreach (array_slice($me['cuts'], 0, 100) as $i => $c) { if (!is_array($c)) continue;
$movieRule .= 'カット'. ($i + 1). ': 尺'. ((is_numeric($c['duration'] ?? null) && is_finite((float)$c['duration'])) ? rtrim(rtrim(number_format(max(0.5, min(60, (float)$c['duration'])), 1), '0'), '.') : '2') /* orchNumFiniteDefault */. '秒、次カットへの切替は'. ($transJa[sstr($c['transition'] ?? 'cut')] ?? 'カット'). (sstr($c['transition'] ?? 'cut') !== 'cut' ? '（'. ((is_numeric($c['transition_sec'] ?? null) && is_finite((float)$c['transition_sec'])) ? rtrim(rtrim(number_format(max(0, min(3, (float)$c['transition_sec'])), 1), '0'), '.') : '0.5') /* orchNumFiniteDefault */. '秒）' : ''). '、セリフは「'. mb_substr(sstr($c['dialogue'] ?? ''), 0, 200). '」、セリフの位置は'. ($posJa[sstr($c['dialogue_pos'] ?? 'bottom')] ?? '下中央'). '、文字色は'. (preg_match('/^#[0-9a-fA-F]{6}$/', sstr($c['dialogue_color'] ?? '')) ? sstr($c['dialogue_color']) : '#ffffff'). '、背景色は'. (preg_match('/^#[0-9a-fA-F]{6}$/', sstr($c['dialogue_bg'] ?? '')) ? sstr($c['dialogue_bg']) : '#000000'). '。'; } }
if (!empty($isMovie)) $movieRule .= 'この指示は最終動画の作成である。カット構成・各カットの尺・ワイプ等の切替・セリフとその位置・カラーはあなた（AI）が自動で決めること。'. '各カットの画像を生成して /workspace/output/cut1.png, cut2.png, ... の名前で保存すること（最大8カット）。'. '回答は次のJSONだけとし、説明・前置き・コードフェンスを付けないこと: '. '{"title":"タイトル","aspect":"16:9","cuts":[{"image":"cut1.png","duration":2.0,"transition":"fade","transition_sec":0.5,"dialogue":"セリフ","dialogue_pos":"bottom","dialogue_color":"#ffffff","dialogue_bg":"#000000","dialogue_bg_opacity":0.55,"dialogue_size":28}]}'. ' transitionは '. implode('/', movie_transitions()). ' のいずれか。合計尺は全体の尺に合わせること。動画ファイル自体は作らず、カット画像とJSONだけを出すこと（最終出力はRemotionが行う）。';
$imageRule = $charRule. $storyRule. $movieRule. $voiceRule. $bgmRule. $tplRule. $touchRule. $completeRule. $compRule. $refRule. '絵・画像・GIFアニメーションを生成した場合は、必ずファイルを /workspace/output/ 配下に保存し、指定サイズちょうど（ピクセル単位で一致）にリサイズしてから、回答にそのパス（例: /workspace/output/name.png）だけを書くこと。/codex-home/ 配下のパスだけの回答は不可。sandbox: リンクは不要で、WebUIが自動でチャットに表示する。絵の指示では説明・提案を一切書かず、保存したパスだけを回答すること。';
$evidence = '根拠には [数値][事例][論理][不在の推定] のタグを付けること。エビデンスがあれば主張は強化されるが、無くても評価はされる。証明できない場合はその旨と推定根拠を示せば足りる。悪魔の証明は不要。';
$allTaskIds = [];
$taskRowsAll = [];
$claims = []; // name => final claim text

for ($round = 1; $round <= $plan['rounds']; $round++) {
$ids = [];
foreach ($names as $name) {
if ($round === 1) {
if ($plan['mode'] === 'single' && $isTranslate) {
$tlName=['ja'=>'日本語','ko'=>'韓国語','en'=>'英語'][sstr($chat['target_lang']??'')]??''; /* orchTranslateTargetLang: the WebUI menu choice outranks auto-detection */
$dirRule=$tlName!==''
? "指示: 出力言語は{$tlName}にすること。原文の言語や、原文中に翻訳先の言語・方向の明示指定があっても、この指定を優先すること（指定文自体は翻訳しないこと）。"
: "指示: 原文が日本語なら英語へ、日本語以外なら日本語へ翻訳すること。原文に翻訳先の言語や方向の明示指定（例:「フランス語に訳して」）があればその指定に従い、指定文自体は翻訳しないこと。";
$prompt = "議題: 翻訳\n"
. "あなたは翻訳専用チャンネルの翻訳者です。次の文章を翻訳してください。\n\n"
. "原文:\n{$context}\n\n"
. $dirRule
. "回答は翻訳文だけとし、説明・前置き・注釈・引用符で囲むことをしないこと。段落・改行・箇条書き・数字・コード・URL・固有名詞の表記は原文の形式を保つこと。自然で正確な訳にすること。";
} elseif ($plan['mode'] === 'single') {
$prompt = "議題: {$topic}\n"
. "あなたは\u{3010}{$name}\u{3011}視点です。チャット担当として質問に直接回答してください。\n"
. "立場: {$VIEWPOINTS[$name]}\n\n"
. "質問:\n{$context}\n\n"
. "指示: 結論先行で簡潔に回答すること。根拠が要る主張には [数値][事例][論理][不在の推定] のタグを付けること。{$imageRule} {$plan['cap']}字以内。";
} else {
$prompt = "議題: {$topic}\n"
. "あなたは\u{3010}{$name}\u{3011}視点です。今回はこの視点で徹底してください。\n"
. "立場: {$VIEWPOINTS[$name]}\n\n"
. "質問:\n{$context}\n\n"
. "指示: この視点からの結論、根拠、譲れない条件、他視点から来そうな反論への備えを書くこと。{$evidence} {$imageRule} {$plan['cap']}字以内。";
}
} else {
$others = '';
foreach ($claims as $n => $c) {
if ($n === $name) continue;
$others.= "\n--- \u{3010}{$n}\u{3011}視点の主張 ---\n". mb_substr($c, 0, 2500). "\n";
}
$prompt = "議題: {$topic}\n"
. "あなたは\u{3010}{$name}\u{3011}視点です。第{$round}ラウンド。今回はこの視点で徹底してください。\n"
. "立場: {$VIEWPOINTS[$name]}\n\n"
. "質問:\n{$context}\n\n"
. "あなたの前ラウンドの主張:\n". mb_substr($claims[$name]?? '', 0, 2500). "\n"
. "他視点の主張:{$others}\n"
. "指示: 他視点へ反論し、自説を修正すべき点は修正すること。同調する場合も自視点の根拠を示すこと。最終結論と譲れない条件を明記すること。{$evidence} {$plan['cap']}字以内。";
}
$id = daemon_enqueue($prompt, 5);
if ($id === null) { logmsg("chat $chatId enqueue failed stage=round round=$round viewpoint=$name outcome=" . ($GLOBALS['orchEnqueueOutcome'] ?? 'unknown') . ' attempts=' . ($GLOBALS['orchEnqueueAttempts'] ?? 0)); /* orchEnqueueRoundFailLog: both wrapper outcomes (an unconfirmed attempt and six failed attempts) reached this caller as the same null and were thrown as the same exception, so the chat error log named neither the cause nor which viewpoint's enqueue in which round had failed; the exception message, and the user-visible error text built from it, are unchanged */ throw new RuntimeException('デーモン接続失敗'); }
$ids[$name] = $id;
$allTaskIds[] = $id;
}
$taskIdsJson = json_encode($allTaskIds);
if ($taskIdsJson === false) logmsg("chat $chatId task_ids encode failed stage=round"); /* orchTaskIdsEncodeLog: a failed encode was stored as a non-string value with no trace */
update_chat($chatId, ['task_ids' => $taskIdsJson]);
logmsg("chat $chatId round $round tasks ". implode(',', $ids));
try { $rows = wait_tasks(array_values($ids)); } catch (Throwable $we) { logmsg("chat $chatId wait failed stage=round round=$round outcome=" . ($GLOBALS['orchWaitOutcome'] ?? 'unknown') . ' elapsed=' . ($GLOBALS['orchWaitElapsed'] ?? 0) . ' pending=' . (!empty($GLOBALS['orchWaitPending']) && is_array($GLOBALS['orchWaitPending']) ? implode(',', $GLOBALS['orchWaitPending']) : 'none')); /* orchWaitRoundFailLog: a wait that ended abnormally reached this caller as a bare exception (a task failure, or the bare timeout text), so the chat error log named neither the round whose tasks were being waited on nor how the wait ended; the same exception is rethrown unchanged */ throw $we; }
$taskRowsAll = array_merge($taskRowsAll, array_values($rows));
foreach ($ids as $name => $id) $claims[$name] = sstr($rows[$id]['result'] ?? ''); /* orchStringStrict */
}

if ($plan['mode'] === 'single') {
// Single viewpoint: the worker's answer is the final answer (no integration task).
$answer = sstr(/* orchStringStrict */ $claims[array_key_first($claims)] ?? '');
$images = $isTranslate ? [] : collect_chat_images($taskRowsAll, [$answer]);
$movieAnswer = (!empty($isMovie) && $images) ? movie_auto_final($chat, $cs, $images, $answer) : null;
if ($movieAnswer !== null) $answer = $movieAnswer;
elseif ($images) $answer = ''; // Mori: picture only, no explanation/proposal
if ($images) ref_register($compKey, ['image_file' => 'images/'. $images[0]['id'], 'state' => 'candidate', 'chat_id' => $chatId, 'prompt' => sstr($chat['message'] ?? '') /* orchStringStrict */, 'ratio' => sstr(/* orchStringStrict */ $tpl['ratio'] ?? ''), 'touch' => sstr(/* orchStringStrict */ $touch['name'] ?? ''), 'size' => $tpl ? $tpl['width']. 'x'. $tpl['height'] : '', 'name' => '', 'created_at' => date('Y-m-d H:i:s'), 'meta' => new stdClass()]);
$imagesJson = $images ? json_encode($images, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) /* orchEncodeIdSafe */ : null;
if ($images && $imagesJson === false) logmsg("chat $chatId images encode failed stage=single"); /* orchImagesEncodeLog: a failed encode was stored as a non-string value and the collected images were dropped with no trace */
update_chat($chatId, ['state' => 'done', 'answer' => $answer, 'task_id' => $allTaskIds[0] ?? null,
'images' => $imagesJson]);
} else {
// Integration: Kaori's role — organize conclusions, majority/minority, landing point.
update_chat($chatId, ['state' => 'integrating']);
$all = '';
foreach ($claims as $n => $c) $all.= "\n--- \u{3010}{$n}\u{3011}視点の最終主張 ---\n". mb_substr($c, 0, 4000). "\n";
$prompt = "議題: {$topic}\n"
. "あなたは\u{3010}統合\u{3011}視点です。香里の統合役として、MAGIの議論結果を統合して質問に回答してください。\n\n"
. "質問:\n{$context}\n\n"
. "各視点の最終主張:{$all}\n"
. "指示: 一致点と割れた点（票数）を整理し、少数意見の懸念を残しつつ、誰も損をしない落としどころで結論を出すこと。"
. "回答は結論先行で簡潔に。議論過程の説明は最小限とし、回答そのものを書くこと。{$plan['cap']}字以内。";
$fid = daemon_enqueue($prompt, 6);
if ($fid === null) { logmsg("chat $chatId enqueue failed stage=integration outcome=" . ($GLOBALS['orchEnqueueOutcome'] ?? 'unknown') . ' attempts=' . ($GLOBALS['orchEnqueueAttempts'] ?? 0)); /* orchEnqueueIntegrationFailLog: both wrapper outcomes reached this caller as the same null and were thrown as the same exception as at the round call site, so the chat error log named neither the cause nor that the integration task's enqueue was the one that failed; the exception message, and the user-visible error text built from it, are unchanged */ throw new RuntimeException('デーモン接続失敗'); }
$allTaskIds[] = $fid;
$taskIdsJsonF = json_encode($allTaskIds);
if ($taskIdsJsonF === false) logmsg("chat $chatId task_ids encode failed stage=integration"); /* orchTaskIdsEncodeLog */
update_chat($chatId, ['task_id' => $fid, 'task_ids' => $taskIdsJsonF]);
logmsg("chat $chatId integration task $fid");
try { $rows = wait_tasks([$fid]); } catch (Throwable $we) { logmsg("chat $chatId wait failed stage=integration outcome=" . ($GLOBALS['orchWaitOutcome'] ?? 'unknown') . ' elapsed=' . ($GLOBALS['orchWaitElapsed'] ?? 0) . ' pending=' . (!empty($GLOBALS['orchWaitPending']) && is_array($GLOBALS['orchWaitPending']) ? implode(',', $GLOBALS['orchWaitPending']) : 'none')); /* orchWaitIntegrationFailLog: the integration wait had the same invisibility as the round wait; the same exception is rethrown unchanged */ throw $we; }
$taskRowsAll = array_merge($taskRowsAll, array_values($rows));
$answer = sstr($rows[$fid]['result'] ?? ''); /* orchStringStrict */
$images = collect_chat_images($taskRowsAll, array_merge([$answer], array_values($claims)));
if ($images) $answer = ''; // Mori: picture only, no explanation/proposal
if ($images) ref_register($compKey, ['image_file' => 'images/'. $images[0]['id'], 'state' => 'candidate', 'chat_id' => $chatId, 'prompt' => sstr($chat['message'] ?? '') /* orchStringStrict */, 'ratio' => sstr(/* orchStringStrict */ $tpl['ratio'] ?? ''), 'touch' => sstr(/* orchStringStrict */ $touch['name'] ?? ''), 'size' => $tpl ? $tpl['width']. 'x'. $tpl['height'] : '', 'name' => '', 'created_at' => date('Y-m-d H:i:s'), 'meta' => new stdClass()]);
$imagesJsonM = $images ? json_encode($images, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) /* orchEncodeIdSafe */ : null;
if ($images && $imagesJsonM === false) logmsg("chat $chatId images encode failed stage=multi"); /* orchImagesEncodeLog */
update_chat($chatId, ['state' => 'done', 'answer' => $answer,
'images' => $imagesJsonM]);
}
logmsg("chat $chatId done");
} catch (Throwable $e) {
logmsg("chat $chatId error: ". $e->getMessage());
try { update_chat($chatId, ['state' => 'error', 'error_text' => '回答を中止しました: '. $e->getMessage()]);} catch (Throwable $ignored) { logmsg("chat $chatId error state write failed class=". get_class($ignored)); } /* orchErrorStateWriteLog: if the error-state write itself fails, the chat is stuck non-terminal with no trace of the write failure */
exit(1);
}
