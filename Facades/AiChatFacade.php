<?php
namespace axenox\GenAI\Facades;

use axenox\GenAI\Common\AiPrompt;
use axenox\GenAI\DataTypes\AiConversationTypeDataType;
use axenox\GenAI\DataTypes\AiMessageTypeDataType;
use axenox\GenAI\Exceptions\AiAgentNotFoundError;
use axenox\GenAI\Exceptions\AiConversationNotFoundError;
use axenox\GenAI\Exceptions\AiConversationAgentVersionMismatchError;
use axenox\GenAI\Exceptions\AiPromptError;
use axenox\GenAI\Facades\Middleware\FormDataMiddleware;
use axenox\GenAI\Interfaces\AiPromptInterface;
use axenox\GenAI\Interfaces\AiMessageInterface;
use exface\Core\CommonLogic\Filesystem\InMemoryFile;
use Psr\Http\Message\UploadedFileInterface;
use exface\Core\Exceptions\Facades\HttpFacadeRoutingError;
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
        try{
            $prompt = $request->getAttribute(self::REQUEST_ATTR_TASK);
            if(!$prompt instanceof AiPromptInterface){
                throw new UnexpectedValueException("Request not delivered a AI Prompt");
            }
            $prompt->setFiles($inMemoryFiles);
            $agent = $this->findAgent($agentSelector);
            $response = $agent->handle($prompt);
        // Do the routing here
            switch (true) {     
                case $route === 'completions':

                    $responseCode = 200;
                    $headers['content-type'] = 'application/json';
                    $body = json_encode($response->toArray(), JSON_UNESCAPED_UNICODE);
                    break;
                // Deepchat format - see https://deepchat.dev/docs/connect#Response
                case $route === 'deepchat':

                    $responseCode = 200;
                    $headers['content-type'] = 'application/json';
                    $body = json_encode([
                            'text' => $response->getMessage(),
                            'conversation'=> $response->getConversationId(),
                            'additionalMessages' => $response->getStatusMessages()
                        ]
                        , JSON_UNESCAPED_UNICODE
                    );
                    break;
                default:
                    throw new HttpFacadeRoutingError($request, 'Route "' . $route . '" not found!');
            }
            return new Response(($responseCode ?? 404), $headers, Utils::streamFor($body ?? ''));
        }
        catch(\Throwable $e){
            $this->getWorkbench()->getLogger()->logException($e);
            return $this->createResponseFromError($e, $request);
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
            return new Response(405, $headers + ['Allow' => 'GET'], '{"error":"Use GET to read chat history."}');
        }
        $uid = $request->getQueryParams()['conversation'] ?? null;
        if (! is_string($uid) || ! UUIDDataType::isHexUID($uid)) {
            return new Response(400, $headers, '{"error":"A valid conversation UID is required."}');
        }
        if ($this->getWorkbench()->getSecurity()->getAuthenticatedToken()->isAnonymous()) {
            return new Response(401, $headers, '{"error":"Sign in to read chat history."}');
        }
        try {
            $agent = $this->findAgent($agentSelector);
            $conversation = AiFactory::createConversationFromUid($agent, $uid);
            if ($conversation->getType() !== AiConversationTypeDataType::AGENT) {
                throw new AiConversationNotFoundError('Conversation is not an agent chat.');
            }
        } catch (AiAgentNotFoundError | AiConversationNotFoundError | AiConversationAgentVersionMismatchError $e) {
            return new Response(404, $headers, '{"error":"Conversation not found for the selected agent version."}');
        }

        $history = $this->buildDeepChatHistory($conversation->getMessagesChatHistory());
        $headers['X-AiChat-Agent'] = $agent->getSelector()->toString();
        return new Response(200, $headers, json_encode($history, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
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
        if ($request !== null && $this->parseChatRoute($request)[1] === 'history') {
            return $response
                ->withHeader('Cache-Control', 'private, no-store')
                ->withHeader('Content-Type', 'application/json')
                ->withBody(Utils::streamFor('{"error":"Could not read conversation data."}'));
        }
        if ($response->getStatusCode() !== 401 && $request !== null && stripos($request->getUri()->getPath(), '/deepchat') !== false) {
            switch (true) {
                // Get the prompt from the exception
                case $exception instanceof AiPromptError:
                    $prompt = $exception->getPrompt();
                    break;
                // Get the prompt from the request (if already processed by the TaskReader middleware
                case $request !== null && null !== $prompt = $request->getAttribute(self::REQUEST_ATTR_TASK, null):
                    break;
                default:
                    $prompt = null;
            }
            // TODO What if we did not save the conversation? Make GenericAssistant::createConversation() public?
            // Create a class AiConversation, that will take care of saving conversations. Extract saveXXX() methods
            // from GenericAssistant and move them to this new class. We could create/laod conversation independently
            // from the assistant classes.
            
            
            // @see https://deepchat.dev/docs/connect#Response
            $conversationID = null;
            

            switch (true) {
                // Get the prompt from the exception
                case $exception instanceof AiPromptError:
                    $prompt = $exception->getPrompt();
                    $conversationID = $prompt->getConversationUid();
                    break;
                // Get the prompt from the request (if already processed by the TaskReader middleware
                case $request !== null && null !== $prompt = $request->getAttribute(self::REQUEST_ATTR_TASK, null):
                    break;
                default:
                    $prompt = null;
            }
            
            if($conversationID === null) {
                
            }
            // TODO What if we did not save the conversation? Make GenericAssistant::createConversation() public?
            // Create a class AiConversation, that will take care of saving conversations. Extract saveXXX() methods
            // from GenericAssistant and move them to this new class. We could create/laod conversation independently
            // from the assistant classes.
            
           
            $json = [
                'error' => $exception->getMessage(),
                'conversation' => $conversationID
            ];
            $body = json_encode($json, JSON_UNESCAPED_UNICODE);
            return $response->withBody(Utils::streamFor($body))->withHeader('content-type','application/json');
        }
        return parent::createResponseFromError($exception, $request);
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