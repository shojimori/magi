<?php
declare(strict_types=1);

/*
 * MAGI MCP dedicated API — daemon side (Phase 1A: read-only public set)
 *
 * This is the ONLY counterpart the MCP server (container magi-mcp-server)
 * may talk to (MAGI deliberation 2026-12-15, magi-mcp-mugi-coupling).
 * It runs as a daemon-side component under PHP/app (systemd:
 * magi-mcp-api.service, 127.0.0.1:4521) with the daemon's secrets and
 * state (/etc/magi, /var/magi), following the established pattern of
 * daemon-side auxiliaries (kaori-health, shiori-worker). The
 * codex-coproc daemon's WebSocket loop is WebUI-specific and is not
 * used as the MCP reception path.
 *
 * Rules enforced here, daemon-side:
 *   - The published set is an explicit registry (MAGI_MCP_REGISTRY_DB):
 *     only documents an operator registered with mcp-admin.php are
 *     served, snapshotted at registration. Unregistered / revoked /
 *     nonexistent ids are indistinguishable ("not_found"). Nothing
 *     internal and nothing closed (content or existence) is in the
 *     registry's reach: this API never opens the queue DB, the WebUI
 *     DB, or worker state.
 *   - Clients are pre-registered MCP-specific credentials
 *     (/etc/magi/mcp-clients.json, bcrypt hashes). Worker capability
 *     tokens are never reused. Effective permissions are the
 *     intersection of subject ∩ client ∩ tool ∩ publication scope ∩
 *     phase; Phase 1A grants at most identity/read. Any undetermined
 *     condition denies (fail-closed). Even Mori gets no closed data
 *     through this path.
 *   - The fixed tool<->operation map below is authoritative; the MCP
 *     server's self-report is never trusted. Tool definitions are
 *     verified against the signed repository manifest on every call:
 *     a signature or hash mismatch is a trust-base anomaly and stops
 *     the whole coupling (integrity stop) until an operator clears it.
 *   - Audit is authoritative here (append-only JSONL, structured, no
 *     raw tokens and no document bodies). If the audit cannot be
 *     written, nothing is served.
 *   - Emergency stop is independent of the MCP server: a stop file
 *     (mcp-admin.php stop) refuses everything, survives restarts, and
 *     is lifted only by an explicit operator action.
 *
 * The link from the MCP server is itself authenticated with a link
 * secret (header X-Magi-Mcp-Link, value in /etc/magi, mounted
 * read-only into the container). This is the fake-key pattern: the
 * MCP server never holds client-registry or document data.
 */

require_once dirname(__DIR__) . '/paths.php';

date_default_timezone_set('Asia/Tokyo');

/** Fixed tool <-> permission/operation map (authoritative, daemon-side). */
const MCP_TOOL_MAP = [
    'service_info' => ['permission' => 'identity', 'op' => 'service_info'],
    'my_access' => ['permission' => 'identity', 'op' => 'my_access'],
    'list_documents' => ['permission' => 'read', 'op' => 'list_documents'],
    'get_document' => ['permission' => 'read', 'op' => 'get_document'],
];
const MCP_PHASE_PERMISSIONS = ['identity', 'read'];
const MCP_PHASE = '1A';

function mcp_env(string $name, string $default): string
{
    $v = getenv($name);
    return is_string($v) && $v !== '' ? $v : $default;
}

function mcp_clients_file(): string
{
    return mcp_env('MCP_API_CLIENTS', MAGI_MCP_CLIENTS_FILE);
}
function mcp_link_secret_file(): string
{
    return mcp_env('MCP_API_LINK_SECRET', MAGI_MCP_LINK_SECRET);
}
function mcp_registry_db(): string
{
    return mcp_env('MCP_API_REGISTRY_DB', MAGI_MCP_REGISTRY_DB);
}
function mcp_audit_log(): string
{
    return mcp_env('MCP_API_AUDIT', MAGI_MCP_AUDIT_LOG);
}
function mcp_state_dir(): string
{
    return mcp_env('MCP_API_STATE_DIR', MAGI_MCP_STATE_DIR);
}
function mcp_manifest_dir(): string
{
    return mcp_env('MCP_API_MANIFEST_DIR', MAGI_ROOT . '/MCP');
}
function mcp_stop_file(): string
{
    return mcp_state_dir() . '/stop.json';
}
function mcp_integrity_stop_file(): string
{
    return mcp_state_dir() . '/integrity-stop.json';
}

/** Append one structured audit record. False when the audit cannot be written. */
function mcp_audit(array $rec): bool
{
    $rec = ['ts' => date('Y-m-d\TH:i:sP')] + $rec;
    $line = json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($line === false) {
        return false;
    }
    $dir = dirname(mcp_audit_log());
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    return @file_put_contents(mcp_audit_log(), $line . "\n", FILE_APPEND | LOCK_EX) !== false;
}

function mcp_respond(array $out): void
{
    header('Content-Type: application/json');
    echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/**
 * Verify the signed repository manifest and the hash the MCP server
 * presented. Returns true when the trust base is intact.
 */
function mcp_manifest_intact(string $presentedHash): bool
{
    $dir = mcp_manifest_dir();
    $manifestRaw = @file_get_contents($dir . '/manifest.json');
    $sigRaw = @file_get_contents($dir . '/manifest.sig');
    $pubRaw = @file_get_contents($dir . '/manifest.pub');
    if ($manifestRaw === false || $sigRaw === false || $pubRaw === false) {
        return false;
    }
    if (!hash_equals(hash('sha256', $manifestRaw), $presentedHash)) {
        return false;
    }
    $pub = openssl_pkey_get_public($pubRaw);
    if ($pub === false) {
        return false;
    }
    $sig = base64_decode(trim($sigRaw), true);
    return $sig !== false && openssl_verify($manifestRaw, $sig, $pub, OPENSSL_ALGO_SHA256) === 1;
}

function mcp_set_integrity_stop(string $reason): void
{
    $dir = mcp_state_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    @file_put_contents(
        mcp_integrity_stop_file(),
        json_encode(['reason' => $reason, 'at' => date('Y-m-d\TH:i:sP')], JSON_UNESCAPED_SLASHES) . "\n",
        LOCK_EX
    );
}

/** Load the client registry. Returns the clients map (possibly empty). */
function mcp_clients(): array
{
    $raw = @file_get_contents(mcp_clients_file());
    if ($raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['clients']) || !is_array($data['clients'])) {
        return [];
    }
    return $data['clients'];
}

/**
 * Verify a client credential. Returns [clientRow, effectivePermissions]
 * or null. Effective permissions = client permissions ∩ phase.
 */
function mcp_verify_client(string $clientId, string $secret): ?array
{
    $clients = mcp_clients();
    $row = $clients[$clientId] ?? null;
    if (!is_array($row) || empty($row['enabled'])) {
        return null;
    }
    $hash = $row['secret_hash'] ?? '';
    if (!is_string($hash) || $hash === '' || !password_verify($secret, $hash)) {
        return null;
    }
    $perms = array_values(array_intersect((array)($row['permissions'] ?? []), MCP_PHASE_PERMISSIONS));
    return [$row, $perms];
}

function mcp_registry(): ?PDO
{
    $path = mcp_registry_db();
    if (!is_file($path)) {
        return null;
    }
    try {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    } catch (Throwable) {
        return null;
    }
}

// ---------------------------------------------------------------------------
// Request handling (PHP built-in server router).
// ---------------------------------------------------------------------------

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    mcp_respond(['ok' => false, 'error' => 'method_not_allowed']);
    return;
}

$raw = file_get_contents('php://input');
$req = $raw !== false && $raw !== '' ? json_decode($raw, true) : null;
if (!is_array($req)) {
    http_response_code(400);
    mcp_respond(['ok' => false, 'error' => 'bad_request']);
    return;
}

$op = (string)($req['op'] ?? '');
$clientId = (string)($req['client_id'] ?? '');

// 1) Link authentication: only the genuine MCP server may call this API.
$linkSecretRaw = @file_get_contents(mcp_link_secret_file());
$linkSecret = $linkSecretRaw === false ? '' : trim($linkSecretRaw);
$presentedLink = (string)($_SERVER['HTTP_X_MAGI_MCP_LINK'] ?? '');
if ($linkSecret === '' || !hash_equals($linkSecret, $presentedLink)) {
    http_response_code(403);
    mcp_audit(['event' => 'link_denied', 'op' => $op, 'client_id' => $clientId]);
    mcp_respond(['ok' => false, 'error' => 'forbidden']);
    return;
}

// 2) Trust base: signed manifest must be intact and match the hash the
//    MCP server presented. A mismatch stops the whole coupling.
$presentedHash = (string)($_SERVER['HTTP_X_MAGI_MCP_MANIFEST'] ?? '');
if (!mcp_manifest_intact($presentedHash)) {
    mcp_set_integrity_stop('manifest_mismatch');
    mcp_audit(['event' => 'integrity_stop', 'op' => $op, 'client_id' => $clientId, 'reason' => 'manifest_mismatch']);
    mcp_respond(['ok' => false, 'error' => 'integrity_stop']);
    return;
}

// 3) Stops. Integrity stop first (it also blocks after an admin resume).
if (is_file(mcp_integrity_stop_file())) {
    mcp_audit(['event' => 'refused_integrity_stop', 'op' => $op, 'client_id' => $clientId]);
    mcp_respond(['ok' => false, 'error' => 'integrity_stop']);
    return;
}
if (is_file(mcp_stop_file())) {
    mcp_audit(['event' => 'refused_stopped', 'op' => $op, 'client_id' => $clientId]);
    mcp_respond(['ok' => false, 'error' => 'stopped']);
    return;
}

// 4) Client authentication (fail-closed on any undetermined condition).
$secret = (string)($req['secret'] ?? '');
$verified = $clientId !== '' ? mcp_verify_client($clientId, $secret) : null;
if ($verified === null) {
    if (!mcp_audit(['event' => 'auth_denied', 'op' => $op, 'client_id' => $clientId])) {
        mcp_respond(['ok' => false, 'error' => 'audit_unavailable']);
        return;
    }
    mcp_respond(['ok' => false, 'error' => 'unauthorized']);
    return;
}
[$clientRow, $effectivePerms] = $verified;
$subject = (string)($clientRow['subject'] ?? '');

// Audit-first helper: an operation is served only if its audit record
// could be written.
$serve = function (array $auditRec, array $response): void {
    if (!mcp_audit($auditRec)) {
        mcp_respond(['ok' => false, 'error' => 'audit_unavailable']);
        return;
    }
    mcp_respond($response);
};

switch ($op) {
    case 'authorize':
        $serve(
            ['event' => 'authorize', 'client_id' => $clientId, 'subject' => $subject, 'action' => (string)($req['action'] ?? ''), 'result' => 'ok'],
            ['ok' => true, 'subject' => $subject, 'permissions' => $effectivePerms]
        );
        return;

    case 'tools_list':
        $names = [];
        foreach (MCP_TOOL_MAP as $name => $def) {
            if (in_array($def['permission'], $effectivePerms, true)) {
                $names[] = $name;
            }
        }
        $serve(
            ['event' => 'tools_list', 'client_id' => $clientId, 'subject' => $subject, 'result' => 'ok', 'tools' => $names],
            ['ok' => true, 'tools' => $names]
        );
        return;

    case 'tool_call':
        $tool = (string)($req['tool'] ?? '');
        $args = isset($req['arguments']) && is_array($req['arguments']) ? $req['arguments'] : [];
        $map = MCP_TOOL_MAP[$tool] ?? null;
        if ($map === null || !in_array($map['permission'], $effectivePerms, true)) {
            $serve(
                ['event' => 'tool_denied', 'client_id' => $clientId, 'subject' => $subject, 'tool' => $tool, 'result' => 'denied'],
                ['ok' => false, 'error' => 'unauthorized']
            );
            return;
        }
        $operation = $map['op'];
        if ($operation === 'service_info') {
            $text = json_encode([
                'name' => 'magi-mcp',
                'phase' => MCP_PHASE,
                'access' => 'read-only',
                'scope' => 'registered public documents only',
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $serve(
                ['event' => 'tool_call', 'client_id' => $clientId, 'subject' => $subject, 'tool' => $tool, 'result' => 'ok'],
                ['ok' => true, 'text' => $text]
            );
            return;
        }
        if ($operation === 'my_access') {
            $text = json_encode([
                'subject' => $subject,
                'client_id' => $clientId,
                'permissions' => $effectivePerms,
                'phase' => MCP_PHASE,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $serve(
                ['event' => 'tool_call', 'client_id' => $clientId, 'subject' => $subject, 'tool' => $tool, 'result' => 'ok'],
                ['ok' => true, 'text' => $text]
            );
            return;
        }
        if ($operation === 'list_documents') {
            $pdo = mcp_registry();
            if ($pdo === null) {
                $serve(
                    ['event' => 'tool_call', 'client_id' => $clientId, 'subject' => $subject, 'tool' => $tool, 'result' => 'error', 'reason' => 'registry_unavailable'],
                    ['ok' => false, 'error' => 'internal']
                );
                return;
            }
            $rows = $pdo->query("SELECT id, type, title FROM documents WHERE status = 'active' AND listable = 1 ORDER BY id")
                ->fetchAll(PDO::FETCH_ASSOC);
            $text = json_encode(['documents' => $rows], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $serve(
                ['event' => 'tool_call', 'client_id' => $clientId, 'subject' => $subject, 'tool' => $tool, 'result' => 'ok', 'count' => count($rows)],
                ['ok' => true, 'text' => $text]
            );
            return;
        }
        if ($operation === 'get_document') {
            $docId = $args['id'] ?? null;
            if (!is_string($docId) || $docId === '') {
                $serve(
                    ['event' => 'tool_call', 'client_id' => $clientId, 'subject' => $subject, 'tool' => $tool, 'result' => 'invalid_params'],
                    ['ok' => false, 'error' => 'invalid_params']
                );
                return;
            }
            $pdo = mcp_registry();
            if ($pdo === null) {
                $serve(
                    ['event' => 'tool_call', 'client_id' => $clientId, 'subject' => $subject, 'tool' => $tool, 'result' => 'error', 'reason' => 'registry_unavailable'],
                    ['ok' => false, 'error' => 'internal']
                );
                return;
            }
            $stmt = $pdo->prepare("SELECT id, type, title, content FROM documents WHERE id = :id AND status = 'active'");
            $stmt->execute([':id' => $docId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                // Unregistered, revoked, and nonexistent are indistinguishable.
                $serve(
                    ['event' => 'tool_call', 'client_id' => $clientId, 'subject' => $subject, 'tool' => $tool, 'doc_id' => $docId, 'result' => 'not_found'],
                    ['ok' => false, 'error' => 'not_found']
                );
                return;
            }
            $text = json_encode([
                'id' => $row['id'],
                'type' => $row['type'],
                'title' => $row['title'],
                'content' => $row['content'],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $serve(
                ['event' => 'tool_call', 'client_id' => $clientId, 'subject' => $subject, 'tool' => $tool, 'doc_id' => $docId, 'result' => 'ok'],
                ['ok' => true, 'text' => $text]
            );
            return;
        }
        // Fixed map and operations are defined together above; reaching
        // here means the map names an unimplemented operation: deny.
        $serve(
            ['event' => 'tool_denied', 'client_id' => $clientId, 'subject' => $subject, 'tool' => $tool, 'result' => 'denied'],
            ['ok' => false, 'error' => 'unauthorized']
        );
        return;

    default:
        $serve(
            ['event' => 'op_denied', 'client_id' => $clientId, 'subject' => $subject, 'op' => $op, 'result' => 'denied'],
            ['ok' => false, 'error' => 'unauthorized']
        );
        return;
}
