# MCP servers

[Deutsch](../Translations/de/MCP/index.md)

GenAI uses the Model Context Protocol (MCP) to make ExFace tools available in clients such as
VS Code. In Power UI, define an enabled, versioned `McpServer` endpoint and choose the tools it
exposes. The client launches the endpoint as a PHP process and communicates over standard input
and output (stdio). You do not need a separate web server for MCP.

<!-- BEGIN SubPageList:depth=1 -->
- [Using CLI MCP servers](Using_CLI_MCP_servers.md) — configure an endpoint in Power UI, add it to
  VS Code or PhpStorm, and configure trust and approvals.
- [Testing MCP servers](Testing_MCP_Servers.md) — inspect endpoints and run automated checks.
- [MCP Inspector facade](MCP_Inspector_facade.md) — start and open Inspector through Power UI.
- [MCP conversation logging](MCP_conversation_logging.md) — configure grouping and understand
  what the conversation monitor records.
<!-- END SubPageList -->
