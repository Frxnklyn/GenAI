# Streaming messages to the UI

[Deutsch](../Translations/de/Development/Streaming_messages_to_UI.md)

## Purpose and current behavior

Long agent turns often contain many short tool calls and model requests. Without intermediate
output, the complete HTTP request can exceed a browser, server or proxy idle timeout even though
the agent is making progress. AIChat now receives execution progress while the agent is working.
This is **UI streaming**, not LLM token or reasoning streaming: providers still return complete JSON
responses and the agent still executes synchronously in the PHP request.

DeepChat 2.5.1 supports replacing its active streamed message using `overwrite: true`.
The widget displays one temporary message:

```text
Thinking - 18 tool calls completed - 2m 34s

Running tools:
- ModelObjectInfo(test.App.ORDER)
- ReadOrder(123)
- ModelObjectInfo(test.App.ITEM)
```

Each tool appears when execution reaches it. Repeated names remain separate invocations.
Failed calls are marked as failed; the agent may recover and continue. The summary counts finished
invocations, including failed executions, and updates elapsed time locally every second.

The current batch remains visible during the next model wait. A new batch replaces it when its
first tool starts. Status updates and heartbeats do not clear the batch. The final answer replaces
the whole temporary message; there is no accumulated list of all tools or artificial display delay.
Additional status messages from the final response appear afterward using the existing behavior.
Temporary progress uses 11px gray text (including tool invocations), visually distinct from
regular chat even when facade themes override the exposed Markdown parts. Final answers and errors
restore the normal message styling.

Tool arguments are redacted before truncation: sensitive parameter data types and common credential
keys (`password`, `secret`, `token`, `authorization`, `cookie`, `api_key`, `credential`) are masked,
including nested keyed values. Previews show comma-separated values in the received argument
order, without top-level parameter names or enclosing braces. Strings appear directly without added
quotes or escaping, so a JSON/UXON string looks like JSON instead of an escaped string literal.
Non-string values use JSON notation; nested objects retain their keys. This is a readable summary,
not executable call syntax.
Each argument preview is limited to 160 characters. These
heuristics cannot recognize every secret inside arbitrary free text: mark sensitive tool parameters
with sensitive data types. Previews are rendered as literal inline code, not HTML.

Temporary progress is not saved as an assistant response or replayed to the model. Saved
conversation/tool records remain the source of truth. Loading chat history does not recreate
temporary progress.

## HTTP API

Use the existing route and request format, including multipart file uploads:

```http
POST /api/aichat/{agentSelector}/deepchat
Accept: text/event-stream
```

Without an accepted `text/event-stream` media type, the facade returns the existing JSON response.
An explicit `q=0` does not opt in. The `completions` and `history` routes retain their existing behavior.

Successful negotiation returns HTTP 200 with `Content-Type: text/event-stream`,
`Cache-Control: private, no-store`, `Vary: Accept` and `X-Accel-Buffering: no`.
Authentication and agent/request validation happen before deferred agent execution.
Failures before streaming starts use normal HTTP error responses; failures after headers are
committed use a terminal `error` event.

Frames use SSE syntax and JSON payloads:

```text
event: status
data: {"phase":"thinking","completedToolCalls":18,"elapsedSeconds":154}

event: temporary
data: {"kind":"tool_batch","calls":[{"name":"ReadOrder","argumentsPreview":"123","state":"running"}]}

: heartbeat

event: result
data: {"text":"Done","conversation":"0x...","additionalMessages":[],"effects":[]}

```

- `status` updates the summary. `phase` is `thinking` or `tools`.
- `temporary` replaces the current tool batch. Calls have `running`, `completed` or `failed` state.
- Heartbeat comments maintain the connection and are not displayed.
- `result` carries the existing final DeepChat response, including conversation UID and refresh effects.
- `error` carries the existing user-facing error payload, log ID and available conversation UID,
  plus observed refresh effects. The widget replaces progress with the error text.

There must be exactly one terminal result/error. A truncated connection or an EOF without a terminal
event is reported as an interrupted connection. The widget never automatically resubmits a prompt:
tools may already have written data.

## Execution and transport

`AiChatFacade` returns a `StreamingResponseBody` before handling the prompt. A PHP Fiber lets
ordinary synchronous agent code suspend at progress events. Each body read returns the emitted
frame **without advancing into the next blocking operation**; the normal HTTP emitter writes it,
and the next read flushes it before execution resumes. This avoids the look-ahead behavior of
Core's `IteratorStream`. Fibers are not background workers and do not make arbitrary tools asynchronous.

Execution hooks:

The facade forwards activity to `ToolCallObserver`, which tracks the current batch and builds
redacted UI snapshots without controlling tool execution.

- Core's `OnBeforeQueryEvent`, filtered to `AiQueryInterface`, updates the thinking phase for
  every AI connector, including the Tool Tester and dry-run connections.
- `OnAiQueryResponseReceivedEvent` is emitted by `GenericAssistant` once for each received query
  response, including the initial response, subsequent tool rounds and the final answer without
  tools. `getQuery()` exposes the returned response-bearing query and `getPrompt()` identifies the
  owning request. It fires before response persistence or tool execution, not as confirmation of
  a saved message. Failed requests do not emit it. Dispatch does not force lazy message parsing;
  parsing can still fail when a listener or the agent accesses the response. The UI uses `hasToolCalls()`
  and `getToolCalls()` to mark batch boundaries without parsing provider JSON again; responses
  without tools do not clear the displayed batch. Other listeners can inspect answers, usage or warnings.
- `OnBeforeAiToolCallEvent` takes `($tool, $call, $task = null)`.
  `OnAiToolCallEvent` takes `($tool, $call, $result, $task = null, $durationMs = null, $exception = null)`.
  Both require the resolved tool instance and retained call; the owning task remains optional.
  Both expose `getTool()`, `getCall()` and `getTask()`, so listeners need no tool lookup.
  Custom emitters must migrate from the previous signatures and cannot pass a null call.
  Call IDs, rather than names, correlate starts and finishes within the current batch.
- `OnAiRequestWaitEvent` announces a provider wait. A streaming listener supplies a heartbeat
  callback; without one, the connector uses its existing synchronous HTTP transport.

For streamed waits, `OpenAiConnector` (also inherited by `ClaudeConnector`) pumps a Guzzle
cURL-multi handler with bounded waits and emits a heartbeat every 10 seconds. The callback runs
outside native cURL callbacks so the Fiber can suspend safely. Existing request defaults and the
remaining prompt timeout still apply. A cURL transport is selected for these requests; custom
non-cURL HTTP handlers are not used in streaming mode. The PHP cURL extension is required.

Listeners are removed in `finally`. Existing effect tracking remains active around tools; effects
are applied only for the terminal payload, not for progress frames or heartbeats.

Closing or detaching the server response body unwinds a suspended Fiber, removes its listeners and
cancels a pending provider request through its cleanup block. Cancellation propagates past tool
error recovery, so no next tool or model round starts. This is cooperative cleanup, not rollback or
a guarantee that every browser disconnect is detected immediately.

The widget uses a custom DeepChat streaming handler to parse SSE regardless of HTTP chunk and UTF-8
boundaries, map progress to complete overwrite snapshots, and preserve conversation/error metadata.
DeepChat controls the message bubble and submit/stop lifecycle. **Stop closes the browser stream;
it is not a durable server-side cancellation guarantee.** Never assume it rolls back tool writes.

## Deployment and validation

Disable PHP/server/proxy buffering and compression for this route. The facade removes PHP output
buffers and disables PHP output compression; intermediaries must also deliver frames promptly.
Ensure absolute web-server/proxy execution limits exceed the configured agent thinking deadline.
Heartbeats address idle timeouts, not absolute maximum request durations.

The agent's `max_thinking_time_seconds` and graceful timeout/continue behavior remain unchanged.
No heartbeat can be emitted while a single arbitrary tool, prompt-preparation operation, or another
unsupported connector blocks for a long time. The first implementation targets repeated short
tools and provider waits, not independent background execution.

Validation should cover a run exceeding three minutes, first-frame arrival before agent execution,
bounded inter-frame gaps during a silent provider wait, repeated names, batch retention/replacement,
uploads, terminal errors, conversation UIDs and refresh effects. Use the actual deployment to detect
proxy buffering and absolute timeouts.

The generic Chat page can be tested without an LLM by selecting the **Tool Tester** agent and
submitting read-only calls such as
`ModelComponentInfoTool('object', 'exface.Core.DUMMY')`.
Several calls in one prompt exercise incremental batches and repeated names; a second prompt
must preserve the conversation and previous answer.

Focused automated commands:

```powershell
phpunit --configuration phpunit.xml.dist --testsuite unit --filter AiChatStreamingTest
node --test Tests\Unit\AIChatStreaming.test.mjs
node --test Tests\Integration\AIChatStreamingHttp.test.mjs
```

The HTTP integration check uses isolated loopback PHP/provider servers and takes over three minutes.
It checks the real response emitter and connector heartbeat path, not production authentication
or a persisted agent model.

## Future options

### Readable reasoning and streamed answers

See the [reasoning roadmap](../Roadmap/Outlook.md#reasoning). Provider-exposed reasoning summaries or
thinking text can replace the temporary message in the same way as a tool batch. Heartbeats and
status remain separate. Native signed/encrypted continuation data must remain opaque adapter data,
not user-visible reasoning and not ordinary transcript text.

This requires provider-specific stream parsers, settings, accumulation of partial text/tool
arguments/usage, and conversation persistence for readable reasoning. Execute tool calls only after
their arguments are complete. DeepChat can append deltas or overwrite snapshots, but the current
replacement transport does not implement these provider features.

### Questions and confirmations

Questions may use the same temporary display area, with forms or buttons instead of tool text.
However, user interaction needs explicit persisted pause/resume and pending-tool semantics,
as described in the [questions roadmap](../Roadmap/Outlook.md#questions-and-confirmations).
Holding a PHP request open while waiting indefinitely for a person is not the proposed solution.

### Independent execution and reconnects

A worker or queue would decouple the agent from the browser connection and permit heartbeats during
arbitrary blocking tools. A persisted run ID, authorized status/result access and idempotent submission
would let clients reconnect without repeating writes. This is a separate execution/lifecycle change,
not a prerequisite for provider reasoning streaming.