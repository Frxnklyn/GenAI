<?php
namespace axenox\GenAI\Widgets;


use exface\Core\CommonLogic\UxonObject;
use axenox\GenAI\Facades\AiChatFacade;
use exface\Core\DataTypes\WidgetVisibilityDataType;
use exface\Core\Factories\FacadeFactory;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Interfaces\WidgetInterface;
use exface\Core\Interfaces\Widgets\iContainOtherWidgets;
use exface\Core\Widgets\InputCustom;
use exface\Core\Widgets\Button;
use exface\Core\Interfaces\Widgets\iFillEntireContainer;
use axenox\GenAI\Factories\AiFactory;
use axenox\GenAI\Interfaces\AiAgentInterface;
use axenox\GenAI\Widgets\parts\MessageRoles;
use exface\Core\Interfaces\Actions\ActionInterface;

/**
 * Chat with an AI agent inside a page or dialog.
 * 
 * Set `agent_alias` to choose the agent. Place the chat in a split panel to
 * show it alongside other widgets; the chat follows the width of its pane.
 * The toolbar offers New conversation and Rate by default.
 * Local data writes by tools automatically refresh affected widgets using the standard action-effect
 * mechanism. Pending UI edits are not treated as saved by the agent.
 *
 * ```json
 * {
 *     "widget_type": "axenox.GenAI.AIChat",
 *     "object_alias": "exface.Core.DUMMY",
 *     "agent_alias": "axenox.GenAI.workbench_ai_assistant"
 * }
 *
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class AIChat extends InputCustom implements iFillEntireContainer
{
    private const RATE_ACTION = 'axenox.GenAI.AiConversationRateDialog';
    
    private $aiChatFacade = null;
    private $agentAlias = null;
    private ?AiAgentInterface $agent = null;

    private bool $allowToStartNewConversation = true;
    private bool $allowToRateConversation = true;
    private bool $allowToContinueConversation = true;
    
    private bool $chatButtonsInitialized = false;
    private ?Button $buttonToStartNewConversation = null;
    private ?Button $buttonToContinueConversation = null;
    private ?Button $buttonToRateConversation = null;

    private string $introMessage = '';
    private array $promptSuggestionsWidget = [];

    private ?UxonObject $messageStyles = null;

    private bool $uploadEnabled = false;
    private array $allowedFileExtensions = [];

    private ?bool $disabled = false;

    /**
     * {@inheritDoc}
     * @see \exface\Core\Widgets\InputCustom::init()
     */
    protected function init()
    {
        $this->setIncludeJsModules(['vendor/axenox/genai/Facades/js/AIChatMarkdown.js']);
        $this->setCssClass('exf-aichat');
        
        $this->setScriptToResize(<<<JS
        
            setTimeout(function(jqSelf){
                var jqParent = jqSelf.parent();
                var iHeightP = jqParent.innerHeight();
                if (iHeightP > 0 && iHeightP > (jqSelf.height() + 4)) {
                    jqSelf.height(iHeightP);
                }
            }, 100, $('#{$this->getIdOfDeepChat()}'));
JS);
        
        // Get/set value
        $this->setScriptToSetValue("$('#{$this->getIdOfDeepChat()}').data('exf-value', [#~mValue#])");
        $this->setScriptToGetValue("$('#{$this->getIdOfDeepChat()}').data('exf-value')");

        // Disable/enable
        // The bound attribute supplies prompt context; the chat does not edit it.
        $this->setDisabled(false);
    }

    /**
     * {@inheritDoc}
     * @see InputCustom::getScriptToDisable()
     * @return string
     */
    public function getScriptToDisable() : ?string
    {
        return parent::getScriptToDisable() ?? $this->buildJsSetSubmitDisabled(true);
    }

    /**
     * {@inheritDoc}
     * @see InputCustom::getScriptToEnable()
     * @return string
     */
    public function getScriptToEnable() : ?string
    {
        return parent::getScriptToEnable() ?? $this->buildJsSetSubmitDisabled(false);
    }

    /**
     * Builds the script that updates the chat's submit lock.
     *
     * @param bool $disabled
     * @return string
     */
    private function buildJsSetSubmitDisabled(bool $disabled) : string
    {
        $chatId = json_encode($this->getIdOfDeepChat());
        $disabledJs = json_encode($disabled);
        return <<<JS
(function (chat) {
    if (!chat) return;
    chat.exfSubmitDisabled = {$disabledJs};
    chat.classList.toggle('exf-aichat-disabled', chat.exfSubmitDisabled);
    if (chat.applySubmitState) {
        chat.applySubmitState();
    } else {
        chat.disableSubmitButton?.(chat.exfSubmitDisabled);
    }
})(document.getElementById({$chatId}));
JS;
    }

    /**
     * Include responsive chat styles even when the widget defines custom CSS.
     *
     * {@inheritDoc}
     * @see \exface\Core\Widgets\InputCustom::getCss()
     */
    public function getCss() : ?string
    {
        $customCss = parent::getCss();

        return <<<CSS
.deep-chat-wrapper {
    position: relative;
}

.deep-chat-wrapper > deep-chat.exf-aichat-disabled {
    filter: grayscale(1);
    opacity: 0.6;
}

.deep-chat-wrapper > deep-chat {
    display: block;
    box-sizing: border-box;
    width: 100%;
    border: none !important;
}

.exf-aichat-history-loading:not([hidden]) {
    position: absolute;
    inset: 0;
    z-index: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    pointer-events: none;
}

.exf-aichat-history-loading > span {
    display: inline-flex;
    align-items: center;
    gap: 0.6em;
    padding: 0.6em 0.9em;
    border-radius: 0.5em;
    background: Canvas;
    color: CanvasText;
    box-shadow: 0 1px 5px #0003;
}

.exf-aichat-history-loading > span::before {
    content: "";
    width: 1em;
    height: 1em;
    border: 0.15em solid currentColor;
    border-inline-end-color: transparent;
    border-radius: 50%;
}

.exf-aichat-history-status {
    position: absolute;
    inset-block-start: 0;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip-path: inset(50%);
}

@media (prefers-reduced-motion: no-preference) {
    .exf-aichat-history-loading > span::before {
        animation: exf-aichat-history-spin 0.8s linear infinite;
    }
}

@keyframes exf-aichat-history-spin {
    to { transform: rotate(360deg); }
}

{$customCss}
CSS;
    }

    protected function getIdOfDeepChat() : string
    {
        return $this->getId() . '_deepchat';
    }

    /**
     * Keeps chat requests on the page's origin while preserving the installation path.
     *
     * @return string
     */
    private function getChatEndpointPath() : string
    {
        return rtrim(parse_url($this->getAiChatFacade()->buildUrlToFacade(), PHP_URL_PATH), '/');
    }

    /**
     * {@inheritDoc}
     * @see InputCustom::hasToolbars()
     * @return bool
     */
    public function hasToolbars() : bool
    {
        if (! $this->chatButtonsInitialized) {
            $this->chatButtonsInitialized = true;
            if ($this->allowToStartNewConversation) {
                $this->getToolbarMain()->addButton($this->getButtonToStartNewConversation());
            }
            if ($this->allowToContinueConversation && $this->agentAlias !== null && $this->agentAlias !== '') {
                $this->getToolbarMain()->addButton($this->getButtonToContinueConversation());
            }
            if ($this->allowToRateConversation) {
                $this->getToolbarMain()->addButton($this->getButtonToRateConversation());
            }
        }
        return parent::hasToolbars();
    }

    /**
     * Returns the built-in button that starts a new conversation.
     *
     * @return Button
     */
    public function getButtonToStartNewConversation() : Button
    {
        if ($this->buttonToStartNewConversation === null) {
            $translator = $this->getWorkbench()->getApp('axenox.GenAI')->getTranslator();
            $this->buttonToStartNewConversation = $this->createConversationButton(new UxonObject([
                'caption' => $translator->translate('WIDGET.AICHAT.NEW_CAPTION'),
                'hint' => $translator->translate('WIDGET.AICHAT.NEW_HINT'),
                'icon' => 'plus',
                'action' => [
                    'alias' => 'exface.Core.CustomFacadeScript',
                    'script' => "document.getElementById(" . json_encode($this->getIdOfDeepChat()) . ")?.startNewConversation?.();"
                ]
            ]), 'newConversation', $this->allowToStartNewConversation);
        }
        return $this->buttonToStartNewConversation;
    }

    /**
     * Returns the built-in button that opens the saved conversation picker.
     *
     * @return Button
     */
    public function getButtonToContinueConversation() : Button
    {
        if ($this->buttonToContinueConversation !== null) {
            return $this->buttonToContinueConversation;
        }

        $translator = $this->getWorkbench()->getApp('axenox.GenAI')->getTranslator();
        $caption = $translator->translate('WIDGET.AICHAT.CONTINUE_CAPTION');
        $idPrefix = 'chat_history_' . substr(hash('sha256', $this->getId()), 0, 16) . '_';
        $ownerFilter = ['expression' => 'USER__USERNAME', 'comparator' => '==', 'value' => '=User()'];
        $typeFilter = ['expression' => 'TYPE', 'comparator' => '==', 'value' => 'agent'];
        $chatElementId = json_encode('[#element_id:' . $this->getId() . '#]', JSON_HEX_TAG | JSON_THROW_ON_ERROR);
        $deepChatId = json_encode($this->getIdOfDeepChat(), JSON_HEX_TAG | JSON_THROW_ON_ERROR);
        $uxon = new UxonObject([
            'caption' => $caption,
            'hint' => $translator->translate('WIDGET.AICHAT.CONTINUE_HINT'),
            'icon' => 'history',
            'object_alias' => 'axenox.GenAI.AI_CONVERSATION',
            'action' => [
                'alias' => 'exface.Core.ShowDialog',
                'prefill_with_input_data' => true,
                'prefill_data_refresh' => 'never',
                'prefill_with_filter_context' => false,
                'widget' => [
                    'widget_type' => 'Dialog',
                    'caption' => $caption,
                    'cacheable' => false,
                    'widgets' => [[
                        'widget_type' => 'DataTableResponsive',
                        'id' => $idPrefix . 'conversations',
                        'hide_caption' => true,
                        'multi_select' => false,
                        'paginate' => true,
                        'filters' => [
                            ['attribute_alias' => 'AI_AGENT__ALIAS_WITH_NS', 'comparator' => '==', 'hidden' => true, 'required' => true],
                            ['attribute_alias' => 'TITLE'],
                            ['attribute_alias' => 'DATE', 'widget_type' => 'RangeFilter']
                        ],
                        'lazy_loading_action' => [
                            'alias' => 'exface.Core.ReadData',
                            'update_filter_context' => false,
                            'filters' => ['operator' => 'AND', 'conditions' => [$ownerFilter, $typeFilter]],
                        ],
                        'columns' => [
                            ['attribute_alias' => 'STARTED_ON'],
                            ['attribute_alias' => 'TITLE'],
                            [
                                'attribute_alias' => 'AI_MESSAGE__UID:COUNT', 
                                'caption' => $translator->translate('WIDGET.AICHAT.CONTINUE_MSG_COUNT'),
                                'hint' => $translator->translate('WIDGET.AICHAT.CONTINUE_MSG_COUNT_HINT'),
                            ],
                        ],
                        'sorters' => [
                            ['attribute_alias' => 'STARTED_ON', 'direction' => 'DESC'],
                            ['attribute_alias' => 'UID', 'direction' => 'DESC'],
                        ],
                    ]],
                    'buttons' => [
                        [
                            'caption' => $caption,
                            'hint' => $translator->translate('WIDGET.AICHAT.RESUME_SELECTED_HINT'),
                            'icon' => 'play',
                            'input_widget_id' => $idPrefix . 'conversations',
                            'visibility' => WidgetVisibilityDataType::PROMOTED,
                            'align' => EXF_ALIGN_OPPOSITE,
                            'action' => [
                                'alias' => 'exface.Core.CustomFacadeScript',
                                'input_rows_min' => 1,
                                'input_rows_max' => 1,
                                'script' => <<<JS
(() => {
    const chat = document.getElementById({$chatElementId})?.querySelector('deep-chat')
        ?? document.getElementById({$deepChatId});
    chat.setConversationId(requestData.rows[0].UID);
})()
JS,
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        
        return $this->buttonToContinueConversation ??= $this->createConversationButton(
            $uxon,
            'continueConversation',
            $this->allowToContinueConversation && $this->agentAlias !== null && $this->agentAlias !== ''
        );
    }

    /**
     * Returns the built-in button that opens the rating dialog.
     *
     * @return Button
     */
    public function getButtonToRateConversation() : Button
    {
        if ($this->buttonToRateConversation === null) {
            $translator = $this->getWorkbench()->getApp('axenox.GenAI')->getTranslator();
            $this->buttonToRateConversation = $this->createConversationButton(new UxonObject([
                'object_alias' => 'axenox.GenAI.AI_CONVERSATION',
                'action' => [
                    'alias' => self::RATE_ACTION,
                    'prefill_data_refresh' => 'always'
                ]
            ]), 'rateConversation', $this->allowToRateConversation);
        }
        return $this->buttonToRateConversation;
    }

    /**
     * Creates a chat button without inserting it into a button group.
     *
     * @param UxonObject $uxon Button configuration.
     * @param string $widgetIdSuffix Suffix identifying the button within the chat.
     * @param bool $useToolbar Whether to use the toolbar as the button's parent.
     * @return Button
     */
    private function createConversationButton(UxonObject $uxon, string $widgetIdSuffix, bool $useToolbar) : Button
    {
        if ($useToolbar) {
            // Use the toolbar parent for IDs, without initializing the other built-in buttons.
            $initialized = $this->chatButtonsInitialized;
            $this->chatButtonsInitialized = true;
            try {
                $button = $this->getToolbarMain()->getButtonGroupFirst(EXF_ALIGN_DEFAULT)->createButton($uxon);
            } finally {
                $this->chatButtonsInitialized = $initialized;
            }
            $button->setId($this->getPage()->generateWidgetId($button, $widgetIdSuffix, false));
        } else {
            $button = WidgetFactory::createFromUxon($this->getPage(), $uxon, $this, $this->getButtonWidgetType());
        }
        $button->setInputWidget($this);
        return $button;
    }

    /**
     * Supplies the active agent to the picker or the conversation UID to the rating dialog.
     *
     * {@inheritDoc}
     * @see InputCustom::getScriptToGetData()
     * @param ActionInterface|null $action
     * @return string|null
     */
    public function getScriptToGetData(?ActionInterface $action) : ?string
    {
        if ($action !== null && $this->buttonToContinueConversation !== null
            && $action->isDefinedInWidget() && $action->getWidgetDefinedIn() === $this->buttonToContinueConversation) {
            $chatId = json_encode($this->getIdOfDeepChat(), JSON_HEX_TAG | JSON_THROW_ON_ERROR);
            $objectId = json_encode($action->getMetaObject()->getId());
            return <<<JS
(() => {
    const agent = document.getElementById({$chatId})?.getAgentSelector?.();
    return {
        oId: {$objectId},
        rows: [],
        filters: {
            operator: 'AND',
            conditions: [{expression: 'AI_AGENT__ALIAS_WITH_NS', comparator: '==', value: agent?.split(':', 1)[0] ?? ''}]
        }
    };
})()
JS;
        }
        if ($action === null || strcasecmp($action->getAliasWithNamespace(), self::RATE_ACTION) !== 0) {
            return $action === null ? null : parent::getScriptToGetData($action);
        }
        $chatId = json_encode($this->getIdOfDeepChat());
        $objectId = json_encode($action->getMetaObject()->getId());
        return <<<JS
(function () {
    const uid = document.getElementById({$chatId})?.conversationId;
    return {oId: {$objectId}, rows: uid ? [{UID: uid}] : []};
})()
JS;
    }

    /**
     * Builds the chat element and opts its text messages into Markian rendering.
     *
     * @return string
     */
    protected function buildHtmlDeepChat() : string
    {
        $introMessage = htmlspecialchars($this->getIntroMessage(), ENT_QUOTES, 'UTF-8');
        $loadingLabel = htmlspecialchars(
            $this->getWorkbench()->getApp('axenox.GenAI')->getTranslator()->translate('WIDGET.AICHAT.HISTORY_LOADING'),
            ENT_QUOTES,
            'UTF-8'
        );
        return <<<HTML

        <div class="deep-chat-wrapper" style="height: 100%">
            <deep-chat 
                mixedFiles='{$this->getMixedFilesAttributeValue()}'
                id='{$this->getIdOfDeepChat()}'
                class='exf-aichat'
                connect='{
                    "url": "{$this->getChatEndpointPath()}/{$this->getAgentAlias()}/deepchat",
                    "method": "POST",
                    "additionalBodyProps": {
                        "object": "{$this->getMetaObject()->getAliasWithNamespace()}",
                        "page": "{$this->getPage()->getAliasWithNamespace()}",
                        "widget": "{$this->getId()}"
                    }
                }'
                errorMessages='{
                    "displayServiceErrorMessages": true,
                    "overrides": {
                    "default": "Fehler bitte erneut versuchen",
                    "service": "Dienstfehler",
                    "speechToText": "Spracherkennung fehlgeschlagen"
                    }
                }'

                introMessage='{$introMessage}'
                requestBodyLimits='{"maxMessages": 1}'
                remarkable='{"exfMarkian": true}'
                chatStyle='{"background": "transparent", "border": "none"}'
                messageStyles='{
                    "default": {
                      "shared": {
                        "bubble": { "maxWidth": "90%" }
                      }
                    },
                    "html": {
                        "shared": {
                            "bubble": {
                                "backgroundColor": "unset", 
                                "padding": "0px"
                            }
                        }
                    }
                  }'
            ></deep-chat>
            <div class="exf-aichat-history-loading" aria-hidden="true" hidden><span>{$loadingLabel}</span></div>
            <div class="exf-aichat-history-status" role="status"></div>

        </div>
    HTML;
    }

    /**
     * Initializes the chat history, reset control and code copy buttons.
     *
     * @return string
     */
    protected function buildJsDeepChatInit() : string
    {
        $suggestions = '';
        foreach ($this->getPromptSuggestions() as $s){
            $suggestions .= ($suggestions ? ', ' : '') . "{ html: `<button class=\"deep-chat-button deep-chat-suggestion-button\" style=\"border-style: dashed\">{$s}</button>`, role: 'ai' }";
        }
        $chatId = json_encode($this->getIdOfDeepChat());
        $agentSelector = json_encode($this->getAgentAlias(), JSON_HEX_TAG | JSON_THROW_ON_ERROR);
        $widgetId = json_encode($this->getId(), JSON_HEX_TAG | JSON_THROW_ON_ERROR);
        $pageAlias = json_encode($this->getPage()->getAliasWithNamespace(), JSON_HEX_TAG | JSON_THROW_ON_ERROR);
        $actionPerformed = \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::EVENT_NAME_ACTIONPERFORMED;
        $chatUrl = json_encode($this->getChatEndpointPath(), JSON_HEX_TAG | JSON_THROW_ON_ERROR);
        $introMessage = json_encode($this->getIntroMessage(), JSON_HEX_TAG | JSON_THROW_ON_ERROR);
        $loadError = json_encode(
            $this->getWorkbench()->getApp('axenox.GenAI')->getTranslator()->translate('WIDGET.AICHAT.RESUME_ERROR'),
            JSON_HEX_TAG | JSON_THROW_ON_ERROR
        );
        $logIdLabel = json_encode(
            'Log-ID',
            JSON_HEX_TAG | JSON_THROW_ON_ERROR
        );
        $requestDataJs = '';
        if ($this->isBoundToAttribute()) {
            $objectId = json_encode($this->getMetaObject()->getId());
            $attribute = json_encode($this->getAttributeAlias());
            $requestDataJs = <<<JS
                const data = {
                    oId: {$objectId},
                    rows: [{ [{$attribute}]: $(chat).data('exf-value') }]
                };
                if (body instanceof FormData) {
                    body.set('data', JSON.stringify(data));
                } else {
                    body.data = data;
                }
JS;
        }

        return <<<JS

        (function () { 
            const chat = document.getElementById({$chatId});
            if (!chat) {
              console.error("AIChat element not found in DOM");
              return;
            }
            
            const chatUrl = {$chatUrl};
            const defaultAgent = {$agentSelector};
            const introMessage = {$introMessage};
            let activeChat = chat;

            function initChat(chat, agent = defaultAgent, history = null, conversationId = null) {
                if (chat.startNewConversation) return;
                let historyRequest = null;
                let requestedUid = null;
                let historyLoadFailed = false;
                // Deep Chat marks the submit button busy while waiting, then shows a stop icon while streaming.
                const hasActiveReply = () => Boolean(chat.shadowRoot?.querySelector('.input-button[aria-busy="true"], .input-button #stop-icon'));
                const isSubmitLocked = () => Boolean(chat.exfSubmitDisabled || historyRequest || historyLoadFailed);
                const applySubmitState = () => {
                    const indicator = chat.nextElementSibling;
                    if (indicator?.classList.contains('exf-aichat-history-loading')) {
                        indicator.hidden = historyRequest === null;
                        const status = indicator.nextElementSibling;
                        const message = indicator.hidden ? '' : indicator.textContent;
                        if (status.textContent !== message) status.textContent = message;
                    }
                    chat.disableSubmitButton(isSubmitLocked());
                };
                chat.applySubmitState = applySubmitState;
                chat.addEventListener('render', applySubmitState, {once: true});
                if (chat.exfSubmitDisabled) applySubmitState();
                chat.validateInput = (text, files, programmatic) =>
                    !isSubmitLocked() && Boolean(programmatic || text?.trim() || files?.length);
                chat.history = history ?? [{$suggestions}];
                chat.requestInterceptor = (requestDetails) => {
                    const body = requestDetails.body;
                    if (body instanceof FormData) {
                        if (chat.conversationId) body.set('conversation', chat.conversationId);
                    } else {
                        body.conversation = chat.conversationId ?? null;
                    }
                    {$requestDataJs}
                    return requestDetails;
                };
                chat.responseInterceptor = (message) => {
                    try {
                        const aEffects = Array.isArray(message.effects) ? message.effects : [];
                        if (aEffects.length > 0) {
                            $(document).trigger('{$actionPerformed}', [{
                                trigger_widget_id: {$widgetId},
                                page_alias: {$pageAlias},
                                effects: aEffects,
                                refresh_widgets: [],
                                refresh_not_widgets: [],
                                reset_widgets: []
                            }]);
                        }
                    } catch (oError) {
                        console.error('Could not apply AIChat refresh effects', oError);
                    }
                    if (message.errorMessage && !message.error) {
                        message.error = message.errorMessage;
                    }
                    if (!message.error && message.conversation) {
                        conversationId = message.conversation;
                    }
                    return [message, ...(Array.isArray(message.additionalMessages) ? message.additionalMessages : [])];
                };
                function replaceChat(nextAgent, uid = null, messages = null, resolvedAgent = nextAgent) {
                    if (chat !== activeChat || !chat.isConnected) return;
                    // Pending history loads and replies belong to the old instance.
                    historyRequest?.abort();
                    const replacement = chat.cloneNode(false);
                    const connect = JSON.parse(chat.getAttribute('connect'));
                    connect.url = chatUrl + '/' + encodeURIComponent(resolvedAgent) + '/deepchat';
                    replacement.setAttribute('connect', JSON.stringify(connect));
                    if (uid === null) {
                        replacement.setAttribute('introMessage', introMessage);
                    } else {
                        replacement.removeAttribute('introMessage');
                    }
                    replacement.exfSubmitDisabled = chat.exfSubmitDisabled;
                    $(replacement).data('exf-value', $(chat).data('exf-value'));
                    chat.copyObserver?.disconnect();
                    initChat(replacement, nextAgent, messages, uid);
                    activeChat = replacement;
                    chat.replaceWith(replacement);
                    replacement.applySubmitState();
                    {$this->getScriptToResize()}
                }

                chat.startNewConversation = () => {
                    if (chat !== activeChat) return activeChat.startNewConversation();
                    replaceChat(agent);
                };
                chat.getAgentSelector = () => chat === activeChat ? agent : activeChat.getAgentSelector();
                chat.selectAgent = (nextAgent) => {
                    if (chat !== activeChat) return activeChat.selectAgent(nextAgent);
                    if (typeof nextAgent === 'string' && nextAgent && nextAgent !== agent) {
                        replaceChat(nextAgent);
                    }
                };
                chat.setConversationId = async (uid) => {
                    if (chat !== activeChat) return activeChat.setConversationId(uid);
                    if (typeof uid !== 'string' || !uid || uid === requestedUid || !chat.isConnected || hasActiveReply()) return null;
                    historyRequest?.abort();
                    if (uid === conversationId) {
                        historyRequest = null;
                        requestedUid = null;
                        historyLoadFailed = false;
                        applySubmitState();
                        return true;
                    }
                    const request = new AbortController();
                    historyRequest = request;
                    requestedUid = uid;
                    historyLoadFailed = false;
                    applySubmitState();
                    let sLogId = '';
                    try {
                        const url = chatUrl + '/' + encodeURIComponent(agent) + '/history?conversation=' + encodeURIComponent(uid);
                        const response = await fetch(url, {signal: request.signal});
                        if (!response.ok) {
                            if (response.headers.get('Content-Type')?.includes('application/json')) {
                                const oError = await response.json();
                                if (typeof oError?.logId === 'string') sLogId = oError.logId;
                            }
                            throw new Error('Chat history request failed (' + response.status + ').');
                        }
                        const messages = await response.json();
                        if (!Array.isArray(messages)) throw new Error('Invalid chat history response.');
                        const resolvedAgent = response.headers.get('X-AiChat-Agent') || agent;
                        if (request.signal.aborted || historyRequest !== request || !chat.isConnected || hasActiveReply()) return null;
                        replaceChat(agent, uid, messages, resolvedAgent);
                        return true;
                    } catch (error) {
                        if (request.signal.aborted || historyRequest !== request || !chat.isConnected) return null;
                        console.error('Could not load chat history', error);
                        historyLoadFailed = true;
                        chat.addMessage({error: {$loadError} + (sLogId ? ' (' + {$logIdLabel} + ': ' + sLogId + ')' : '')});
                        return false;
                    } finally {
                        if (historyRequest === request) {
                            historyRequest = null;
                            requestedUid = null;
                            if (chat.isConnected) applySubmitState();
                        }
                    }
                };
                Object.defineProperty(chat, 'conversationId', {
                    get: () => chat === activeChat ? conversationId : activeChat.conversationId,
                    set: (uid) => { chat.setConversationId(uid); }
                });
                initPreCopyObserver(chat);
            }
            
            function addCopyButtonsToPre(root) {
                if (!root || !root.querySelectorAll) {
                    return;
                }
            
                root.querySelectorAll('pre').forEach((pre) => {
                    // Markian may still replace the source block with highlighted code or a diagram.
                    if (pre.dataset.copyButtonInitialized === 'true' || pre.closest('exf-ai-markdown[data-rendering]')) {
                        return;
                    }
                    pre.dataset.copyButtonInitialized = 'true';
            
                    const parent = pre.parentNode;
                    if (!parent) {
                        return;
                    }
                    
                    pre.style.marginTop = '2px';
            
                    const wrapper = document.createElement('div');
                    wrapper.style.display = 'flex';
                    wrapper.style.flexDirection = 'column';
                    wrapper.style.alignItems = 'stretch';
                    wrapper.style.gap = '6px';
                    wrapper.style.margin = '8px 0';
            
                    const toolbar = document.createElement('div');
                    toolbar.style.display = 'flex';
                    toolbar.style.justifyContent = 'flex-end';
                    toolbar.style.alignItems = 'center';
            
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.textContent = 'Copy';
                    button.setAttribute('aria-label', 'Code kopieren');
                    button.style.display = 'inline-flex';
                    button.style.alignItems = 'center';
                    button.style.justifyContent = 'center';
                    button.style.height = '28px';
                    button.style.padding = '0 12px';
                    button.style.fontSize = '12px';
                    button.style.fontWeight = '500';
                    button.style.lineHeight = '1';
                    //button.style.boxShadow = '2px 2px 4px rgba(0,0,0,0.35)';
                    button.style.borderRadius = '8px';
                    button.style.cursor = 'pointer';
                    button.style.background = '#111';
                    button.style.color = '#fff';
                    //button.style.boxShadow = '0 2px 8px rgba(0,0,0,0.35)';
                    button.style.border = 'none';
                    button.style.outline = 'none';
                    button.style.backgroundClip = 'padding-box';
                    wrapper.style.gap = '0px';
                    toolbar.style.marginBottom = '2px';
                    
                    button.addEventListener('mouseenter', () => {
                        button.style.background = '#1b1b1b';
                    });
            
                    button.addEventListener('mouseleave', () => {
                        button.style.background = '#111';
                    });
            
                    button.addEventListener('click', async () => {
                        const codeEl = pre.querySelector('code');
                        const textToCopy = codeEl ? codeEl.innerText : pre.innerText.trim();
            
                        try {
                            await navigator.clipboard.writeText(textToCopy);
                            const originalText = button.textContent;
                            button.textContent = 'Copied';
                            setTimeout(() => {
                                button.textContent = originalText;
                            }, 1500);
                        } catch (error) {
                            console.error('Copy failed', error);
                            button.textContent = 'Error';
                            setTimeout(() => {
                                button.textContent = 'Copy';
                            }, 1500);
                        }
                    });
            
                    toolbar.appendChild(button);
            
                    parent.insertBefore(wrapper, pre);
                    wrapper.appendChild(toolbar);
                    wrapper.appendChild(pre);
                });
            }
            
            function initPreCopyObserver(chatEl) {
                if (!chatEl || chatEl.copyObserverInitDone) {
                    return;
                }
            
                const tryAttachObserver = () => {
                    const root = chatEl.shadowRoot;
                    if (!root) {
                        return false;
                    }
            
                    addCopyButtonsToPre(root);
            
                    const observer = new MutationObserver(() => {
                        addCopyButtonsToPre(root);
                    });
            
                    observer.observe(root, {
                        childList: true,
                        subtree: true,
                        attributes: true,
                        attributeFilter: ['data-rendering']
                    });
            
                    chatEl.copyObserverInitDone = true;
                    chatEl.copyObserver = observer;
                    return true;
                };
            
                if (tryAttachObserver()) {
                    return;
                }
            
                const waitForShadowRoot = () => {
                    if (tryAttachObserver()) {
                        return;
                    }
                    if (chatEl.isConnected) setTimeout(waitForShadowRoot, 100);
                };
            
                waitForShadowRoot();
            }
            
            const initConnectedChat = () => {
                if (chat.isConnected) initChat(chat);
            };
            if (customElements.get('deep-chat')) {
                initConnectedChat();
            } else {
                customElements.whenDefined('deep-chat').then(initConnectedChat);
            }
        
        })();        


JS;

    }

    /**
     * Alias of the agent to chat with - with namespace for agents from apps and without for local agents
     * 
     * @uxon-property agent_alias
     * @uxon-type metamodel:axenox.GenAI.AI_AGENT:ALIAS_WITH_NS
     * @uxon-required true
     * 
     * @param string $alias
     * @return AIChat
     */
    protected function setAgentAlias(string $alias) : AIChat
    {
        $this->agentAlias = $alias;
        return $this;
    }

    /**
     * 
     * @return string
     */
    public function getAgentAlias() : string
    {
        return $this->agentAlias;
    }

    /**
     * defines examples of suggestions for the Prompt
     * 
     * @uxon-property prompt_suggestions
     * @uxon-type array
     * @uxon-required true
     * @uxon-template [""]
     * 
     * @param UxonObject $alias
     * @return AIChat
     */
    protected function setPromptSuggestions(UxonObject $suggestions) : AIChat
    {
        $array = $suggestions->getPropertiesAll();
        foreach ($array as $s) {
            if (!is_string($s)) {
                
                continue;
            }
        }

        $this->promptSuggestionsWidget = $array;
        return $this;
    }

    protected function getPromptSuggestionsFromAgent() : array 
    {
        if(! $this->agent){
            $this->agent = AiFactory::createAgentFromString($this->getWorkbench(), $this->getAgentAlias());
        }
        return $this->agent->getPromptSuggestions();
    }

    public function getPromptSuggestions() : array
    {
        $all = array_merge(
        $this->promptSuggestionsWidget ?? [],
            $this->getPromptSuggestionsFromAgent() ?? []
        );

        return $all;

    }


    /**
     * Show the New chat button to let users start a separate chat with the same agent.
     * 
     * @uxon-property allow_to_start_new_conversation
     * @uxon-type boolean
     * @uxon-default true
     * 
     * @param bool $value
     * @return AIChat
     */
    protected function setAllowToStartNewConversation(bool $value) : AIChat
    {
        $this->allowToStartNewConversation = $value;
        return $this;
    }

    /**
     * Show the Rate button to let users add or edit a rating for the current conversation.
     * 
     * @uxon-property allow_to_rate_conversation
     * @uxon-type boolean
     * @uxon-default true
     * 
     * @param bool $value
     * @return AIChat
     */
    protected function setAllowToRateConversation(bool $value) : AIChat
    {
        $this->allowToRateConversation = $value;
        return $this;
    }

    /**
     * Show the Load chat button to reopen saved chats with the selected agent.
     * 
     * Conversations saved with another version are listed but cannot be continued.
     * 
     * @uxon-property allow_to_continue_conversation
     * @uxon-type boolean
     * @uxon-default true
     * 
     * @param bool $value
     * @return AIChat
     */
    protected function setAllowToContinueConversation(bool $value) : AIChat
    {
        $this->allowToContinueConversation = $value;
        return $this;
    }

    /**
     * Show an introductory Markdown note at the start of each new conversation.
     * 
     * @uxon-property intro_message
     * @uxon-type string
     * 
     * @param string $var Markdown text for the introductory note.
     * @return AIChat
     */
    protected function setIntroMessage(string $var) : AIChat
    {
        $this->introMessage = $var;
        
        return $this;
    }

    /**
     * Enable or disable uploads.
     *
     * @uxon-property upload_enabled
     * @uxon-type boolean
     * @uxon-default true
     *
     * @param bool $value
     * @return AIChat
     */
    public function setUploadEnabled(bool $value) : AIChat
    {
        $this->uploadEnabled = $value;
        return $this;
    }

    /**
     * Configure allowed upload file extensions.
     *
     * @uxon-property allowed_file_extensions
     * @uxon-type array
     * @uxon-required false
     * @uxon-template [".pdf"]
     *
     * @param array $value
     * @return AIChat
     */
    protected function setAllowedFileExtensions(array $value) : AIChat
    {
        $this->allowedFileExtensions = $this->normalizeAllowedFileExtensions($value);
        return $this;
    }

    /**
     * Normalize allowed file extensions to .ext lowercase strings without duplicates.
     *
     * @param mixed $formats
     * @return array
     */
    private function normalizeAllowedFileExtensions($formats) : array
    {
        if (is_string($formats)) {
            $formats = preg_split('/[\s,;]+/', $formats) ?: [];
        }

        if (! is_array($formats)) {
            return [];
        }

        $normalized = [];
        foreach ($formats as $format) {
            if (! is_string($format)) {
                continue;
            }

            $ext = trim(strtolower($format));
            if ($ext === '') {
                continue;
            }
            if ($ext[0] !== '.') {
                $ext = '.' . $ext;
            }
            if (! preg_match('/^\.[a-z0-9]+$/', $ext)) {
                continue;
            }

            $normalized[$ext] = true;
        }

        return array_keys($normalized);
    }

    protected function getMixedFilesAttributeValue() : string
    {
        if (! $this->uploadEnabled) {
            return 'false';
        }

        if (empty($this->allowedFileExtensions)) {
            return 'true';
        }

        $config = [
            'files' => [
                'acceptedFormats' => implode(',', $this->allowedFileExtensions)
            ]
        ];

        return json_encode($config, JSON_UNESCAPED_SLASHES) ?: 'true';
    }

    /**
     * Returns the Deep Chat intro configuration as JSON.
     *
     * @return string
     */
    protected function getIntroMessage() : string
    {
        $text = $this->introMessage;
        if (trim($text) !== '') {
            $lines = preg_split('/\r\n|\r|\n/', $text);
            $text = "> " . implode("\n> ", $lines);
        }
        return json_encode(['text' => $text], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * defines examples of suggestions for the Prompt
     * 
     * @uxon-property message_styles
     * @uxon-type UxonObject
     * @uxon-required true
     * @uxon-template {}
     * 
     * @param UxonObject $uxon
     * @return AIChat
     */
    protected function setMessageStyles(UxonObject $var) : AIChat
    {
        //$test = new MessageRoles($this, $var);
        $this->messageStyles = $var;
        return $this;
    }
    

    /**
     * 
     * @return AiChatFacade
     */
    protected function getAiChatFacade() : AiChatFacade
    {
        if ($this->aiChatFacade === null) {
            $this->aiChatFacade = FacadeFactory::createFromString(AiChatFacade::class, $this->getWorkbench());
        }
        return $this->aiChatFacade;
    }

    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Widgets\iFillEntireContainer::getAlternativeContainerForOrphanedSiblings()
     */
    public function getAlternativeContainerForOrphanedSiblings() : ?iContainOtherWidgets
    {
        if ($this->getParent() && $this->getParent() instanceof iContainOtherWidgets) {
            return $this->getParent();
        }
        
        return null;
    }

    /**
     * Override getHtml() here to render the DeepChat domElement after all changes to widget and facade
     * element were definitely applied. Calling it inside init() is too early!
     * 
     * @see \exface\Core\Widgets\InputCustom::getHtml()
     */
    public function getHtml() : ?string
    {
        return $this->buildHtmlDeepChat();
    }

    /**
     *
     * @see InputCustom::getScriptToInit()
     */
    public function getScriptToInit() : ?string
    {
        return $this->buildJsDeepChatInit() . parent::getScriptToInit();
    }

    /**
     * {@inheritDoc}
     * @see Input::isDisabled()
     */
    public function isDisabled(): ?bool
    {
        if ($this->isReadonly()) {
            return true;
        }
        return $this->disabled;
    }

    /**
     * Set to TRUE to disable the chat
     * 
     * In contrast to input widgets `AiChat` will not get disabled automatically if it is bound to a non-editable
     * attribute. The chat does not modify the attribute - in just uses it. If disabling is really needed, the
     * `AiChat` must be disabled explicitly.
     * 
     * @see Input::setDisabled()
     */
    public function setDisabled(?bool $trueOrFalseOrNull, string $reason = null) : WidgetInterface
    {
        $this->disabled = $trueOrFalseOrNull;
        return parent::setDisabled($trueOrFalseOrNull, $reason);
    }
}