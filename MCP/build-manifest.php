<?php
declare(strict_types=1);

/*
 * Build MCP/manifest.json from the canonical definitions in server.php.
 *
 * The manifest is the repository-canonical record of the tool/prompt
 * definitions this server may serve (MAGI deliberation 2026-12-15,
 * 論点7). After rebuilding, sign it with the operator key:
 *   php PHP/app/mcp-admin.php sign-manifest
 * The signing key lives outside the container (/etc/magi); only the
 * public key (MCP/manifest.pub) and the signature ship with the code.
 *
 * Usage: php MCP/build-manifest.php
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

require_once __DIR__ . '/server.php';

$tools = [];
foreach (mcp_tools() as $tool) {
    $tools[$tool['name']] = mcp_def_hash($tool);
}
ksort($tools);

$manifest = [
    'format' => 1,
    'server' => ['name' => SERVER_NAME, 'version' => SERVER_VERSION],
    'tools' => $tools,
    'prompts' => new stdClass(),
];

$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
$path = __DIR__ . '/manifest.json';
if (file_put_contents($path, $json) === false) {
    fwrite(STDERR, "cannot write $path\n");
    exit(1);
}
echo "wrote $path (sha256 " . hash('sha256', $json) . ")\n";
echo "next: php PHP/app/mcp-admin.php sign-manifest\n";
