<?php
declare(strict_types=1);

/*
 * MAGI MCP server — scaffold (雛形)
 *
 * Minimal Model Context Protocol server over HTTP (JSON-RPC 2.0),
 * shaped after the Streamable HTTP transport:
 *   POST /   JSON-RPC request or notification
 *   GET  /   405 (this scaffold offers no server-initiated stream)
 *
 * Implemented methods:
 *   initialize, ping, tools/list, tools/call, prompts/list, prompts/get
 *
 * SCOPE (scaffold phase, Mori 2026-12-15):
 *   - Standalone. NOT connected to the MUGI WebUI, the task queue,
 *     or any real data, settings, or credentials. Do not wire it into
 *     the WebUI; integration is a separate, future decision.
 *   - Tools are harmless templates only (server_info / now / echo).
 *   - No authentication yet. The container binds to 127.0.0.1 only;
 *     the sole external path is the nginx vhost for this hostname.
 *   - Permanently out of scope (MAGI MCP design deliberation):
 *     admin operations, automatic merge/push/deploy, arbitrary shell
 *     execution, and releasing the credit safe-stop.
 */

const SERVER_NAME = 'magi-mcp-scaffold';
const SERVER_VERSION = '0.1.0';
const PROTOCOL_VERSION = '2025-03-26';
const SUPPORTED_PROTOCOLS = ['2024-11-05', '2025-03-26', '2025-06-18'];

/** Template tools: harmless, read-only, no external state. */
function mcp_tools(): array
{
    return [
        [
            'name' => 'server_info',
            'description' => 'Return basic information about this MCP server scaffold.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new stdClass(),
                'additionalProperties' => false,
            ],
        ],
        [
            'name' => 'now',
            'description' => 'Return the current time (UTC and Asia/Tokyo) as seen by the server.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new stdClass(),
                'additionalProperties' => false,
            ],
        ],
        [
            'name' => 'echo',
            'description' => 'Return the given text unchanged.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'text' => ['type' => 'string', 'description' => 'Text to echo back.'],
                ],
                'required' => ['text'],
                'additionalProperties' => false,
            ],
        ],
    ];
}

/** Template prompts: static text templates, no data access. */
function mcp_prompts(): array
{
    return [
        [
            'name' => 'greeting',
            'description' => 'A short greeting prompt template.',
            'arguments' => [
                ['name' => 'name', 'description' => 'Name to greet.', 'required' => false],
            ],
        ],
        [
            'name' => 'summarize',
            'description' => 'Ask for a summary of the given text.',
            'arguments' => [
                ['name' => 'text', 'description' => 'Text to summarize.', 'required' => true],
            ],
        ],
    ];
}

function mcp_tool_call(string $name, array $args): array
{
    switch ($name) {
        case 'server_info':
            $info = [
                'name' => SERVER_NAME,
                'version' => SERVER_VERSION,
                'protocolVersion' => PROTOCOL_VERSION,
                'php' => PHP_VERSION,
                'note' => 'Scaffold only: not connected to MUGI, the task queue, or any real data.',
            ];
            return mcp_text_result(json_encode($info, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        case 'now':
            $utc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $jst = $utc->setTimezone(new DateTimeZone('Asia/Tokyo'));
            $text = 'UTC: ' . $utc->format('Y-m-d\TH:i:s\Z')
                . "\n" . 'Asia/Tokyo: ' . $jst->format('Y-m-d H:i:s P');
            return mcp_text_result($text);

        case 'echo':
            if (!isset($args['text']) || !is_string($args['text'])) {
                throw new McpError(-32602, 'Invalid params: "text" (string) is required.');
            }
            return mcp_text_result($args['text']);

        default:
            throw new McpError(-32602, 'Unknown tool: ' . $name);
    }
}

function mcp_prompt_get(string $name, array $args): array
{
    switch ($name) {
        case 'greeting':
            $who = isset($args['name']) && is_string($args['name']) && $args['name'] !== ''
                ? $args['name']
                : 'there';
            return [
                'description' => 'A short greeting prompt template.',
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => [
                            'type' => 'text',
                            'text' => 'Hello, ' . $who . '. Please introduce yourself briefly.',
                        ],
                    ],
                ],
            ];

        case 'summarize':
            if (!isset($args['text']) || !is_string($args['text']) || $args['text'] === '') {
                throw new McpError(-32602, 'Invalid params: "text" (string) is required.');
            }
            return [
                'description' => 'Ask for a summary of the given text.',
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => [
                            'type' => 'text',
                            'text' => "Summarize the following text in a few bullet points.\n\n" . $args['text'],
                        ],
                    ],
                ],
            ];

        default:
            throw new McpError(-32602, 'Unknown prompt: ' . $name);
    }
}

function mcp_text_result(string $text): array
{
    return [
        'content' => [
            ['type' => 'text', 'text' => $text],
        ],
        'isError' => false,
    ];
}

final class McpError extends Exception
{
    public function __construct(int $code, string $message)
    {
        parent::__construct($message, $code);
    }
}

/**
 * Handle one JSON-RPC message.
 * Returns the response array, or null for notifications (no response).
 */
function mcp_handle(array $msg): ?array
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

    // Notifications never receive a response.
    if ($isNotification) {
        return null;
    }

    try {
        switch ($method) {
            case 'initialize':
                $requested = $params['protocolVersion'] ?? null;
                $version = is_string($requested) && in_array($requested, SUPPORTED_PROTOCOLS, true)
                    ? $requested
                    : PROTOCOL_VERSION;
                $result = [
                    'protocolVersion' => $version,
                    'capabilities' => [
                        'tools' => ['listChanged' => false],
                        'prompts' => ['listChanged' => false],
                    ],
                    'serverInfo' => [
                        'name' => SERVER_NAME,
                        'version' => SERVER_VERSION,
                    ],
                    'instructions' => 'MAGI MCP scaffold. Harmless template tools only; '
                        . 'not connected to MUGI or any real data.',
                ];
                break;

            case 'ping':
                $result = new stdClass();
                break;

            case 'tools/list':
                $result = ['tools' => mcp_tools()];
                break;

            case 'tools/call':
                $toolName = $params['name'] ?? null;
                if (!is_string($toolName)) {
                    throw new McpError(-32602, 'Invalid params: "name" (string) is required.');
                }
                $toolArgs = isset($params['arguments']) && is_array($params['arguments'])
                    ? $params['arguments']
                    : [];
                $result = mcp_tool_call($toolName, $toolArgs);
                break;

            case 'prompts/list':
                $result = ['prompts' => mcp_prompts()];
                break;

            case 'prompts/get':
                $promptName = $params['name'] ?? null;
                if (!is_string($promptName)) {
                    throw new McpError(-32602, 'Invalid params: "name" (string) is required.');
                }
                $promptArgs = isset($params['arguments']) && is_array($params['arguments'])
                    ? $params['arguments']
                    : [];
                $result = mcp_prompt_get($promptName, $promptArgs);
                break;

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
// HTTP entry point (PHP built-in server router).
// ---------------------------------------------------------------------------

$httpMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($httpMethod !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: application/json');
    echo json_encode(mcp_error(null, -32600, 'Method Not Allowed: use POST with a JSON-RPC body.'));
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

// Batch (JSON array of messages) or a single message.
$isBatch = array_is_list($decoded);
$messages = $isBatch ? $decoded : [$decoded];

$responses = [];
foreach ($messages as $msg) {
    if (!is_array($msg)) {
        $responses[] = mcp_error(null, -32600, 'Invalid Request: each message must be an object.');
        continue;
    }
    $res = mcp_handle($msg);
    if ($res !== null) {
        $responses[] = $res;
    }
}

if ($responses === []) {
    // Notification(s) only: accepted, no body.
    http_response_code(202);
    return;
}

header('Content-Type: application/json');
echo json_encode($isBatch ? $responses : $responses[0], JSON_UNESCAPED_SLASHES);
