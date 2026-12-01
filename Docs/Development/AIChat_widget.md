# AIChat widget

[Deutsch](../Translations/de/Development/AIChat_widget.md)

The app includes a special chat widget called `AIChat`. It is facade agnostic chat widget build with the DeepChat library.

## Look & feel

Set `intro_message` to show a Markdown note at the start of each new conversation.

Our chat widget should use the space available to it efficiently. We decreased padding and increased the width of speech bubbles. In fact, agent answers are no bubbles at all - they appear as regular text (similar to the chat in VS code) - only user messages are styled as bubbles.

Since most facades use the Markian Viewer to render markdown, the `AIChat` widget also uses it. This ensures, markdown rendered there looks similar to that in `Markdown` widgets and in `DocsFacade`.

## Facade integration

An attribute bound with `attribute_alias` supplies context for prompts; the chat does not edit it. A non-editable context attribute does not disable sending. Set `disabled: true` or `readonly: true` on `AIChat` to gray it out and prevent sending. Explicitly disabling a container also disables its child widgets, including AIChat.

The widget is supposed to work with any facade based on the AbstractAjaxFacade using the `InputCustom` widget as base. Facades may include some special styling for `AIChat` (it is an optional widget, that may explicitly support), but the widget itself must not have facade specific features.

## Conversation toolbar

The toolbar shows **New chat**, **Load chat** and **Rate** by default. Starting a new chat clears the current chat without deleting the saved conversation. Once the chat has a saved conversation, **Rate** opens its rating dialog. Open it again to edit the saved rating and feedback.

Set `allow_to_start_new_conversation`, `allow_to_continue_conversation`, or `allow_to_rate_conversation` to `false` to hide the corresponding button. Use `toolbars` to add other native facade buttons.

The built-in toolbar and conversation picker buttons use the session language for their captions and tooltips. GenAI provides English and German translations.

In PHP, `getButtonToStartNewConversation()`, `getButtonToContinueConversation()`, and `getButtonToRateConversation()` return the same button instances used by the toolbar. Calling a getter does not add the button to the toolbar; the UXON flags still control automatic inclusion.

## Resume a saved conversation

**Load chat** lists your saved chats with the selected agent in a responsive, paginated table. It shows the start time, title and message count, newest chats first. You can filter by title or date range. Select a row and click **Load chat** to start loading it. The picker closes immediately, and the chat shows a spinner while it loads the transcript. Conversations saved with another agent version are listed but cannot be continued. If loading fails, the chat reports the error and blocks sending until you choose a conversation or start a new one.

Deploy this picker with a Core build that supports fixed `ReadData` filters.

On the global Chat page, select an agent version and click one of your saved conversations. If the chat is waiting for a reply or receiving one, the selection leaves the live chat in place. Select the conversation again once the reply ends to load it. Selecting the conversation already displayed does not reload it. After loading a saved conversation, your next message continues it.

From JavaScript, call `chat.setConversationId(uid)` on the widget's `deep-chat` element or assign `chat.conversationId = uid` to start the same load. Reading `chat.conversationId` returns the active conversation ID. A saved conversation becomes active only after its history loads. Use `chat.startNewConversation()` to clear the chat.

`GET /api/aichat/{agentSelector}/history?conversation={uid}` returns the saved user and assistant text in order as a Deep Chat history array (`role` is `user` or `ai`, with a `text` field). The route requires authentication and checks the owner and the version that the agent selector resolves to. It returns the exact selector in `X-AiChat-Agent`, so the widget uses that version for follow-up messages. The route does not send a prompt or change the conversation. Attachments, instructions, tool activity, and diagnostics are not included.