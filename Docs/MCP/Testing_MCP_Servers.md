# Testing MCP servers

[Deutsch](../Translations/de/MCP/Testing_MCP_Servers.md)

Use MCP Inspector to check what an endpoint advertises independently of your IDE. For
installation paths and endpoint configuration, see [Using CLI MCP servers](Using_CLI_MCP_servers.md).

## Test with MCP Inspector

Check `node -v` against the
[current Inspector requirements](https://github.com/modelcontextprotocol/inspector/blob/main/docs/v1-to-v2-migration.md#requirements)
before installing. Run these PowerShell commands from the **ExFace installation root**.
Substitute your script path, selector, and tool as needed:

```powershell
npm install --global @modelcontextprotocol/inspector
mcp-inspector --cli php .\vendor\bin\mcp axenox.GenAI.ide_mcp_server --method tools/list --format json
mcp-inspector --cli php .\vendor\bin\mcp axenox.GenAI.ide_mcp_server --method tools/call --tool-name SearchModelComponents --tool-arg search_query=AI_AGENT
```

For the interactive interface, run `mcp-inspector php .\vendor\bin\mcp axenox.GenAI.ide_mcp_server`.
To verify that two endpoints expose different tool sets, run `tools/list` for both selectors
and compare each result with its endpoint configuration.

## Automated verification

From the **GenAI package root**, run `composer test:unit` for the Workbench-free tests, or
see [Testing](../Testing/index.md) for running them inside ExFace. For the example endpoint,
apply the conversation schema/model migrations, then run:

```powershell
.\Tests\Integration\Mcp\assert-endpoint-smoke.ps1 -EndpointSelector axenox.GenAI.ide_mcp_server
```

The smoke test checks the advertised schema, argument normalization, read-only calls with text
and numeric queries, rejection of invalid arguments, recovery after errors, and clean `STDOUT`.
The example tool declares no enum values or argument defaults; those cases need a tool that
advertises them. To send the JSON-RPC fixture directly:

```powershell
Get-Content .\Tests\Integration\Mcp\endpoint-smoke.jsonl | php .\bin\mcp axenox.GenAI.ide_mcp_server
```

A bare launch waits for requests on `STDIN`. Closing `STDIN` ends the process.

## Verify conversation logging

`McpConversationContractTest` covers grouping boundaries, explicit-chat separation, request/Fiber
isolation, blocked initial persistence, SDK rejections before invocation, and conversion from
durable diagnostics. These Workbench-free checks do not prove database allocation under contention
or authorization. Without the required migrations, the live smoke test intentionally blocks tool
calls rather than executing them without an audit.

In the configured installation, also verify persisted initial and completed messages, rejected
attempts, shared grouping, and overlapping requests. The smoke test deliberately sends invalid
requests, so expect rejection warnings in the [conversation monitor](MCP_conversation_logging.md).
