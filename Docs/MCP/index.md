# MCP servers

[Deutsch](../Translations/de/MCP/index.md)

GenAI uses the Model Context Protocol (MCP) to make ExFace tools available in clients such as
VS Code. In Power UI, define an enabled, versioned `McpServer` endpoint and choose the tools it
exposes. The client launches the endpoint as a PHP process and communicates over standard input
and output (stdio). You do not need a separate web server for MCP.

Failed tool results include `Log ID: xxx` references for their error-level exceptions, matching the
IDs in the Power UI error monitor. Use these IDs to find the full server-side error details.
Validation rejections without a logged exception do not have a log reference.
These IDs refer to the installation running the MCP process. A log ID inside an HTTP response
body belongs to the remote API instead; look it up in that API server's logs.

<!-- BEGIN SubPageList:depth=1 -->
- [Using CLI MCP servers](Using_CLI_MCP_servers.md) — configure an endpoint in Power UI, add it to
  VS Code or PhpStorm, and configure trust and approvals.
- [Testing MCP servers](Testing_MCP_Servers.md) — inspect endpoints and run automated checks.
- [MCP conversation logging](MCP_conversation_logging.md) — configure grouping and understand
  what the conversation monitor records.
<!-- END SubPageList -->
