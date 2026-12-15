<?php
declare(strict_types=1);

/*
 * MAGI MCP server — Phase 1A (read-only, public information only)
 *
 * Model Context Protocol server over HTTP (JSON-RPC 2.0), shaped after
 * the Streamable HTTP transport:
 *   POST /   JSON-RPC request or notification
 *   GET  /   405 (this server offers no server-initiated stream)
 *
 * Coupling (MAGI deliberation 2026-12-15, magi-mcp-mugi-coupling;
 * Mori's explicit go-ahead for Phase 1A read-only public access):
 *   - This server holds NO data. Every authorization decision and every
 *     tool execution happens on the daemon side, in the dedicated MCP
 *     API (PHP/app/mcp-api.php). The daemon side composes the published
 *     set (explicitly registered, approved public documents only) and
 *     hands over nothing else. Default is deny.
 *   - The only tools are the Phase 1A set: service_info / my_access
 *     (identity) and list_documents / get_document (read). There is no
 *     write path, no search, and no route to internal or closed data.
 *   - Clients authenticate with a pre-registered MCP-specific
 *     credential (Authorization: Bearer <client_id>.<secret>). The
 *     credential registry lives on the daemon side (/etc/magi); this
 *     server only forwards it for verification, over a loopback link
 *     that is itself authenticated by a link secret.
 *   - Tool definitions are canonical in this repository. At every
 *     request this server verifies its own definitions against the
 *     signed manifest (MCP/manifest.json + manifest.sig, RSA signature
 *     verified with MCP/manifest.pub; the signing key lives outside
 *     this container in /etc/magi). On any mismatch it refuses to
 *     serve. The daemon API independently verifies the same manifest
 *     and stops the whole coupling on a trust-base anomaly.
 *
 * Permanently out of scope (MAGI MCP design deliberation): admin
 * operations, automatic merge/push/deploy, arbitrary shell execution,
 * and releasing the credit safe-stop.
 */

const SERVER_NAME = 'magi-mcp';
const SERVER_VERSION = '0.2.0';
const PROTOCOL_VERSION = '2025-03-26';
const SUPPORTED_PROTOCOLS = ['2024-11-05', '2025-03-26', '2025-06-18'];

/** Phase 1A tools: read-only. Definitions here are the canonical source. */
function mcp_tools(): array
{
    return [
        [
            'name' => 'service_info',
            'description' => 'Return basic information about this MCP server and its access phase.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new stdClass(),
                'additionalProperties' => false,
            ],
        ],
        [
            'name' => 'my_access',
            'description' => 'Return the authenticated subject and the effective permissions of this connection.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new stdClass(),
                'additionalProperties' => false,
            ],
        ],
        [
            'name' => 'list_documents',
            'description' => 'List the public documents that are registered for external provision (id, type, title).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new stdClass(),
                'additionalProperties' => false,
            ],
        ],
        [
            'name' => 'get_document',
            'description' => 'Fetch one registered public document by its id.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string', 'description' => 'Document id, as returned by list_documents.'],
                ],
                'required' => ['id'],
                'additionalProperties' => false,
            ],
        ],
    ];
}

/** No prompts are offered in Phase 1A. */
function mcp_prompts(): array
{
    return [];
}

/**
 * Canonical hash of one tool/prompt definition. Shared by the manifest
 * builder (MCP/build-manifest.php) and the runtime self-check below:
 * both sides must produce identical hashes for identical definitions.
 */
function mcp_def_hash(array $def): string
{
    $round = json_decode(json_encode($def, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), true);
    $canon = mcp_canon($round);
    return hash('sha256', json_encode($canon, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

function mcp_canon(mixed $v): mixed
{
    if (is_array($v)) {
        if (!array_is_list($v)) {
            ksort($v);
        }
        return array_map('mcp_canon', $v);
    }
    return $v;
}

/**
 * Verify the signed manifest against this file's own definitions.
 * Returns [ok, manifestHash, errorMessage].
 */
function mcp_manifest_verify(): array
{
    $dir = __DIR__;
    $manifestRaw = @file_get_contents($dir . '/manifest.json');
    $sigRaw = @file_get_contents($dir . '/manifest.sig');
    $pubRaw = @file_get_contents($dir . '/manifest.pub');
    if ($manifestRaw === false || $sigRaw === false || $pubRaw === false) {
        return [false, '', 'manifest files missing'];
    }
    $manifestHash = hash('sha256', $manifestRaw);
    $pub = openssl_pkey_get_public($pubRaw);
    if ($pub === false) {
        return [false, $manifestHash, 'manifest public key unreadable'];
    }
    $sig = base64_decode(trim($sigRaw), true);
    if ($sig === false || openssl_verify($manifestRaw, $sig, $pub, OPENSSL_ALGO_SHA256) !== 1) {
        return [false, $manifestHash, 'manifest signature invalid'];
    }
    $manifest = json_decode($manifestRaw, true);
    if (!is_array($manifest) || !isset($manifest['tools']) || !is_array($manifest['tools'])) {
        return [false, $manifestHash, 'manifest malformed'];
    }
    foreach (mcp_tools() as $tool) {
        $expect = $manifest['tools'][$tool['name']] ?? null;
        if (!is_string($expect) || !hash_equals($expect, mcp_def_hash($tool))) {
            return [false, $manifestHash, 'tool definition mismatch: ' . $tool['name']];
        }
    }
    if (count($manifest['tools']) !== count(mcp_tools())) {
        return [false, $manifestHash, 'tool set differs from manifest'];
    }
    if (($manifest['prompts'] ?? []) !== []) {
        return [false, $manifestHash, 'manifest lists prompts but Phase 1A offers none'];
    }
    return [true, $manifestHash, ''];
}

function mcp_api_url(): string
{
    $u = getenv('MCP_API_URL');
    return is_string($u) && $u !== '' ? $u : 'http://host.docker.internal:4521/';
}

function mcp_link_secret(): string
{
    $f = getenv('MCP_LINK_SECRET_FILE');
    $path = is_string($f) && $f !== '' ? $f : '/run/secrets/mcp-link-secret';
    $raw = @file_get_contents($path);
    return $raw === false ? '' : trim($raw);
}

/**
 * Call the daemon-side MCP API. Returns the decoded response array, or
 * null on transport failure.
 */
function mcp_api_call(array $payload, string $manifestHash): ?array
{
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($body === false) {
        return null;
    }
    $headers = "Content-Type: application/json\r\n"
        . 'X-Magi-Mcp-Link: ' . mcp_link_secret() . "\r\n"
        . 'X-Magi-Mcp-Manifest: ' . $manifestHash . "\r\n";
    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => $headers,
            'content' => $body,
            'timeout' => 10,
            'ignore_errors' => true,
        ],
    ]);
    $resp = @file_get_contents(mcp_api_url(), false, $ctx);
    if ($resp === false || $resp === '') {
        return null;
    }
    $decoded = json_decode($resp, true);
    return is_array($decoded) ? $decoded : null;
}

/** Extract [client_id, secret] from the Authorization header, or null. */
function mcp_client_credential(): ?array
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($auth) || !preg_match('/^Bearer\s+(\S+)$/', trim($auth), $m)) {
        return null;
    }
    $dot = strpos($m[1], '.');
    if ($dot === false) {
        return null;
    }
    $id = substr($m[1], 0, $dot);
    $secret = substr($m[1], $dot + 1);
    if ($id === '' || $secret === '') {
        return null;
    }
    return [$id, $secret];
}

final class McpError extends Exception
{
    public function __construct(int $code, string $message)
    {
        parent::__construct($message, $code);
    }
}

/** Map a daemon-API error name to a JSON-RPC error (coarse on purpose). */
function mcp_api_error(string $apiError): McpError
{
    return match ($apiError) {
        'unauthorized' => new McpError(-32001, 'Unauthorized.'),
        'stopped' => new McpError(-32002, 'Service stopped.'),
        'integrity_stop' => new McpError(-32003, 'Service stopped (integrity).'),
        'audit_unavailable' => new McpError(-32004, 'Service unavailable.'),
        default => new McpError(-32603, 'Internal error.'),
    };
}

function mcp_handle(array $msg, string $manifestHash): ?array
{
    $isNotification = !array_key_exists('id', $msg);
    $id = $msg['id'] ?? null;
    $method = $msg['method'] ?? null;
    $params = isset($msg['params']) && is_array($msg['params']) ? $msg['params'] : [];

    if (!is_string($method)) {
        if ($isNotification) {
            return null;
        }
        return mcp_error($id, -32600, 'Invalid Request: "method" is required.');
    }

    // Notifications never receive a response and trigger no API call.
    if ($isNotification) {
        return null;
    }

    $cred = mcp_client_credential();
    if ($cred === null) {
        return mcp_error($id, -32001, 'Unauthorized.');
    }
    [$clientId, $clientSecret] = $cred;
    $base = ['client_id' => $clientId, 'secret' => $clientSecret];

    try {
        switch ($method) {
            case 'initialize':
                $api = mcp_api_call($base + ['op' => 'authorize', 'action' => 'initialize'], $manifestHash);
                if ($api === null) {
                    throw new McpError(-32603, 'Internal error.');
                }
                if (empty($api['ok'])) {
                    throw mcp_api_error((string)($api['error'] ?? ''));
                }
                $requested = $params['protocolVersion'] ?? null;
                $version = is_string($requested) && in_array($requested, SUPPORTED_PROTOCOLS, true)
                    ? $requested
                    : PROTOCOL_VERSION;
                $result = [
                    'protocolVersion' => $version,
                    'capabilities' => [
                        'tools' => ['listChanged' => false],
                    ],
                    'serverInfo' => [
                        'name' => SERVER_NAME,
                        'version' => SERVER_VERSION,
                    ],
                    'instructions' => 'MAGI MCP Phase 1A. Read-only access to registered public documents only.',
                ];
                break;

            case 'ping':
                $api = mcp_api_call($base + ['op' => 'authorize', 'action' => 'ping'], $manifestHash);
                if ($api === null) {
                    throw new McpError(-32603, 'Internal error.');
                }
                if (empty($api['ok'])) {
                    throw mcp_api_error((string)($api['error'] ?? ''));
                }
                $result = new stdClass();
                break;

            case 'tools/list':
                $api = mcp_api_call($base + ['op' => 'tools_list'], $manifestHash);
                if ($api === null) {
                    throw new McpError(-32603, 'Internal error.');
                }
                if (empty($api['ok'])) {
                    throw mcp_api_error((string)($api['error'] ?? ''));
                }
                $byName = [];
                foreach (mcp_tools() as $tool) {
                    $byName[$tool['name']] = $tool;
                }
                $tools = [];
                foreach ((array)($api['tools'] ?? []) as $name) {
                    if (!isset($byName[$name])) {
                        // The daemon side named a tool this server cannot
                        // define from the signed manifest: refuse.
                        throw new McpError(-32003, 'Service stopped (integrity).');
                    }
                    $tools[] = $byName[$name];
                }
                $result = ['tools' => $tools];
                break;

            case 'tools/call':
                $toolName = $params['name'] ?? null;
                if (!is_string($toolName)) {
                    throw new McpError(-32602, 'Invalid params: "name" (string) is required.');
                }
                $toolArgs = isset($params['arguments']) && is_array($params['arguments'])
                    ? $params['arguments']
                    : [];
                $api = mcp_api_call($base + ['op' => 'tool_call', 'tool' => $toolName, 'arguments' => $toolArgs], $manifestHash);
                if ($api === null) {
                    throw new McpError(-32603, 'Internal error.');
                }
                if (empty($api['ok'])) {
                    $err = (string)($api['error'] ?? '');
                    if ($err === 'not_found') {
                        $result = [
                            'content' => [['type' => 'text', 'text' => 'not found']],
                            'isError' => true,
                        ];
                        break;
                    }
                    if ($err === 'invalid_params') {
                        throw new McpError(-32602, 'Invalid params.');
                    }
                    throw mcp_api_error($err);
                }
                $result = [
                    'content' => [['type' => 'text', 'text' => (string)($api['text'] ?? '')]],
                    'isError' => false,
                ];
                break;

            case 'prompts/list':
                $result = ['prompts' => []];
                break;

            case 'prompts/get':
                throw new McpError(-32601, 'Method not found: no prompts are offered in Phase 1A.');

            default:
                throw new McpError(-32601, 'Method not found: ' . $method);
        }
    } catch (McpError $e) {
        return mcp_error($id, $e->getCode(), $e->getMessage());
    }

    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
}

function mcp_error(mixed $id, int $code, string $message): array
{
    return [
        'jsonrpc' => '2.0',
        'id' => $id,
        'error' => ['code' => $code, 'message' => $message],
    ];
}

// ---------------------------------------------------------------------------
// HTTP entry point (PHP built-in server router). Skipped when this file
// is included from CLI tooling (manifest builder / admin / tests).
// ---------------------------------------------------------------------------

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $httpMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($httpMethod !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        header('Content-Type: application/json');
        echo json_encode(mcp_error(null, -32600, 'Method Not Allowed: use POST with a JSON-RPC body.'));
        return;
    }

    // Fail closed: never serve with definitions that differ from the
    // signed canonical manifest.
    [$manifestOk, $manifestHash, $manifestErr] = mcp_manifest_verify();
    if (!$manifestOk) {
        error_log('magi-mcp: manifest verification failed: ' . $manifestErr);
        http_response_code(503);
        header('Content-Type: application/json');
        echo json_encode(mcp_error(null, -32003, 'Service stopped (integrity).'));
        return;
    }

    $raw = file_get_contents('php://input');
    $decoded = $raw !== false && $raw !== '' ? json_decode($raw, true) : null;

    if (!is_array($decoded)) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(mcp_error(null, -32700, 'Parse error: body must be a JSON-RPC object.'));
        return;
    }

    $isBatch = array_is_list($decoded);
    $messages = $isBatch ? $decoded : [$decoded];

    $responses = [];
    foreach ($messages as $msg) {
        if (!is_array($msg)) {
            $responses[] = mcp_error(null, -32600, 'Invalid Request: each message must be an object.');
            continue;
        }
        $res = mcp_handle($msg, $manifestHash);
        if ($res !== null) {
            $responses[] = $res;
        }
    }

    if ($responses === []) {
        http_response_code(202);
        return;
    }

    header('Content-Type: application/json');
    echo json_encode($isBatch ? $responses : $responses[0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
