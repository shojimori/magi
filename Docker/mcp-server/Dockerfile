# MAGI MCP server scaffold: PHP built-in server running MCP/server.php.
# Build context is the repository root (see Makefile), so the canonical
# server code in MCP/ is copied into the image.
FROM php:8.4-cli-bookworm

WORKDIR /var/www/mcp
COPY MCP/ /var/www/mcp/

EXPOSE 8080
CMD ["php", "-S", "0.0.0.0:8080", "-t", "/var/www/mcp", "/var/www/mcp/server.php"]
