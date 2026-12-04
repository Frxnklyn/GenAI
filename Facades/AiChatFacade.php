<?php
namespace axenox\GenAI\Facades;

use axenox\GenAI\Common\AiPrompt;
use axenox\GenAI\DataTypes\AiConversationTypeDataType;
use axenox\GenAI\DataTypes\AiMessageTypeDataType;
use axenox\GenAI\Exceptions\AiAgentNotFoundError;
use axenox\GenAI\Exceptions\AiConversationNotFoundError;
use axenox\GenAI\Exceptions\AiConversationAgentVersionMismatchError;
use axenox\GenAI\Exceptions\AiPromptError;
use axenox\GenAI\Exceptions\AiTimeoutError;
use axenox\GenAI\Facades\Middleware\FormDataMiddleware;
use axenox\GenAI\Interfaces\AiPromptInterface;
use axenox\GenAI\Interfaces\AiAgentInterface;
use axenox\GenAI\Interfaces\AiResponseInterface;
use axenox\GenAI\Events\OnBeforeAiToolCallEvent;
use axenox\GenAI\Events\OnAiToolCallEvent;
use exface\Core\CommonLogic\DataSheets\CrudCounter;
use exface\Core\Factories\MetaObjectEffectFactory;
use axenox\GenAI\Interfaces\AiMessageInterface;
use exface\Core\CommonLogic\Filesystem\InMemoryFile;
use Psr\Http\Message\UploadedFileInterface;
use exface\Core\Exceptions\Facades\HttpFacadeRoutingError;
use exface\Core\Exceptions\InternalError;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\Facades\AbstractHttpFacade\Middleware\AuthenticationMiddleware;
use exface\Core\Facades\AbstractHttpFacade\Middleware\DataUrlParamReader;
use exface\Core\Facades\AbstractHttpFacade\Middleware\JsonBodyParser;
use exface\Core\Facades\AbstractHttpFacade\Middleware\TaskReader;
use axenox\GenAI\Factories\AiFactory;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade;
use exface\Core\Facades\AbstractHttpFacade\HttpRequestHandler;
use GuzzleHttp\Psr7\Response;
use exface\Core\DataTypes\StringDataType;
use exface\Core\DataTypes\UUIDDataType;
use exface\Core\Interfaces\Exceptions\ExceptionInterface;
use exface\Core\Interfaces\Events\EventManagerInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Allows to chat with AI agents defined in the meta model using an OpenAI style API
 * 
 * ## Examples
 * 
 * `POST api/aichat/exface.Core.SqlFilteringAgent/completions?object=exface.Core.USER`
 * 
 * Body:
 * 
 * ```
 * {
 *  "prompt": [
 *   "Show all users added in the past two moths"
 *  ],
 *  "temperature": 0,
 *  "n": 1
 * }
 * 
 * ```
 * 
 * Prompt responses include `effects` for local DataSheet writes observed during tool execution.
 * Effects contain `effected_object` and `handles_changes: false`, not action-specific properties.
 * Tracking is best-effort and does not account for transaction rollback.
 *
 * @author Andrej Kabachnik
 *
 */
class AiChatFacade extends AbstractHttpFacade
{
    const REQUEST_ATTR_TASK = 'task';

    /**
     * {@inheritDoc}
     * @see AbstractHttpFacade::createResponse()
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     * @throws HttpFacadeRoutingError If the requested operation is unsupported.
     */
    protected function createResponse(ServerRequestInterface $request) : ResponseInterface
    {
        $headers = $this->buildHeadersCommon();

        [$agentSelector, $route] = $this->parseChatRoute($request);

        if ($route === 'history') {
            return $this->createHistoryResponse($request, $agentSelector, $headers);
        }
        if ($route !== 'completions' && $route !== 'deepchat') {
            throw new HttpFacadeRoutingError($request, 'Route "' . $route . '" not found!');
        }

        // Files attached in the chat are sent as regular multipart/form-data uploads (see AIChat
        // widget and FormDataMiddleware). Collect them all - DeepChat sends every file under the
        // field name `files`, so getUploadedFiles() may return nested arrays.
        $inMemoryFiles = [];
        foreach ($this->flattenUploadedFiles($request->getUploadedFiles()) as $file) {
            $inMemoryFiles[] = new InMemoryFile($file->getStream()->getContents(), $file->getClientFilename(), $file->getClientMediaType());
        }
        $effects = [];
        try{
            $prompt = $request->getAttribute(self::REQUEST_ATTR_TASK);
            if(!$prompt instanceof AiPromptInterface){
                throw new UnexpectedValueException("Request not delivered a AI Prompt");
            }
            $prompt->setFiles($inMemoryFiles);
            $agent = $this->findAgent($agentSelector);
            $response = $this->handlePromptWithEffects($agent, $prompt, $effects);
        // Do the routing here
            switch (true) {     
                case $route === 'completions':

                    $responseCode = 200;
                    $headers['content-type'] = 'application/json';
                    $body = json_encode(array_merge($response->toArray(), ['effects' => $effects]), JSON_UNESCAPED_UNICODE);
                    break;
                // Deepchat format - see https://deepchat.dev/docs/connect#Response
                case $route === 'deepchat':

                    $responseCode = 200;
                    $headers['content-type'] = 'application/json';
                    $body = json_encode([
                            'text' => $response->getMessage(),
                            'conversation'=> $response->getConversationId(),
                            'additionalMessages' => $response->getStatusMessages(),
                            'effects' => $effects
                        ]
                        , JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                    );
                    break;
                default:
                    throw new HttpFacadeRoutingError($request, 'Route "' . $route . '" not found!');
            }
            return new Response(($responseCode ?? 404), $headers, Utils::streamFor($body ?? ''));
        }
        catch(\Throwable $e){
            if (! $e instanceof ExceptionInterface) {
                $e = new InternalError($e->getMessage(), null, $e);
            }
            $this->getWorkbench()->getLogger()->logException($e);
            $errorResponse = $this->createResponseFromError($e, $request);
            if ($route === 'deepchat') {
                $this->runEffectTracking(function () use (&$errorResponse, $effects) : void {
                    $data = json_decode((string) $errorResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
                    $data['effects'] = $effects;
                    $errorResponse = $errorResponse->withBody(Utils::streamFor(
                        json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
                    ));
                });
            }
            return $errorResponse;
        } 
    }

    /**
     * Observes only tool execution, including nested calls, and preserves effects when agent handling fails.
     *
     * Conversation persistence outside tools is deliberately excluded. Every instrumentation step is
     * isolated from the agent, and all listeners are removed in finally.
     *
     * @param array<array{effected_object: string, handles_changes: false}> $effects
     * @param AiAgentInterface $agent
     * @param AiPromptInterface $prompt
     * @return AiResponseInterface
     */
    protected function handlePromptWithEffects(AiAgentInterface $agent, AiPromptInterface $prompt, array &$effects) : AiResponseInterface
    {
        $counter = null;
        $depth = 0;
        $after = function () use (&$counter, &$depth) : void {
            if ($depth > 0 && --$depth === 0 && $counter !== null) {
                $this->runEffectTracking(static function () use ($counter) : void {
                    $counter->stop();
                });
            }
        };
        $before = function () use (&$counter, &$depth) : void {
            if ($depth++ === 0 && $counter !== null) {
                $this->runEffectTracking(static function () use ($counter) : void {
                    $counter->start([], false, [CrudCounter::COUNT_READS], true);
                });
            }
        };
        $listeners = [
            OnBeforeAiToolCallEvent::getEventName() => $before,
            OnAiToolCallEvent::getEventName() => $after,
        ];
        try {
            $this->runEffectTracking(function () use (&$counter, $listeners) : void {
                $counter = new CrudCounter($this->getWorkbench());
                foreach ($listeners as $name => $listener) {
                    $this->getWorkbench()->eventManager()->addListener(
                        $name, $listener, (int) EventManagerInterface::PRIORITY_MAX
                    );
                }
            });
            return $agent->handle($prompt);
        } finally {
            foreach ($listeners as $name => $listener) {
                $this->runEffectTracking(function () use ($name, $listener) : void {
                    $this->getWorkbench()->eventManager()->removeListener($name, $listener);
                });
            }
            if ($counter !== null) {
                $this->runEffectTracking(static function () use ($counter) : void {
                    $counter->stop();
                });
                $this->runEffectTracking(function () use ($counter, &$effects) : void {
                    foreach ($counter->getChangedObjects() as $object) {
                        $this->runEffectTracking(static function () use ($object, &$effects) : void {
                            $effects[] = MetaObjectEffectFactory::createForEffectedObject($object, null, false)
                                ->exportUxonObject()->toArray();
                        });
                    }
                });
            }
        }
    }

    /**
     * Logs best-effort refresh tracking failures without replacing a conversation response or error.
     *
     * @param callable $operation
     * @return void
     */
    private function runEffectTracking(callable $operation) : void
    {
        try {
            $operation();
        } catch (\Throwable $error) {
            try {
                $this->getWorkbench()->getLogger()->logException(
                    new InternalError('Could not collect AI chat refresh effects: ' . $error->getMessage(), null, $error)
                );
            } catch (\Throwable $loggingError) {
                error_log('AIChat effects: ' . $error->getMessage() . '; logging failed: ' . $loggingError->getMessage());
            }
        }
    }

    /**
     * Reads the visible transcript without handling a prompt or calling the model.
     *
     * @param ServerRequestInterface $request
     * @param string $agentSelector
     * @param array<string, string> $headers Common response headers.
     * @return ResponseInterface
     * @throws \JsonException If the transcript cannot be encoded.
     */
    protected function createHistoryResponse(ServerRequestInterface $request, string $agentSelector, array $headers) : ResponseInterface
    {
        $headers['Content-Type'] = 'application/json';
        $headers['Cache-Control'] = 'private, no-store';
        if ($request->getMethod() !== 'GET') {
            $message = 'Use GET to read chat history.';
            return $this->logHistoryError(new RuntimeException($message), $message, 405, $headers + ['Allow' => 'GET']);
        }
        $uid = $request->getQueryParams()['conversation'] ?? null;
        if (! is_string($uid) || ! UUIDDataType::isHexUID($uid)) {
            $message = 'A valid conversation UID is required.';
            return $this->logHistoryError(new RuntimeException($message), $message, 400, $headers);
        }
        if ($this->getWorkbench()->getSecurity()->getAuthenticatedToken()->isAnonymous()) {
            $message = 'Sign in to read chat history.';
            return $this->logHistoryError(new RuntimeException($message), $message, 401, $headers);
        }
        try {
            $agent = $this->findAgent($agentSelector);
            $conversation = AiFactory::createConversationFromUid($agent, $uid);
            if ($conversation->getType() !== AiConversationTypeDataType::AGENT) {
                throw new AiConversationNotFoundError('Conversation is not an agent chat.');
            }
        } catch (AiAgentNotFoundError | AiConversationNotFoundError | AiConversationAgentVersionMismatchError $e) {
            return $this->logHistoryError($e, 'Conversation not found for the selected agent version.', 404, $headers);
        }

        $history = $this->buildDeepChatHistory($conversation->getMessagesChatHistory());
        $headers['X-AiChat-Agent'] = $agent->getSelector()->toString();
        return new Response(200, $headers, json_encode($history, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Logs a rejected history request without exposing the reason a conversation was inaccessible.
     *
     * @param array<string, string> $headers
     */
    private function logHistoryError(ExceptionInterface $error, string $message, int $status, array $headers) : ResponseInterface
    {
        $this->getWorkbench()->getLogger()->logException($error);
        return $this->withChatError(new Response($status, $headers), $message, $error);
    }

    /**
     * Formats an error already logged by this facade or by AbstractHttpFacade.
     */
    private function withChatError(ResponseInterface $response, string $message, \Throwable $error, ?string $conversationId = null) : ResponseInterface
    {
        $data = ['error' => $message];
        if ($error instanceof ExceptionInterface) {
            $data['logId'] = $error->getId();
            $data['error'] .= ' (Log ID: ' . $data['logId'] . ')';
        }
        if ($conversationId !== null) {
            $data['conversation'] = $conversationId;
        }
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withBody(Utils::streamFor(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)));
    }

    /**
     * Formats visible messages for Deep Chat, preserving their order.
     *
     * @param AiMessageInterface[] $messages
     * @return list<array{role: 'user'|'ai', text: string}>
     */
    protected function buildDeepChatHistory(array $messages) : array
    {
        $history = [];
        foreach ($messages as $message) {
            $role = match ($message->getType()) {
                AiMessageTypeDataType::USER => 'user',
                AiMessageTypeDataType::ASSISTANT => 'ai',
                default => null,
            };
            if ($role !== null && ($text = $message->getText()) !== '') {
                $history[] = ['role' => $role, 'text' => $text];
            }
        }
        return $history;
    }

    /**
     * Extracts the decoded agent selector and normalized operation from the request path.
     *
     * @param ServerRequestInterface $request
     * @return array{0: string, 1: string} Agent selector and operation.
     */
    private function parseChatRoute(ServerRequestInterface $request) : array
    {
        $relativePath = StringDataType::substringAfter($request->getUri()->getPath(), $this->getUrlRouteDefault() . '/', '');
        [$agent, $operation] = array_pad(explode('/', $relativePath, 2), 2, '');
        return [rawurldecode($agent), strtolower($operation)];
    }

    /**
     * {@inheritDoc}
     * @see AbstractHttpFacade::createResponseFromError()
     * @param \Throwable $exception
     * @param ServerRequestInterface|null $request
     * @return ResponseInterface
     */
    protected function createResponseFromError(\Throwable $exception, ServerRequestInterface $request = null) : ResponseInterface
    {
        $response = parent::createResponseFromError($exception, $request);
        $route = $request === null ? null : $this->parseChatRoute($request)[1];
        if ($route === 'history') {
            return $this->withChatError(
                $response->withHeader('Cache-Control', 'private, no-store'),
                'Could not read conversation data.',
                $exception
            );
        }
        if ($route === 'deepchat') {
            if ($response->getStatusCode() === 401) {
                return $this->withChatError($response, 'Sign in to use the chat.', $exception);
            }
            $prompt = $exception instanceof AiPromptError ? $exception->getPrompt() : null;
            if ($exception instanceof AiPromptError && $exception->getPrevious() instanceof AiTimeoutError) {
                return $this->withChatError(
                    $response,
                    $this->getWorkbench()->getApp('axenox.GenAI')->getTranslator()->translate('AGENT.THINKING_TIME_REACHED'),
                    $exception,
                    $prompt->getConversationUid()
                );
            }
            $message = (string) $response->getBody();
            return $this->withChatError($response, $message !== '' ? $message : 'Could not process the chat request.', $exception, $prompt?->getConversationUid());
        }
        return $response;
    }



    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::getUrlRouteDefault()
     */
    public function getUrlRouteDefault(): string
    {
        return 'api/aichat';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::getMiddleware()
     * @return MiddlewareInterface[]
     */
    protected function getMiddleware() : array
    {
        $middleware = parent::getMiddleware();

        // History requests do not need a prompt or its input data.
        $isPromptRoute = fn(ServerRequestInterface $request) => in_array($this->parseChatRoute($request)[1], ['completions', 'deepchat'], true);
        $middleware[] = new class($isPromptRoute, [
            new JsonBodyParser(),
            new FormDataMiddleware(),
            new TaskReader(
                $this,
                self::REQUEST_ATTR_TASK,
                fn(AiChatFacade $facade, ServerRequestInterface $request) => new AiPrompt($facade->getWorkbench(), $facade, $request),
                ['object' => 'object_alias', 'page' => 'page_alias', 'widget' => 'widget_id']
            ),
            new DataUrlParamReader($this, 'data', 'setInputData'),
        ]) implements MiddlewareInterface {
            /**
             * @param \Closure(ServerRequestInterface): bool $isPromptRoute
             * @param MiddlewareInterface[] $middleware Middleware to run only on prompt routes.
             */
            public function __construct(private \Closure $isPromptRoute, private array $middleware)
            {
            }

            /**
             * {@inheritDoc}
             * @see MiddlewareInterface::process()
             * @param ServerRequestInterface $request
             * @param RequestHandlerInterface $handler
             * @return ResponseInterface
             */
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler) : ResponseInterface
            {
                if (! ($this->isPromptRoute)($request)) {
                    return $handler->handle($request);
                }
                $pipeline = new HttpRequestHandler($handler);
                foreach ($this->middleware as $middleware) {
                    $pipeline->add($middleware);
                }
                return $pipeline->handle($request);
            }
        };
        // Support Basic and Bearer authentication for API clients.
        $middleware[] = new AuthenticationMiddleware($this, [
            [AuthenticationMiddleware::class, 'extractBasicHttpAuthToken'],
            [AuthenticationMiddleware::class, 'extractBearerTokenAsApiKey']
        ]);
        return $middleware;
    }

    /**
     * Creates the agent selected by the chat request.
     *
     * @param string $selector
     * @return \axenox\GenAI\Interfaces\AiAgentInterface
     * @throws AiAgentNotFoundError If the requested agent version cannot be resolved.
     */
    protected function findAgent(string $selector)
    {
        // TODO find agent by selector once an agent list is implemented
        $agent = AiFactory::createAgentFromString($this->getWorkbench(), $selector);
        return $agent;
    }

    /**
     * Flattens the (possibly nested) array returned by `$request->getUploadedFiles()` into a flat
     * list of UploadedFileInterface instances.
     * 
     * @param array $uploadedFiles
     * @return UploadedFileInterface[]
     */
    protected function flattenUploadedFiles(array $uploadedFiles) : array
    {
        $result = [];
        foreach ($uploadedFiles as $file) {
            if ($file instanceof UploadedFileInterface) {
                $result[] = $file;
            } elseif (is_array($file)) {
                $result = array_merge($result, $this->flattenUploadedFiles($file));
            }
        }
        return $result;
    }
}