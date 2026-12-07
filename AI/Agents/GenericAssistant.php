<?php
namespace axenox\GenAI\AI\Agents;

use axenox\GenAI\Common\AbstractAiTaskHandler;
use axenox\GenAI\Common\AiResponse;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Common\ToolBox;
use axenox\GenAI\Common\DataQueries\AiQuery;
use axenox\GenAI\Exceptions\AiAgentRuntimeError;
use axenox\GenAI\Exceptions\AiConceptRenderingError;
use axenox\GenAI\Exceptions\AiPromptError;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Exceptions\AiTimeoutError;
use axenox\GenAI\Events\OnAiQueryResponseReceivedEvent;
use axenox\GenAI\Interfaces\AiConceptInterface;
use axenox\GenAI\Interfaces\AiConversationInterface;
use axenox\GenAI\Uxon\AiAgentUxonSchema;
use exface\Core\CommonLogic\UxonObject;
use axenox\GenAI\Factories\AiFactory;
use exface\Core\DataTypes\BooleanDataType;
use exface\Core\DataTypes\DateTimeDataType;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\Factories\DataConnectionFactory;
use axenox\GenAI\Interfaces\AiAgentInterface;
use axenox\GenAI\Interfaces\AiConnectorInterface;
use axenox\GenAI\Interfaces\AiPromptInterface;
use axenox\GenAI\Interfaces\AiResponseInterface;
use exface\Core\Formulas\DateTime;
use exface\Core\Interfaces\AppInterface;
use axenox\GenAI\Interfaces\AiQueryInterface;
use exface\Core\Templates\BracketHashStringTemplateRenderer;
use exface\Core\Templates\Placeholders\AppPlaceholders;
use exface\Core\Templates\Placeholders\ConfigPlaceholders;
use exface\Core\Templates\Placeholders\DataRowPlaceholders;
use exface\Core\Templates\Placeholders\FormulaPlaceholders;
use exface\Core\Templates\Placeholders\TaskParamsPlaceholders;

/**
 * Generic chat assistant with configurable system prompt
 * 
 * ## Examples
 * 
 * ```json
 * {
 *   "instructions": "Answer questions about this schema:\n\n[#metamodel_dbml#]",
 *   "concepts": {
 *     "metamodel_dbml": {
 *       "class": "\\axenox\\GenAI\\AI\\Concepts\\MetamodelDbmlConcept",
 *       "object_filters": {
 *         "operator": "AND",
 *         "conditions": [
 *           {"expression": "APP__ALIAS", "comparator": "==", "value": "exface.Core"}
 *         ]
 *       }
 *     }
 *   }
 * }
 * 
 * ```
 * 
 * @author Andrej Kabachnik
 */
class GenericAssistant extends AbstractAiTaskHandler implements AiAgentInterface
{
    private $systemPrompt = null;
    
    private $sampleSystemPrompt = null;

    private $systemPromptRendered = null;

    private $conceptConfig = [];

    private $dataConnectionAlias = null;

    private $dataConnection = null;

    private $responseJsonSchema = null;

    private $devMode = null;

    private $responseAnswerPath = null;

    private $responseTitlePath = null;

    /** @var UxonObject[] */
    private array $conceptToolsUxon = [];

    /** @var AiConceptInterface[]|null */
    protected ?array $concepts = null;

    private $maxNumberOfCalls = 10;

    private int $maxThinkingTimeSeconds = 600;

    private ?float $thinkingDeadline = null;

    private $promptSuggestions = [];

    /**
     * Maximum thinking time in seconds for one prompt, including preparation and tool calls.
     * 
     * Increase this positive value for agents that need longer to answer. On timeout, the chat
     * keeps the conversation and asks the user to type "continue". Running tools are allowed
     * to finish before stopping. Separate web-server and proxy timeouts still apply.
     * This is not a model reasoning-token budget.
     * 
     * @uxon-property max_thinking_time_seconds
     * @uxon-type integer
     * @uxon-default 600
     * 
     * @param int $seconds
     * @return AiAgentInterface
     */
    protected function setMaxThinkingTimeSeconds(int $seconds) : AiAgentInterface
    {
        if ($seconds <= 0) {
            throw new UnexpectedValueException('max_thinking_time_seconds must be a positive integer.');
        }
        $this->maxThinkingTimeSeconds = $seconds;
        return $this;
    }

    /**
     * Initializes all configured prompt components once.
     * TODO why do we need this inner state of the GenericAssistant defined by the $prompt? It interferes with the idea
     * of handling prompts independently. We should move back to explicit prompt dependency in getConcepts() and
     * probably getSkills() too. In the case of getSkills() we could also leave each skill prompt-independent, but
     * give Skill::getInstructions() the $prompt as argument underlining that the instruction rendering actually needs
     * the prompt context - for concepts inside the skills.
     * 
     * @param AiPromptInterface $prompt
     * @return void
     */
    protected function init(AiPromptInterface $prompt) : void
    {
        // Concepts depend on the prompt (the describe the context of it)
        $this->initConcepts($prompt);
        // Skills may have concepts too
        $this->initSkills($prompt);
        // Tools are prompt-independent
        $this->initTools();
    }

    /**
     * {@inheritDoc}
     * @see AiAgentInterface::handle()
     */
    public function handle(AiPromptInterface $prompt) : AiResponseInterface
    {
        $this->thinkingDeadline = hrtime(true) / 1e9 + $this->maxThinkingTimeSeconds;
        // Leave time to persist the timeout and return the conversation UID.
        $executionLimit = $this->maxThinkingTimeSeconds + 30;
        set_time_limit($executionLimit);
        if ((int) ini_get('max_execution_time') !== $executionLimit) {
            throw new AiAgentRuntimeError($this, 'Could not set the AI agent execution time limit.');
        }
        $this->init($prompt);
        $conversation = AiFactory::createConversationFromPrompt($this, $prompt);
        try {
            if ($conversation->hasSystemPrompt()) {
                $systemPrompt = $conversation->getSystemPrompt();
            } else {
                $systemPrompt = $this->renderSystemPrompt($prompt);
            }
        } catch (\Throwable $e) {
            $e = new AiPromptError($this, $prompt, 'Failed to prepare AI prompt. ' . $e->getMessage(), null, $e);
            throw $conversation->saveError($e, $this->getTools(), $this->getResponseJsonSchema());
            /* TODO handle different errors differently
            $this->workbench->getLogger()->logException($e);
            return $this->createResponseUnavailable('Error contacting the assistant', $prompt, $e);
            */
        }

        // Now save the conversation messages for system and user prompts including all their metadata metadata
        try {
            if (! $conversation->hasSystemPrompt()) {
                $conversation->saveSystemPrompt($systemPrompt, $this->createSystemPromptMessageData());
            }
            $conversation->saveWarnings($this->toolWarnings);
            $conversation->saveUserPrompt(
                $prompt->getUserPrompt(),
                $prompt->getFiles()
            );
        } catch (\Throwable $e) {
            $e = new AiPromptError($this, $prompt, 'Failed to save AI conversation. ' . $e->getMessage(), null, $e);
            throw $conversation->saveError($e, $this->getTools(), $this->getResponseJsonSchema());
        }

        try {
            $query = $this->createQuery($conversation);
            $performedQuery = $this->getConnection()->query($query);
        } catch (\Throwable $e){
            $e = new AiPromptError($this, $prompt, 'Failed to query LLM. ' . $e->getMessage(), null, $e);
            throw $conversation->saveError($e, $this->getTools(), $this->getResponseJsonSchema());
        }
        
        try {
            $queryWithFinalResponse = $this->handleToolCalls($prompt, $performedQuery, $conversation);
        } catch (\Throwable $e){
            if (! $e instanceof AiToolRuntimeError) {
                $e = new AiPromptError($this, $prompt, 'Failed to call AI tools. ' . $e->getMessage(), null, $e);
            }
            throw $conversation->saveError($e, $this->getTools(), $this->getResponseJsonSchema());
        }
        try {
            $conversation->saveResponse($queryWithFinalResponse);
            $response = $this->parseDataQueryResponse($prompt, $queryWithFinalResponse, $conversation->getConversationId());
            $response->setConversation($conversation, $conversation->getGeneratedMessages());
            return $response;
        } catch (\Throwable $e) {
            $e = new AiPromptError($this, $prompt, 'Failed to process AI response. ' . $e->getMessage(), null, $e);
            throw $conversation->saveError($e, $this->getTools(), $this->getResponseJsonSchema());
        }
    }

    /**
     * Creates a new query from the active messages of the conversation - for every submission to the LLM.
     * 
     * Messages always pass through the conversation: the agent never builds the model context from its
     * own copies, so tool results saved in the conversation are automatically part of the next query.
     * 
     * @param AiConversationInterface $conversation
     * @return AiQuery
     */
    protected function createQuery(AiConversationInterface $conversation) : AiQuery
    {
        $this->checkThinkingDeadline();
        $query = new AiQuery($this->workbench, $conversation, $conversation->getMessagesActive());
        $query->setDeadline($this->thinkingDeadline);
        if ($this->hasResponseJsonSchema()) {
            $query->setResponseJsonSchema($this->getResponseJsonSchema());
            if ($path = $this->getResponseAnswerPath()) {
                $query->setResponseAnswerPath($path);
            }
        }
        foreach ($this->getTools() as $tool) {
            $query->addTool($tool);
        }
        return $query;
    }

    /**
     * Stops at safe boundaries without interrupting an executing tool.
     * 
     * @return void
     * @throws AiTimeoutError
     */
    protected function checkThinkingDeadline() : void
    {
        if ($this->thinkingDeadline !== null && hrtime(true) / 1e9 >= $this->thinkingDeadline) {
            throw new AiTimeoutError('AI agent thinking time limit reached.');
        }
    }

    /**
     * Processes tool-call batches in an LLM response and sends their results back to the LLM.
     *
     * When an LLM response to a connection query contains tool call requests, this method will invoke the
     * tools and send a new query with the results back to the LLM. This repeats in a loop while
     * responses contain tool calls, subject to the thinking deadline and maximum number of tool rounds.
     *
     * This method also coordinates conversation and tool-log persistence around the shared invocation lifecycle:
     * Each received response emits OnAiQueryResponseReceivedEvent before persistence or execution,
     * including the final response without tool calls.
     *
     * 1. Each LLM response containing a tool-call batch is saved as a separate conversation message.
     * 2. A separate tool-log entry is attempted before processing each call within the thinking deadline.
     * 3. The tool-log entry, if saved, is updated with the call's result, including ordinary tool failures.
     * 4. After processing the batch, its conversation message is updated with one result per call,
     *    including failure results for calls skipped because a limit was reached.
     *
     * Tool-log and batch-result persistence errors are reported as operational errors. Cancellation
     * or another exception that aborts the batch can prevent its completion and the next LLM query.
     * 
     * @param AiPromptInterface $prompt
     * @param AiQueryInterface $performedQuery
     * @param AiConversationInterface $conversation
     * @return AiQueryInterface
     * @throws AiPromptError|\Throwable
     */
    protected function handleToolCalls(AiPromptInterface $prompt, AiQueryInterface $performedQuery, AiConversationInterface $conversation) : AiQueryInterface
    {
        $numberOfCallResponses = 0;
        while (true) {
            $this->workbench->eventManager()->dispatch(new OnAiQueryResponseReceivedEvent($prompt, $performedQuery));
            if (! $performedQuery->hasToolCalls()) {
                break;
            }
            $numberOfCallResponses++;
            $aliases = [];
            foreach ($this->getTools() as $tool) {
                $aliases[$tool->getName()] = $tool->getAliasWithNamespace();
            }
            $toolCallMessage = $performedQuery->getResponseMessage();
            $requestedCalls = $performedQuery->getToolCalls();
            foreach ($requestedCalls as $call) {
                $call->setToolAlias($aliases[$call->getToolName()] ?? null);
            }
            $batchStarted = hrtime(true);
            $messageId = $conversation->saveToolCalls($toolCallMessage, $performedQuery)->getUid();
            $results = [];
            $timing = [];

            foreach ($requestedCalls as $call) {
                try {
                    $this->checkThinkingDeadline();
                } catch (AiTimeoutError $error) {
                    $error->setLogLevel(\exface\Core\Interfaces\Log\LoggerInterface::WARNING);
                    $results[$call->getCallId()] = (new AiToolResultString(
                        $this->workbench,
                        'Not executed: the thinking time limit was reached before this tool started. Request this tool again when continuing if it is still needed.',
                        null,
                        [],
                        [$error]
                    ))->setFailed(true);
                    continue;
                }
                $recordId = null;
                $started = DateTimeDataType::now();
                try {
                    $recordId = $conversation->saveToolCallStart($messageId, $call, ['started_on' => $started]);
                } catch (\Throwable $error) {
                    $conversation->reportOperationalError($error);
                }
                if ($numberOfCallResponses <= $this->maxNumberOfCalls) {
                    $result = $this->callTool($prompt, $call);
                    foreach ($this->getToolOperationalErrors() as $error) {
                        $conversation->reportOperationalError($error);
                    }
                } else {
                    $error = new \exface\Core\Exceptions\RuntimeException('Maximum number of tool rounds reached.');
                    $error->setLogLevel(\exface\Core\Interfaces\Log\LoggerInterface::WARNING);
                    $result = (new AiToolResultString($this->workbench, '', null, [], [$error]))->setFailed(true);
                }
                $finished = DateTimeDataType::now();
                $results[$call->getCallId()] = $result;
                $timing[$call->getCallId()] = [
                    'started_on' => $started, 'finished_on' => $finished,
                    'duration_ms' => $result->getDurationMs(), 'execution_arguments' => $call->getExecutionArguments()
                ];
                if ($recordId !== null) {
                    try {
                        $conversation->saveToolCallEnd($recordId, $result, ['finished_on' => $finished]);
                    } catch (\Throwable $error) {
                        $conversation->reportOperationalError($error);
                    }
                }
            }
            try {
                $conversation->saveToolResults($messageId, $results, ['call_timing' => $timing, 'duration_ms' => (hrtime(true) - $batchStarted) / 1000000]);
            } catch (\Throwable $error) {
                $conversation->reportOperationalError($error);
            }
            $this->checkThinkingDeadline();
            if ($numberOfCallResponses > $this->maxNumberOfCalls) {
                throw new AiPromptError($this, $prompt, 'Too many recursive tool-call responses from the LLM.');
            }
            // The next query contains the results, because they were saved in the conversation
            $nextQuery = $this->createQuery($conversation);
            $performedQuery = $this->getConnection()->query($nextQuery);
            if (! $performedQuery instanceof AiQueryInterface) {
                throw new AiPromptError($this, $prompt, 'AI connection returned an invalid query type: expecting instance of AiQueryInterface.');
            }
        }
        return $performedQuery;
    }

    /**
     * AI concepts to be used in the system prompt
     * 
     * Each concept is basically a plugin, that generates part of the system prompt. You can use it anywhere in your
     * prompt via placeholder
     * 
     * @uxon-property concepts
     * @uxon-type \axenox\GenAI\Common\AbstractConcept
     * @uxon-template {"placeholder_name": {"alias": ""}}
     * 
     * @param \exface\Core\CommonLogic\UxonObject $arrayOfConcepts
     * @return \axenox\GenAI\Interfaces\AiAgentInterface
     */
    protected function setConcepts(UxonObject $arrayOfConcepts) : AiAgentInterface
    {
        $this->conceptConfig = $arrayOfConcepts;
        $this->concepts = null;
        $this->systemPromptRendered = null;
        $this->tools = null;
        return $this;
    }

    
    /**
     * Configures reusable skills and resets derived concept tools.
     * 
     * @param UxonObject $skills
     * @return AiAgentInterface
     */
    protected function setSkills(UxonObject $skills) : AiAgentInterface
    {
        parent::setSkills($skills);
        $this->systemPromptRendered = null;
        return $this;
    }

    /**
     * Returns the configured concept definitions before rendering.
     * 
     * @return UxonObject|null
     */
    public function getRawConcepts() : ?UxonObject
    {
        if ($this->conceptConfig instanceof UxonObject) {
            return $this->conceptConfig;
        }
        return null;
    }


    /**
     * Initializes concepts after resolving contextual configuration placeholders.
     * 
     * Unknown placeholders are preserved for nested templates owned by the concept.
     * 
     * @param AiPromptInterface $prompt
     * @param BracketHashStringTemplateRenderer|null $configRenderer
     * @return void
     */
    protected function initConcepts(
        AiPromptInterface $prompt,
        ?BracketHashStringTemplateRenderer $configRenderer = null
    ) : void
    {
        if ($this->concepts !== null) {
            return;
        }

        $configRenderer = $configRenderer ?? $this->createPromptRenderer($prompt);
        // Allow other placeholders - in case they are filled by the concept itself (e.g. DataPrintoutConcept)
        $configRenderer->setIgnoreUnknownPlaceholders(true);
        $this->concepts = [];
        foreach ($this->conceptConfig as $placeholder => $uxon) {
            $json = $uxon->toJson();
            if (! $uxon->hasProperty('output')) {
                $json = $configRenderer->render($json);
            }

            $this->concepts[] = AiFactory::createConceptFromUxon(
                $this,
                $prompt,
                $placeholder,
                UxonObject::fromJson($json)
            );
        }
        $this->tools = null;
    }

    /**
     * Returns the initialized concepts.
     * 
     * @return AiConceptInterface[]
     */
    protected function getConcepts() : array
    {
        return $this->concepts ?? [];
    }

    /**
     * An introduction to explain the LLM, what the assistant is supposed to do.
     * 
     * ## Available placeholders
     * 
     * - `[#~app:#]` - get properties of the app, where the assistant is called from: e.g. `[#~app:alias#]`
     * - `[#~input:#]` - access the first row of the input data (e.g. data sent by the AIChat widget)
     * - `[#~prompt:#]` - any parameter sent with the pompt/task
     * - `[#~config:#]`
     * 
     * @uxon-property instructions
     * @uxon-type string
     * @uxon-template You are a helpful assistant, who will answer questions about the structure of the following database. Here is the DB schema in DBML: \n\n[#metamodel_dbml#] \n\nAnswer using the following locale [#=User('LOCALE')#]
     * 
     * @param string $text
     * @return \axenox\GenAI\Interfaces\AiAgentInterface
     */
    protected function setInstructions(string $text) : AiAgentInterface
    {
        $this->systemPrompt = $text;
        return $this;
    }
    
    /**
     * Override the configured instructions with sample instructions for a test run.
     * 
     * @uxon-property sample_system_prompt
     * @uxon-type string
     * 
     * @param string $text
     * @return AiAgentInterface
     */
    protected function setSampleSystemPrompt(string $text) : AiAgentInterface
    {
        $this->sampleSystemPrompt = $text;
        return $this;
    }

    /**
     * {@inheritDoc}
    * @see \axenox\GenAI\Interfaces\AiAgentInterface::renderSystemPrompt()
     */
    public function renderSystemPrompt(AiPromptInterface $prompt) : string
    {
        $renderer = $this->createPromptRenderer($prompt);
        $this->init($prompt);

        foreach ($this->getPlaceholderResolvers($prompt) as $placeholderResolver) {
            $renderer->addPlaceholder($placeholderResolver);
        }

        if ($this->systemPromptRendered === null) {
            try {
                
                if($this->sampleSystemPrompt){
                    $systemPrompt = $this->sampleSystemPrompt;
                } else {
                    $systemPrompt = $this->systemPrompt;
                }
                // Cleanup `\[` and `\~` escaping often added by WYSIWYG editors, but breaking our placeholders
                $this->systemPromptRendered = $renderer->render(MarkdownDataType::sanitizePlaceholders($systemPrompt ?? ''));
                $this->systemPromptRendered .= $this->renderSkills();
            } catch (\Throwable $e) {
                throw new AiConceptRenderingError($renderer, 'Cannot apply AI concepts. ' . $e->getMessage(), null, $e, $systemPrompt);
            }
        }
        return $this->systemPromptRendered;
    }

    /**
     * Returns an array of resolvers for placeholders in instructions.
     * 
     * Placeholders may be defined
     * 
     * - by the agent designer in the form of concepts (each concept replaces a placeholder)
     * - by the agent prototype itself in case it has its own special context - e.g. the axenox.IDE.SqlAdminAssistant
     * "knows" which data connection it is working with.
     * 
     * @param AiPromptInterface $prompt
     * @return AiConceptInterface[]
     */
    protected function getPlaceholderResolvers(AiPromptInterface $prompt) : array
    {
        return $this->getConcepts();
    }

    /**
     * Builds the persisted system-prompt metadata, including rendered skill lengths.
     * 
     * @return array<array-key,mixed>
     */
    protected function createSystemPromptMessageData() : array
    {
        $payload = new UxonObject([
            'tools' => [],
            'skills' => []
        ]);
        foreach ($this->getTools() as $tool) {
            $payload->appendToProperty('tools', $tool->exportUxonObject());
        }

        foreach ($this->getSkills() as $skill) {
            $skillUxon = $skill->exportUxonObject();
            $payload->appendToProperty('skills', new UxonObject([
                'alias' => $skillUxon instanceof UxonObject ? $skillUxon->getProperty('alias') : null,
                'placeholder' => $skill->getPlaceholder(),
                'length_chars' => mb_strlen($skill->getInstructions(), 'UTF-8')
            ]));
        }

        if ($this->hasResponseJsonSchema()) {
            $payload->setProperty('responseJsonSchema', $this->getResponseJsonSchema());
        }

        return [
            'model' => $this->getConnection()->getModelName(),
            'payload' => $payload->toArray()
        ];
    }

    /**
     * Renders the instructions of all assigned skills as a system-prompt appendix.
     * 
     * @return string
     */
    protected function renderSkills() : string
    {
        $appendix = '';
        foreach ($this->getSkills() as $skill) {
            $skillText = $skill->getInstructions();
            if (trim($skillText) === '') {
                continue;
            }
            $appendix .= "\n\n" . $skillText;
        }
        return $appendix;
    }

    /**
     * Get App.
     * 
     * @param AiPromptInterface $prompt
     * @return AppInterface|null
     */
    protected function getApp(AiPromptInterface $prompt) : ?AppInterface
    {
        $app = null;
        if ($prompt->isTriggeredOnPage() && $prompt->getPageTriggeredOn()->hasApp()) {
            $app = $prompt->getPageTriggeredOn()->getApp();
        }
        // TODO determine the app from input data?
        return $app;
    }

    /**
     * Creates a renderer with placeholders from the current prompt context.
     * 
     * @param AiPromptInterface $prompt
     * @return BracketHashStringTemplateRenderer
     */
    protected function createPromptRenderer(AiPromptInterface $prompt) : BracketHashStringTemplateRenderer
    {
        $renderer = new BracketHashStringTemplateRenderer($this->workbench);
        $renderer->addPlaceholder(new FormulaPlaceholders($this->workbench, null, null, '='));
        $renderer->addPlaceholder(new ConfigPlaceholders($this->workbench, '~config:'));
        $renderer->addPlaceholder(new TaskParamsPlaceholders($prompt), '~prompt:');
        if (null !== $app = $this->getApp($prompt)) {
            $renderer->addPlaceholder(new AppPlaceholders($app, '~app:'));
        }
        if ($prompt->hasInputData()) {
            $renderer->addPlaceholder(new DataRowPlaceholders($prompt->getInputData(), 0, '~input:'));
        }

        return $renderer;
    }

    /**
     * 
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::getUxonSchemaClass()
     */
    public static function getUxonSchemaClass() : ?string
    {
        return AiAgentUxonSchema::class;
    }

    /**
     * Resolves and caches the configured LLM connection or its fallback on first use.
     *
     * {@inheritDoc}
     * @see AiAgentInterface::getConnection()
     * @return AiConnectorInterface
     * @throws \axenox\GenAI\Exceptions\AiConnectionNotFoundError If no explicit, inherited, or app-default connection is configured.
     * @throws \exface\Core\Exceptions\RangeException If the explicit or inherited selector cannot be matched to a data connection.
     * @throws UnexpectedValueException If the app default is invalid or a resolved connection is not an LLM connector.
     */
    public function getConnection() : AiConnectorInterface
    {
        if ($this->dataConnection === null) {
            if ($this->dataConnectionAlias === null || trim($this->dataConnectionAlias) === '') {
                $this->dataConnection = AiFactory::createLlmConnection($this);
            } else {
                $connection = DataConnectionFactory::createFromModel($this->workbench, $this->dataConnectionAlias);
                if (! $connection instanceof AiConnectorInterface) {
                    throw new UnexpectedValueException("Connection '{$this->dataConnectionAlias}' is not an LLM connection.");
                }
                $this->dataConnection = $connection;
            }
        }
        return $this->dataConnection;
    }
    
    /**
     * Select the configured connection used to submit prompts to the LLM.
     * 
     * @uxon-property data_connection_alias
     * @uxon-type metamodel:exface.Core.CONNECTION
     * 
     * @param string $selector
     * @return \axenox\GenAI\Interfaces\AiAgentInterface
     */
    protected function setDataConnectionAlias(string $selector) : AiAgentInterface
    {
        $this->dataConnectionAlias = $selector;
        return $this;
    }

    /**
     * 
     * @param \axenox\GenAI\Interfaces\AiPromptInterface $prompt
    * @param \axenox\GenAI\Interfaces\AiQueryInterface $query
     * @return \axenox\GenAI\Common\AiResponse
     * 
     * @param string $conversationId
     */
    protected function parseDataQueryResponse(AiPromptInterface $prompt, AiQueryInterface $query, string $conversationId) : AiResponse
    {
        if($this->hasResponseJsonSchema()){
            $response = new AiResponse($prompt, $query->getAnswerMarkdown(), $conversationId, $query->getAnswerJson());
        } else {
            $response = new AiResponse($prompt, $query->getAnswerMarkdown(), $conversationId);
        }
        return $response;
    }

    /**
     * 
     * @param string $message
     * @param \axenox\GenAI\Interfaces\AiPromptInterface $prompt
     * @param mixed $e
     * @return AiResponse
     */
    protected function createResponseUnavailable(string $message, AiPromptInterface $prompt, ?\Throwable $e = null)
    {
        return new AiResponse($prompt, $message);
    }

    /**
     * 
     * @return array<array-key,mixed>|null
     */
    protected function getResponseJsonSchema() : ?array
    {
        return $this->responseJsonSchema;
    }

    /**
     * 
     * @return bool
     */
    protected function hasResponseJsonSchema() : bool
    {
        return $this->getResponseJsonSchema() !== null;
    }

    /**
     * Exclude test and development conversations from production statistics.
     * 
     * Defaults to development mode for versions that are not enabled.
     * 
     * @uxon-property devmode
     * @uxon-type boolean
     * 
     * @param bool $trueOrFalse
     * @return AiAgentInterface
     */
    public function setDevmode(bool $trueOrFalse): AiAgentInterface
    {
        $this->devMode = $trueOrFalse;
        return $this;
    }

    /**
     * 
     * @return bool
     */
    public function getDevmode() : bool
    {
        if($this->devMode === null){
            $this->setDevmode(!BooleanDataType::cast($this->getVersionRow()['ENABLED_FLAG']));
        }
        return $this->devMode;
        
    }

    /**
     * If the LLM should respond with a JSON, define its JSONschema here
     * 
     * @uxon-property response_json_schema 
     * @uxon-type object
     * @uxon-template {"type":"object","properties":{"title":{"type":"string","description":"Summary of the conversation"},"text":{"type":"string","description":"Your answer as markdown"}},"additionalProperties":false,"required":["title"]}
     * 
     * @param \exface\Core\CommonLogic\UxonObject $uxon
     * @return static
     */
    public function setResponseJsonSchema(UxonObject $uxon) : AiAgentInterface
    {
        $this->responseJsonSchema = $uxon->toArray();
        return $this;
    }

    /**
     * If the AI should respond with JSON, specify the path where to find its answer/comment in that JSON
     * 
     * @uxon-property response_answer_path
     * @uxon-type string
     * @uxon-template $.text
     * 
     * @param string $jsonPath
     * @return \axenox\GenAI\AI\Agents\GenericAssistant
     */
    protected function setResponseAnswerPath(string $jsonPath) : AiAgentInterface
    {
        $this->responseAnswerPath = $jsonPath;
        return $this;
    } 

    /**
     * Returns the JSONpath to find the text answer in the response JSON if a response_json_schema was provided
     * @return string
     */
    protected function getResponseAnswerPath() : ?string
    {
        return $this->responseAnswerPath;
    }

    /**
     * The JSONPath to the conversation title in the response JSON if a JSON schema is used by this assistant
     * 
     * @uxon-property response_title_path
     * @uxon-type string
     * @uxon-template $.title
     * 
     * @param string $jsonPath
     * @return \axenox\GenAI\AI\Agents\GenericAssistant
     */
    protected function setResponseTitlePath(string $jsonPath) : GenericAssistant
    {
        $this->responseTitlePath = $jsonPath;
        return $this;
    } 

    /**
     * Returns the JSONPath to the conversation title in the response JSON if a JSON schema is used by this assistant
     * 
     * @return string
     */
    protected function getResponseTitlePath() : ?string
    {
        return $this->responseTitlePath;
    }

    /**
     * Adds tools contributed by configured skills and concepts.
     * 
     * @param ToolBox $toolBox
     * @return \Throwable[]
     */
    protected function configureAdditionalTools(ToolBox $toolBox) : array
    {
        $warnings = parent::configureAdditionalTools($toolBox);
        $this->conceptToolsUxon = [];
        foreach ($this->getConcepts() as $concept) {
            foreach ($concept->getToolModels() as $toolName => $toolUxon) {
                $this->conceptToolsUxon[$toolName] = $toolUxon;
            }
        }

        foreach ($this->conceptToolsUxon as $toolName => $toolUxon) {
            $toolBox->append(
                AiFactory::createToolFromUxon($this->workbench, $toolUxon, $toolName),
                $toolName,
                'concept configuration'
            );
        }

        return $warnings;
    }

    /**
     * defines examples of suggestions for the Prompt
     * 
     * @uxon-property prompt_suggestions
     * @uxon-type UxonObject
     * @uxon-required true
     * @uxon-template [""]
     * 
     * @param UxonObject $alias
     * @return AIChat
     * 
     * @param UxonObject $suggestions
     */
    protected function setPromptSuggestions(UxonObject $suggestions) : GenericAssistant
    {
        $array = $suggestions->getPropertiesAll();
        foreach ($array as $s) {
            if (!is_string($s)) {
                
                return $this;
            }
        }

        $this->promptSuggestions = $array;
        return $this;
    }

    /**
     * Get Prompt Suggestions.
     * 
     * @return array<array-key,mixed>
     */
    public function getPromptSuggestions(): array
    {
        return $this->promptSuggestions;
    }
    
    /**
     * Maximum number of tool calls before a response
     * 
     * @uxon-property tool_calls_max
     * @uxon-type integer
     * @uxon-default 30
     * 
     * @param int $number
     * @return $this
     */
    protected function setToolCallsMax(int $number) : GenericAssistant
    {
        $this->maxNumberOfCalls = $number;
        return $this;
    }
}