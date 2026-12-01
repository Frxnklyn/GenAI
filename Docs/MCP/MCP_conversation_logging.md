# MCP conversation logging

[Deutsch](../Translations/de/MCP/MCP_conversation_logging.md)

## What the monitor records

In Power UI, open **Administration → AI → MCP Servers**. Select the endpoint and open
**Details** for a recorded conversation. Use the **Conversation** tab for messages and warnings
or **Tool calls** to inspect individual calls and their arguments.

MCP uses the shared conversation monitor without an LLM connection. Each `tools/call` request
creates one `tool` message **before** SDK validation or invocation, then enriches that same message
with its typed result. Concurrent requests remain separate messages. Detail records show
`IN_PROGRESS`, `SUCCEEDED`, or `FAILED`; an unfinished combined message means completion was not
recorded, not that retrying is safe.

Parallel requests may have the same message sequence number. Each conversation instance reads
the current maximum when loading its metadata and increments locally; no shared sequence counter
is written. History sorts by sequence and then message UID. Message and call identities, not
sequence numbers, correlate results.
This is not a global chronological order: a request that loaded an older maximum can save
later with a lower sequence than another request. Use the recorded timestamps to inspect timing.

Conversations have `TYPE = mcp`, an explicit `TOPIC_ID`, and a deterministic title containing the
endpoint name, first requested tool, and start time. They contain only framework-visible requests
and results, not external AI instructions, user prompts, answers, token counts, or billing data.
Without an explicit chat identifier, interpret the log as an **MCP session**, not one VS Code chat.

## Configure conversation grouping

Set these optional properties in the endpoint version's `CONFIG_UXON`. For endpoint setup, see
[Using CLI MCP servers](Using_CLI_MCP_servers.md).

| UXON property | Default | Meaning |
| --- | --- | --- |
| `conversation_inactivity_timeout_seconds` | `300` | Positive integer inactivity window, extended at each request receipt. At the boundary, a new conversation starts. |
| `conversation_grouping_scope` | `"session"` | `"session"` separates MCP sessions; `"user"` combines sessions for the authenticated user and exact endpoint version. |
| `devmode` | `false` | Classify new conversations as development activity, independently of any model connection. Existing conversations keep their classification. |

For example, requests at 14:00, 14:04, and 14:08 share a conversation; at 14:14 a new one starts.
User grouping may combine simultaneous clients and chats. Endpoint-version and authenticated-user
boundaries always apply. `TOPIC_ID` is correlation metadata, never an authorization credential.
Unique active grouping keys and conditional DataSheet updates serialize group allocation without
keeping a transaction open while tools execute. Activity is independent of title/rating changes.

Clients may explicitly supply a non-empty string in `_meta["axenox.GenAI/chat_id"]`. Different chat
IDs never merge within the configured scope; chat-identified groups do not expire. VS Code is not
assumed to send this extension automatically. Do not use progress tokens, request IDs, or client
names as chat identifiers. For modern stateless STDIO requests, one process/connection UUID
provides the session-grouping boundary; the SDK's per-request native session UUID is retained
separately. JSON-RPC request IDs keep their string/integer type and are not execution identities.

## Rejected calls and logging failures

Observable unknown-tool and schema rejections are retained as failed attempts with corrective
warning diagnostics, without invoking the tool or producing separate conversation errors.
Tool authorization denials follow the same policy, without retaining protected details or
granting endpoint access. Malformed input rejected before an SDK `CallToolRequest` exists is not
promised as a tool entry.

The initial combined-message write is mandatory: if it fails, invocation is blocked. Detail or
completion-write failures are reported independently and do not discard completed in-memory
results. A conversion/delivery error preserves the original execution outcome. No logging failure
causes automatic re-execution, persistence repair, or a retry of side effects. Real execution and
infrastructure errors appear as separate conversation errors when storage remains available.

## Argument fidelity and lifecycle

Argument binding, defaults and parameter parsing belong to the tool's shared
`normalizeArguments()` method, called by the task handler, not the MCP adapter. Only omitted
parameters receive defaults. Omitted optional parameters without defaults become `null`;
explicit `null` is preserved for optional parameters and rejected for required parameters.
Required parameters with defaults may be omitted. The advertised MCP schema follows this policy,
retaining custom schemas while allowing `null` for optional parameters. Unknown arguments,
missing required values and parameter parsing failures prevent invocation.

Original SDK-visible named arguments and separately parsed positional execution arguments are
retained. SDK 0.10 preserves nested JSON objects as `stdClass` and JSON arrays as PHP lists for
schema validation, so `{}` and `[]` are distinct. Re-encoded SDK arguments are not original raw JSON.
GenAI neither forks SDK framing nor claims original-wire fidelity for this input.

SDK events open an authenticated receipt scope, persist the request, and close that Workbench.
An operation-local bridge binds scalar correlation data to the actual request and execution
Fiber. Invocation opens a new authenticated Workbench and reloads the authorized conversation.
No Workbench, task handler, tool, or conversation instance is retained in the long-lived bridge;
operation data is removed when the SDK returns its response/error. The official SDK remains
responsible for schema validation and protocol responses.

Tools receive an `axenox\GenAI\Common\Mcp\AiMcpTask`, extending Core's `GenericTask`.
Its optional third constructor argument is a `UxonObject`, imported through the inherited
`importUxonObject()` method. Typed properties with protected, UXON-annotated setters expose
`endpoint_selector`, `conversation_id`, `message_id`, `call_id`, `mcp_session_id`,
`mcp_request_id`, and `mcp_chat_id`. Export retains these values and generic task input.
The invocation handler explicitly maps trusted bridge metadata to this UXON; client tool arguments
are not imported as task configuration. Optional IDs default to `null`, and request IDs retain
their string/integer type.

For automated and live checks, see [Verify conversation logging](Testing_MCP_Servers.md#verify-conversation-logging).