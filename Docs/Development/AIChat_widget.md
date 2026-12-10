# AIChat widget

[Deutsch](../Translations/de/Development/AIChat_widget.md)

The app includes a special chat widget called `AIChat`. It is facade agnostic chat widget build with the DeepChat library.

Long-running turns use [streamed UI messages](Streaming_messages_to_UI.md): a temporary summary and
the current tool batch are replaced by the next batch or final answer. Provider-wait heartbeats keep
the connection active without adding transcript messages. This does not yet stream LLM reasoning.

## Look & feel

Set `intro_message` to show Markdown in a plain blockquote, without a callout label, at the start of each new conversation.

Our chat widget should use the space available to it efficiently. We decreased padding and increased the width of speech bubbles. In fact, agent answers are no bubbles at all - they appear as regular text (similar to the chat in VS code) - only user messages are styled as bubbles.

Since most facades use the Markian Viewer to render markdown, the `AIChat` widget also uses it. This ensures, markdown rendered there looks similar to that in `Markdown` widgets and in `DocsFacade`.

Code-block copy buttons are provided by Markian Viewer; the chat does not add separate buttons.

## Facade integration

An attribute bound with `attribute_alias` supplies context for prompts; the chat does not edit it. A non-editable context attribute does not disable sending. Set `disabled: true` or `readonly: true` on `AIChat` to gray it out and prevent sending. Explicitly disabling a container also disables its child widgets, including AIChat.

The widget is supposed to work with any facade based on the AbstractAjaxFacade using the `InputCustom` widget as base. Facades may include some special styling for `AIChat` (it is an optional widget, that may explicitly support), but the widget itself must not have facade specific features.

## Automatic data refresh

When a tool creates, updates or deletes local DataSheet data, the chat emits the standard
`actionperformed` event once when the reply arrives. Existing refresh listeners reload widgets
affected by those objects, including related objects used by their data. Widget auto-refresh settings
and existing unsaved-change protections still apply; the agent does not mark pending UI edits as saved.

Both prompt response formats include an `effects` array, for example
`[{"name":"","effected_object":"my.App.ORDER","handles_changes":false}]`. The name is always included,
even when empty. The widget adds its page and widget
identity and empty `refresh_widgets`, `refresh_not_widgets` and `reset_widgets` arrays to the event.
There is no `action_alias`.

The facade creates Core `MetaObjectEffect` instances for the collected objects and uses their
`exportUxonObject()` output. Object effects and action effects share this serialization; the chat does
not maintain a separate copy of the effect schema. Object effects require no action instance.

Objects are deduplicated across tool calls, including nested calls and writes from behaviors.
Conversation storage outside tool calls and read-only operations do not trigger refreshes. Observed
writes still produce effects if a later tool or the final reply fails. Transaction rollback is not
tracked, so an unnecessary refresh is possible. Remote writes that bypass local DataSheets cannot be
detected. Tracking and event-dispatch failures are logged and do not prevent displaying the reply.

The facade starts Core's `CrudCounter` from `OnBeforeAiToolCallEvent` and stops it from
`OnAiToolCallEvent`, using high-priority listeners for both. The after-event is dispatched even when
a before-listener or tool throws. It exposes the caught execution exception through `getException()`;
`isError()` is also true for failed results returned without throwing. The result and measured
duration remain available on failure. Unknown tools and invalid arguments are rejected before either
event, so they do not start or close a tracking scope.

Cleanup runs regardless of `isError()`: failed tools may already have written data. Only the outermost
nested tool scope starts and stops the counter; request-level `finally` cleanup is a final safeguard.
Standard event dispatch stops if a listener throws. A listener that runs before tracking cleanup and
throws can therefore extend observation until request cleanup, causing an extra refresh.

## Conversation toolbar

The toolbar shows **New chat**, **Load chat**, **Rate** and **Rename chat** by default. Starting a new chat clears the current chat without deleting the saved conversation. Once the chat has been saved, use **Rename chat** to change its title in a compact dialog or **Rate** to edit its rating and feedback. The conversation picker and the AI conversation object editor use the same saved title.

Set `allow_to_start_new_conversation`, `allow_to_continue_conversation`, `allow_to_rate_conversation`, or `allow_to_rename_conversation` to `false` to hide the corresponding button. Use `toolbars` to add other native facade buttons.

The built-in toolbar and conversation picker buttons use the session language for their captions and tooltips. GenAI provides English and German translations.

In PHP, `getButtonToStartNewConversation()`, `getButtonToContinueConversation()`, `getButtonToRateConversation()`, and `getButtonToRenameConversation()` return the same button instances used by the toolbar. Calling a getter does not add the button to the toolbar; the UXON flags still control automatic inclusion.

## Resume a saved conversation

When an agent reaches its configured [thinking-time limit](../AI/Agents/index.md#maximum-thinking-time),
the chat shows a translated timeout message asking the user to type **`continue`**. The timeout
response includes the saved conversation UID, even for the first prompt. The widget retains UIDs
from error responses as well as successful replies, so the next message stays in the same conversation.

**Load chat** lists your saved chats with the selected agent in a responsive, paginated table. It shows the start time, title and message count, newest chats first. You can filter by title or date range. Select a row and click **Load chat** to start loading it. The picker closes immediately, and the chat shows a spinner while it loads the transcript. Conversations saved with another agent version are listed but cannot be continued. If loading fails, the chat reports the error and blocks sending until you choose a conversation or start a new one.

Deploy this picker with a Core build that supports fixed `ReadData` filters.

On the global Chat page, select an agent version and click one of your saved conversations. If the chat is waiting for a reply or receiving one, the selection leaves the live chat in place. Select the conversation again once the reply ends to load it. Selecting the conversation already displayed does not reload it. After loading a saved conversation, your next message continues it.

From JavaScript, call `chat.setConversationId(uid)` on the widget's `deep-chat` element or assign `chat.conversationId = uid` to start the same load. Reading `chat.conversationId` returns the active conversation ID. A saved conversation becomes active only after its history loads. Use `chat.startNewConversation()` to clear the chat.

`GET /api/aichat/{agentSelector}/history?conversation={uid}` returns the saved user and assistant text in order as a Deep Chat history array (`role` is `user` or `ai`, with a `text` field). The route requires authentication and checks the owner and the version that the agent selector resolves to. It returns the exact selector in `X-AiChat-Agent`, so the widget uses that version for follow-up messages. The route does not send a prompt or change the conversation. Attachments, instructions, tool activity, and diagnostics are not included.