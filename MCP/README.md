# MCP server (Phase 1A: read-only public access)

A Model Context Protocol server in PHP, served over HTTP (JSON-RPC
2.0, Streamable HTTP shape), running in the container `magi-mcp-server`
behind the nginx vhost `mcp.mysacca.ai`.

Phase 1A was approved as a MAGI deliberation design (2026-12-15,
`wiki/magi-mcp-mugi-coupling.md`) and explicitly unlocked by Mori:
read-only access to public information only.

## Coupling shape

```
external MCP client
  -> nginx (mcp.mysacca.ai, TLS)
  -> this server (container, 127.0.0.1:4520)          [no data held here]
  -> daemon-side dedicated API (docker bridge gateway
     172.17.0.1:4521, host-internal only; PHP/app/mcp-api.php,
     systemd magi-mcp-api.service)
  -> public registry (daemon side, explicit registration only)
```

- This server holds **no data and no client registry**. Every
  authorization and every tool execution happens in the daemon-side
  API, which composes the published set from an explicit registry
  (default deny). It never opens the task queue, the WebUI DB, or
  worker state; internal and closed information is out of reach by
  construction, for every subject including Mori.
- The link to the API is authenticated by a link secret mounted
  read-only into the container (`/run/secrets/mcp-link-secret`,
  source in `/etc/magi`). Clients use separate pre-registered
  MCP-specific credentials (`Authorization: Bearer
  <client_id>.<secret>`); the registry of bcrypt hashes lives in
  `/etc/magi/mcp-clients.json`. Worker capability tokens are not
  reused. OAuth is the recorded first candidate for a later phase;
  Phase 1A starts with pre-registered credentials because subject
  identification, revocation, scope limitation, and audit are
  equivalent under it.
- Effective permissions = subject ∩ client ∩ tool ∩ publication
  scope ∩ phase. Phase 1A grants at most `identity` / `read`.

## Tools (Phase 1A, read-only)

| tool | permission | notes |
|---|---|---|
| `service_info` | identity | server/phase information |
| `my_access` | identity | subject + effective permissions |
| `list_documents` | read | registered public documents (listable only) |
| `get_document` | read | one document by id; unregistered, revoked, and nonexistent ids all answer "not found" |

No prompts are offered. There is no write path, no search, and no
hidden route; future operations require their own approval.

Permanently out of scope (MAGI MCP design deliberation): admin
operations, automatic merge/push/deploy, arbitrary shell execution,
and releasing the credit safe-stop.

## Definitions and integrity

Tool definitions in `server.php` are canonical. `manifest.json`
records their SHA-256 hashes and is signed with an operator key kept
outside the container (`/etc/magi/mcp-manifest-key.pem`); the public
key is `manifest.pub`. Both this server (every request) and the
daemon API (every call) verify the signature and hashes; a mismatch
stops service (the API additionally latches an integrity stop that
only an operator can clear).

After changing definitions:

```
php MCP/build-manifest.php
php PHP/app/mcp-admin.php sign-manifest     # uses the /etc/magi key
php PHP/app/mcp-admin.php verify-manifest
```

## Administration

All management is via the operator CLI (no management surface exists
in the server or the API):

```
sudo php PHP/app/mcp-admin.php init
sudo php PHP/app/mcp-admin.php client-add <id> --subject <s>
php  PHP/app/mcp-admin.php register <doc_id> --type approved_deliberation_result --title <t> --source <path>
php  PHP/app/mcp-admin.php revoke <doc_id>
php  PHP/app/mcp-admin.php docs
php  PHP/app/mcp-admin.php stop [--reason <r>]   # emergency stop
php  PHP/app/mcp-admin.php resume
php  PHP/app/mcp-admin.php status
```

Document types: `wiki_article`, `approved_decision`,
`approved_deliberation_result`, `synthetic`. Registration snapshots
the content daemon-side; later edits of the source do not change what
is served until the document is re-registered. Revocation takes
effect on the next request.

Audit is authoritative on the daemon side
(`/var/magi/state/mcp-api/audit.jsonl`, structured, no raw tokens, no
document bodies). If the audit cannot be written, the API serves
nothing.

## Run

```
make -C Docker/mcp-server build
make -C Docker/mcp-server run     # magi-mcp-server, 127.0.0.1:4520
make -C Docker/mcp-server check
```

The API service must be running for any tool to answer:

```
sudo systemctl status magi-mcp-api.service
```

## Smoke test

```
CRED=$(cat /home/muse/.mcp/<client_id>.cred)
curl -s https://mcp.mysacca.ai/ \
  -H 'Content-Type: application/json' \
  -H "Authorization: Bearer $CRED" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-03-26","capabilities":{},"clientInfo":{"name":"smoke","version":"0"}}}'
curl -s https://mcp.mysacca.ai/ \
  -H 'Content-Type: application/json' \
  -H "Authorization: Bearer $CRED" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'
```

Supported protocol versions: 2024-11-05, 2025-03-26 (default),
2025-06-18. Notifications are accepted (202, no body). GET is
answered 405.
