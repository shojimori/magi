# MCP server (scaffold)

A minimal Model Context Protocol server in PHP, served over HTTP
(JSON-RPC 2.0, Streamable HTTP shape). This is a **scaffold**: it
proves the transport and the basic method set end to end, and nothing
more.

## Scope

- **Standalone.** It is NOT connected to the MUGI WebUI, the task
  queue, or any real data, settings, or credentials, and it must not
  be wired into the WebUI. Integration is a separate future decision
  (Mori, 2026-12-15: 「まだムギには繋げるな」).
- Tools are harmless templates only: `server_info`, `now`, `echo`.
- Prompts are static templates only: `greeting`, `summarize`.
- **No authentication yet.** The container binds to 127.0.0.1 only;
  the sole external path is the nginx vhost `mcp.mysacca.ai`.
- Permanently out of scope (MAGI MCP design deliberation): admin
  operations, automatic merge/push/deploy, arbitrary shell
  execution, and releasing the credit safe-stop. Real tools, if ever
  added, start read-only.

## Methods

`initialize`, `ping`, `tools/list`, `tools/call`, `prompts/list`,
`prompts/get`. Notifications are accepted (202, no body). GET is
answered 405 (no server-initiated stream in the scaffold).

Supported protocol versions: 2024-11-05, 2025-03-26 (default),
2025-06-18. `initialize` echoes the client's version when supported.

## Run

The container definition lives in `Docker/mcp-server/`:

```
make -C Docker/mcp-server build
make -C Docker/mcp-server run     # magi-mcp-server, 127.0.0.1:4520
make -C Docker/mcp-server check
```

## Smoke test

```
curl -s https://mcp.mysacca.ai/ \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-03-26","capabilities":{},"clientInfo":{"name":"smoke","version":"0"}}}'

curl -s https://mcp.mysacca.ai/ \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'
```
