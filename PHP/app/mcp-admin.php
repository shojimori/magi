<?php
declare(strict_types=1);

/*
 * MAGI MCP administration CLI — operator only (Phase 1A)
 *
 * The only management path for the MCP coupling: client credentials,
 * the public-document registry, the manifest signature, and the
 * emergency stop. There is deliberately no management surface in the
 * MCP server or the API themselves.
 *
 * Usage: php mcp-admin.php <verb> [options]
 *   init                         create registry DB / state dir / clients file
 *   client-add <id> --subject <s> [--permissions identity,read]
 *                                issue a credential; the plaintext is written
 *                                once to /home/muse/.mcp/<id>.cred (0600)
 *                                and never printed or logged
 *   client-list                  ids, subjects, permissions, enabled (no secrets)
 *   client-disable <id> / client-enable <id> / client-remove <id>
 *   register <doc_id> --type <t> --title <t> --source <path> [--unlisted]
 *                                snapshot a document into the public registry
 *   revoke <doc_id>              stop serving a document (immediate)
 *   docs                         registry contents with status
 *   stop [--reason <r>]          emergency stop (survives restarts)
 *   resume                       lift the admin stop (refused while an
 *                                integrity stop is present)
 *   clear-integrity              clear the integrity stop after the trust
 *                                base has been repaired and re-verified
 *   status                       stop state, counts, API reachability
 *   sign-manifest                sign MCP/manifest.json with the operator
 *                                key in /etc/magi (key never leaves it)
 *   verify-manifest              check manifest hashes + signature
 *
 * Writing under /etc/magi requires sudo (the directory is root-owned);
 * run those verbs as: sudo php mcp-admin.php ...
 */

require_once dirname(__DIR__) . '/paths.php';

date_default_timezone_set('Asia/Tokyo');

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

const MCP_DOC_TYPES = ['wiki_article', 'approved_decision', 'approved_deliberation_result', 'synthetic'];
const MCP_CRED_DIR = '/home/muse/.mcp';

function fail(string $msg): never
{
    fwrite(STDERR, "error: $msg\n");
    exit(1);
}

function registry_pdo(bool $create = false): PDO
{
    $path = MAGI_MCP_REGISTRY_DB;
    if (!$create && !is_file($path)) {
        fail('registry DB not found; run init first');
    }
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE IF NOT EXISTS documents (
        id TEXT PRIMARY KEY,
        type TEXT NOT NULL,
        title TEXT NOT NULL,
        content TEXT NOT NULL,
        content_sha256 TEXT NOT NULL,
        listable INTEGER NOT NULL DEFAULT 1,
        status TEXT NOT NULL DEFAULT 'active',
        registered_at TEXT NOT NULL,
        revoked_at TEXT
    )");
    return $pdo;
}


/** When run as root (sudo), hand files the API (user muse) must read back to muse. */
function chown_muse(string $path): void
{
    if (function_exists('posix_getuid') && posix_getuid() === 0 && file_exists($path)) {
        $pw = @posix_getpwnam('muse');
        if (is_array($pw)) {
            @chown($path, $pw['uid']);
        }
    }
}

function clients_load(): array
{
    $raw = @file_get_contents(MAGI_MCP_CLIENTS_FILE);
    if ($raw === false) {
        return ['clients' => []];
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['clients']) || !is_array($data['clients'])) {
        fail('clients file is malformed: ' . MAGI_MCP_CLIENTS_FILE);
    }
    return $data;
}

function clients_save(array $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    $tmp = MAGI_MCP_CLIENTS_FILE . '.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        fail('cannot write clients file (sudo required?): ' . $tmp);
    }
    @chmod($tmp, 0640);
    chown_muse($tmp);
    if (!@rename($tmp, MAGI_MCP_CLIENTS_FILE)) {
        fail('cannot replace clients file: ' . MAGI_MCP_CLIENTS_FILE);
    }
}

function cred_path(string $clientId): string
{
    return MCP_CRED_DIR . '/' . $clientId . '.cred';
}

function parse_opts(array $args): array
{
    $opts = [];
    $pos = [];
    for ($i = 0; $i < count($args); $i++) {
        $a = $args[$i];
        if (str_starts_with($a, '--')) {
            $key = substr($a, 2);
            if ($key === 'unlisted') {
                $opts['unlisted'] = true;
            } else {
                $opts[$key] = $args[$i + 1] ?? null;
                $i++;
            }
        } else {
            $pos[] = $a;
        }
    }
    return [$pos, $opts];
}

$verb = $argv[1] ?? '';
[$pos, $opts] = parse_opts(array_slice($argv, 2));

switch ($verb) {
    case 'init': {
        if (!is_dir(MAGI_MCP_STATE_DIR)) {
            if (!@mkdir(MAGI_MCP_STATE_DIR, 0770, true)) {
                fail('cannot create state dir (sudo?): ' . MAGI_MCP_STATE_DIR);
            }
        }
        registry_pdo(true);
        chown_muse(MAGI_MCP_REGISTRY_DB);
        if (!is_file(MAGI_MCP_CLIENTS_FILE)) {
            clients_save(['clients' => new stdClass()]);
            // clients_save expects the map shape; normalize empty form.
            $raw = file_get_contents(MAGI_MCP_CLIENTS_FILE);
            if (str_contains((string)$raw, '"clients": {}')) {
                // fine as-is
            }
        }
        echo "initialized: registry=" . MAGI_MCP_REGISTRY_DB . " state=" . MAGI_MCP_STATE_DIR . "\n";
        break;
    }

    case 'client-add': {
        $id = $pos[0] ?? '';
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $id)) {
            fail('client id must match [a-z0-9][a-z0-9-]*');
        }
        $subject = $opts['subject'] ?? null;
        if (!is_string($subject) || $subject === '') {
            fail('--subject is required');
        }
        $perms = ['identity', 'read'];
        if (isset($opts['permissions']) && is_string($opts['permissions'])) {
            $perms = array_values(array_filter(array_map('trim', explode(',', $opts['permissions']))));
            $bad = array_diff($perms, ['identity', 'read']);
            if ($bad !== []) {
                fail('Phase 1A permissions are limited to identity,read; got: ' . implode(',', $bad));
            }
        }
        $data = clients_load();
        if (isset($data['clients'][$id])) {
            fail("client already exists: $id (use client-remove first to re-issue)");
        }
        $secret = bin2hex(random_bytes(24));
        $data['clients'][$id] = [
            'secret_hash' => password_hash($secret, PASSWORD_BCRYPT),
            'subject' => $subject,
            'permissions' => $perms,
            'enabled' => true,
            'created_at' => date('Y-m-d\TH:i:sP'),
        ];
        clients_save($data);
        if (!is_dir(MCP_CRED_DIR)) {
            @mkdir(MCP_CRED_DIR, 0700, true);
        }
        $credFile = cred_path($id);
        if (@file_put_contents($credFile, $id . '.' . $secret . "\n", LOCK_EX) === false) {
            fail('cannot write credential file: ' . $credFile);
        }
        @chmod($credFile, 0600);
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $pw = @posix_getpwnam('muse');
            if (is_array($pw)) {
                @chown($credFile, $pw['uid']);
                @chown(MCP_CRED_DIR, $pw['uid']);
            }
        }
        echo "client registered: $id (subject=$subject, permissions=" . implode(',', $perms) . ")\n";
        echo "credential file: $credFile (value not shown)\n";
        break;
    }

    case 'client-list': {
        $data = clients_load();
        foreach ($data['clients'] as $id => $row) {
            echo $id
                . ' subject=' . ($row['subject'] ?? '')
                . ' permissions=' . implode(',', (array)($row['permissions'] ?? []))
                . ' enabled=' . (!empty($row['enabled']) ? 'yes' : 'no')
                . "\n";
        }
        if ($data['clients'] === []) {
            echo "(no clients)\n";
        }
        break;
    }

    case 'client-disable':
    case 'client-enable': {
        $id = $pos[0] ?? '';
        $data = clients_load();
        if (!isset($data['clients'][$id])) {
            fail("unknown client: $id");
        }
        $data['clients'][$id]['enabled'] = $verb === 'client-enable';
        clients_save($data);
        echo "client $id enabled=" . ($verb === 'client-enable' ? 'yes' : 'no') . "\n";
        break;
    }

    case 'client-remove': {
        $id = $pos[0] ?? '';
        $data = clients_load();
        if (!isset($data['clients'][$id])) {
            fail("unknown client: $id");
        }
        unset($data['clients'][$id]);
        clients_save($data);
        @unlink(cred_path($id));
        echo "client removed: $id\n";
        break;
    }

    case 'register': {
        $docId = $pos[0] ?? '';
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,127}$/', $docId)) {
            fail('doc id must match [a-z0-9][a-z0-9-]*');
        }
        $type = $opts['type'] ?? '';
        if (!in_array($type, MCP_DOC_TYPES, true)) {
            fail('--type must be one of: ' . implode(', ', MCP_DOC_TYPES));
        }
        $title = $opts['title'] ?? null;
        $source = $opts['source'] ?? null;
        if (!is_string($title) || $title === '' || !is_string($source) || $source === '') {
            fail('--title and --source are required');
        }
        $content = @file_get_contents($source);
        if ($content === false) {
            fail("cannot read source: $source");
        }
        $pdo = registry_pdo();
        $stmt = $pdo->prepare("INSERT INTO documents (id, type, title, content, content_sha256, listable, status, registered_at, revoked_at)
            VALUES (:id, :type, :title, :content, :sha, :listable, 'active', :at, NULL)
            ON CONFLICT(id) DO UPDATE SET type=excluded.type, title=excluded.title, content=excluded.content,
                content_sha256=excluded.content_sha256, listable=excluded.listable, status='active',
                registered_at=excluded.registered_at, revoked_at=NULL");
        $stmt->execute([
            ':id' => $docId,
            ':type' => $type,
            ':title' => $title,
            ':content' => $content,
            ':sha' => hash('sha256', $content),
            ':listable' => empty($opts['unlisted']) ? 1 : 0,
            ':at' => date('Y-m-d\TH:i:sP'),
        ]);
        chown_muse(MAGI_MCP_REGISTRY_DB);
        echo "registered: $docId type=$type sha256=" . substr(hash('sha256', $content), 0, 12) . "… bytes=" . strlen($content) . "\n";
        break;
    }

    case 'revoke': {
        $docId = $pos[0] ?? '';
        $pdo = registry_pdo();
        $stmt = $pdo->prepare("UPDATE documents SET status='revoked', revoked_at=:at WHERE id=:id AND status='active'");
        $stmt->execute([':at' => date('Y-m-d\TH:i:sP'), ':id' => $docId]);
        if ($stmt->rowCount() === 0) {
            fail("no active document: $docId");
        }
        chown_muse(MAGI_MCP_REGISTRY_DB);
        echo "revoked: $docId\n";
        break;
    }

    case 'docs': {
        $pdo = registry_pdo();
        $rows = $pdo->query('SELECT id, type, title, listable, status, content_sha256, registered_at FROM documents ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            echo $r['id'] . ' type=' . $r['type'] . ' status=' . $r['status']
                . ' listable=' . $r['listable'] . ' sha256=' . substr($r['content_sha256'], 0, 12) . '…'
                . ' title=' . $r['title'] . "\n";
        }
        if ($rows === []) {
            echo "(no documents)\n";
        }
        break;
    }

    case 'stop': {
        if (!is_dir(MAGI_MCP_STATE_DIR)) {
            @mkdir(MAGI_MCP_STATE_DIR, 0770, true);
        }
        $reason = is_string($opts['reason'] ?? null) ? $opts['reason'] : 'operator stop';
        $payload = json_encode(['reason' => $reason, 'at' => date('Y-m-d\TH:i:sP'), 'by' => 'mcp-admin'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        if (@file_put_contents(MAGI_MCP_STATE_DIR . '/stop.json', $payload, LOCK_EX) === false) {
            fail('cannot write stop file (sudo?)');
        }
        echo "stopped: $reason\n";
        break;
    }

    case 'resume': {
        if (is_file(MAGI_MCP_STATE_DIR . '/integrity-stop.json')) {
            fail('integrity stop is present; repair the trust base, run verify-manifest, then clear-integrity first');
        }
        if (!@unlink(MAGI_MCP_STATE_DIR . '/stop.json') && is_file(MAGI_MCP_STATE_DIR . '/stop.json')) {
            fail('cannot remove stop file (sudo?)');
        }
        echo "resumed\n";
        break;
    }

    case 'clear-integrity': {
        if (!@unlink(MAGI_MCP_STATE_DIR . '/integrity-stop.json') && is_file(MAGI_MCP_STATE_DIR . '/integrity-stop.json')) {
            fail('cannot remove integrity stop file (sudo?)');
        }
        echo "integrity stop cleared\n";
        break;
    }

    case 'status': {
        echo 'admin_stop=' . (is_file(MAGI_MCP_STATE_DIR . '/stop.json') ? 'yes' : 'no') . "\n";
        echo 'integrity_stop=' . (is_file(MAGI_MCP_STATE_DIR . '/integrity-stop.json') ? 'yes' : 'no') . "\n";
        $data = clients_load();
        echo 'clients=' . count($data['clients']) . "\n";
        if (is_file(MAGI_MCP_REGISTRY_DB)) {
            $pdo = registry_pdo();
            $n = $pdo->query("SELECT COUNT(*) FROM documents WHERE status='active'")->fetchColumn();
            echo 'active_documents=' . $n . "\n";
        } else {
            echo "active_documents=(no registry)\n";
        }
        $fp = @fsockopen(MAGI_MCP_API_HOST, MAGI_MCP_API_PORT, $errno, $errstr, 2);
        echo 'api=' . MAGI_MCP_API_HOST . ':' . MAGI_MCP_API_PORT . ' ' . ($fp !== false ? 'listening' : 'down') . "\n";
        if ($fp !== false) {
            fclose($fp);
        }
        break;
    }

    case 'sign-manifest': {
        $manifestPath = MAGI_ROOT . '/MCP/manifest.json';
        $raw = @file_get_contents($manifestPath);
        if ($raw === false) {
            fail('manifest.json not found; run MCP/build-manifest.php first');
        }
        $keyRaw = @file_get_contents(MAGI_MCP_MANIFEST_KEY);
        if ($keyRaw === false) {
            fail('manifest signing key not readable: ' . MAGI_MCP_MANIFEST_KEY);
        }
        $key = openssl_pkey_get_private($keyRaw);
        if ($key === false) {
            fail('manifest signing key invalid');
        }
        if (!openssl_sign($raw, $sig, $key, OPENSSL_ALGO_SHA256)) {
            fail('signing failed');
        }
        if (@file_put_contents(MAGI_ROOT . '/MCP/manifest.sig', base64_encode($sig) . "\n", LOCK_EX) === false) {
            fail('cannot write manifest.sig');
        }
        echo "signed: MCP/manifest.sig\n";
        break;
    }

    case 'verify-manifest': {
        require_once MAGI_ROOT . '/MCP/server.php';
        [$ok, $hash, $err] = mcp_manifest_verify();
        echo $ok ? "manifest OK (sha256 $hash)\n" : "manifest NG: $err\n";
        exit($ok ? 0 : 1);
    }

    default:
        fwrite(STDERR, "unknown verb: $verb\n");
        fwrite(STDERR, "verbs: init client-add client-list client-disable client-enable client-remove register revoke docs stop resume clear-integrity status sign-manifest verify-manifest\n");
        exit(1);
}
