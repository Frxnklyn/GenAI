# Using CLI MCP servers

[Deutsch](../Translations/de/MCP/Using_CLI_MCP_servers.md)

The client starts and stops the server as a PHP process. Each process serves one Power UI endpoint
over standard input and output (stdio). You do not need an MCP URL or a separate web server.

## Configure the endpoint in Power UI

1. In **Administration → AI**, open **MCP Servers** and create a server with an enabled version.
2. Use the `McpServer` prototype (`axenox/genai/AI/Agents/McpServer.php`). Leave the model
   connection empty; the endpoint does not call an LLM.
3. Configure `tools` in the version's `CONFIG_UXON`, assign skills to the version, or do both.
4. Note the fully qualified alias, such as `axenox.GenAI.ide_mcp_server`. Use this alias, not
   the display name, when configuring the client.

For example, to expose a read-only model search:

```json
{
  "tools": {
    "SearchModelComponents": {
      "alias": "axenox.GenAI.ModelSearchTool",
      "description": "Searches model components and their usages."
    }
  }
}
```

Skills contribute their direct and nested tools, but not their instructions or concepts.
Directly configured tools override same-named skill tools. To give clients server-wide guidance,
write Markdown in the version's **Instructions** field. Clients receive it as written, without
placeholder rendering, and decide how to use it.

## Prepare the launch command

Run `php -v` on the host that will run the MCP process. GenAI requires PHP 8.2 or newer and
uses `mcp/sdk` 0.10.x. If the client cannot find `php`, use the absolute path to the executable
(`php.exe` on Windows).

Use the absolute path to `vendor/bin/mcp` in your ExFace installation. If the Composer launcher
is missing in a GenAI source checkout, use `vendor/axenox/genai/bin/mcp` instead. Set the working
directory to the ExFace installation root, which may differ from your IDE workspace. For remote
sessions or containers, PHP and these paths must be available where the client runs the server.
Workbench authenticates as the operating-system user running PHP.

## Visual Studio Code

> **Note:** In VS Code Copilot Chat, use **Agent** mode to call these MCP tools.
> They are not available for tool calls in **Ask** mode, even if a `#ToolName` reference appears
> in the prompt.

For the **Copilot** session target, open `%USERPROFILE%\.copilot\mcp-config.json` on Windows
or `~/.copilot/mcp-config.json` on macOS/Linux. If `COPILOT_HOME` is set, use the
`mcp-config.json` in that directory. Merge the `WorkbenchMCP` entry into `mcpServers`; do not
replace other entries. Replace the example paths and endpoint selector with your own.

```json
{
  "mcpServers": {
    "WorkbenchMCP": {
      "type": "stdio",
      "command": "php",
      "args": [
        "C:\\wamp\\www\\exface\\exface\\vendor\\bin\\mcp",
        "axenox.GenAI.ide_mcp_server"
      ],
      "cwd": "C:\\wamp\\www\\exface\\exface",
      "tools": ["*"]
    }
  }
}
```

- `WorkbenchMCP` is the client-side server ID. Power UI endpoints are not discovered
  automatically. To add another, duplicate the entry, give it a unique ID, and change the
  second argument to the new endpoint's fully qualified alias.
- To pin an enabled version, append it to the selector, for example
  `customer.App.data_tools:0.1.0`. Each process resolves the selector once at startup.
- `tools: ["*"]` makes every advertised tool available to Copilot. It does not bypass tool
  approvals or grant Power UI permissions.

1. In VS Code, select **Copilot** as the session target. In the Command Palette
   (**Ctrl+Shift+P** on Windows/Linux, **Cmd+Shift+P** on macOS), run
   **Chat: Open Customizations** and select **MCP Servers**.
2. Select **Start** for `WorkbenchMCP`. Review any startup trust prompt.
3. Select **Agent** (not **Ask**) in the chat input. Ask Copilot:
   **Use `WorkbenchMCP`'s `SearchModelComponents` tool to find `AI_AGENT`.**
   If prompted, review and approve the call. Expand it to confirm that the tool ran and returned
   a result. A chat answer alone does not verify the connection.

For the older **Local** session target, put the entry in `.vscode/mcp.json` under `servers`
instead of `mcpServers` and omit `tools`. See the
[VS Code MCP configuration reference](https://code.visualstudio.com/docs/agents/reference/mcp-configuration)
for workspace sharing and other scopes.

### Trust the server and save tool approvals

**Startup trust** lets VS Code launch the server. Review the PHP command, script path, and
endpoint selector before accepting the trust prompt. Workspace configurations (`.mcp.json`
or `.vscode/mcp.json`) inherit [Workspace Trust](https://code.visualstudio.com/docs/editing/workspaces/workspace-trust).
User configurations can prompt separately on first start or after a configuration change.

**Tool approval** controls whether Copilot asks before calling a tool. On the tool prompt,
open the dropdown beside **Allow in this Session** and select **Always Allow**, if offered.
Check whether the option covers one tool or the whole server. Prefer approving individual
read-only tools; approving a whole server can also allow tools that change data.

To review or revoke a saved approval, run **Chat: Manage Tool Approval** from the Command
Palette. When the picker offers separate options, **without approval** skips the confirmation
before the call; **without reviewing result** is a separate choice. Saved approvals apply
to the Agent Host where you granted them. Available options can vary by session target and
organization policy. The `tools` list in your MCP config controls availability, not approvals.
See [VS Code approvals and permissions](https://code.visualstudio.com/docs/agents/run/approvals).

### Troubleshoot MCP in VS Code

Starting a server and making its tools available to a chat are separate steps. If Copilot
says a server or tool is unavailable, check the following in the affected chat:

1. **Check the chat mode.** Select **Copilot** as the session target and switch from **Ask**
   to **Agent** in the chat input. A `#ToolName` reference in the prompt does not prove that
   Copilot can call the tool in the current mode.
2. **Check the server and tool separately.** Open **Chat: Open Customizations → MCP Servers**
   and confirm the server is enabled. For a server configured in Copilot's `mcp-config.json`,
   check that its `tools` list contains the exact tool name or `["*"]`. For tools provided
   by the VS Code editor, check the **Tools** tab in the same editor. If the server itself
   is missing, check the [configuration above](#visual-studio-code), including the file
   location, top-level JSON key, and unique server ID. If needed, run **Developer: Reload Window**.
3. **Retry and inspect the call.** Type `#` in the chat input, select the tool if offered,
   and request a read-only action. Expand the tool steps. If no call appears, try a new
   **Agent** chat in the same workspace to check whether the issue is specific to the
   original chat. If a call appears but fails, inspect its error rather than changing the
   server configuration based on the chat summary alone.

If the server fails to start, use **Show Output** from its menu if available. If it starts
but the tool is not listed, [test `tools/list` with MCP Inspector](Testing_MCP_Servers.md#test-with-mcp-inspector).
If Inspector lists the tool, check VS Code's settings for the affected chat; if it does not,
check the Power UI endpoint's tools and skills.

## PhpStorm

1. In PhpStorm with AI Assistant, open **Settings → Tools → AI Assistant → Model Context Protocol (MCP)**.
2. Add a server and select **STDIO**. Use the same `mcpServers` JSON as above, but keep only
   `command` and `args` in the entry. Set the **Working directory** separately to your ExFace
   installation root, and choose whether the server is available globally or only in this project.
3. Select **OK**, then **Apply**. Check the **Status** column and open the available tools list.
   In AI Assistant chat, ask for a read-only search or select the tool from the `/` menu.

See [JetBrains AI Assistant: MCP](https://www.jetbrains.com/help/ai-assistant/mcp.html) for
the IDE's connection and log controls.

## Troubleshooting

| What you see | What to check |
| --- | --- |
| The server fails to start | Check **Show Output** in VS Code if offered, or the MCP logs in PhpStorm. Verify PHP, the script path, the working directory, OS-user authentication, and that the selector resolves to an enabled `McpServer` version. |
| A tool is missing | Check `tools/list` in Inspector. If it is missing there, check the endpoint's tools and skills and restart it. If it is listed there, check the client's tool settings. |
| The client reports a protocol parse error | Keep application output and PHP diagnostics on `STDERR`. Every non-empty line on `STDOUT` must be an MCP JSON-RPC message. |

Restart the MCP process after changing tools, skills, skill assignments, instructions, or PHP
code. See [MCP conversation logging](MCP_conversation_logging.md) to review recorded calls and
results in Power UI.

For Inspector commands and automated checks, see [Testing MCP servers](Testing_MCP_Servers.md).