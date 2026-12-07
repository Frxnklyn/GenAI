<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Facades;

use axenox\GenAI\Common\AiPrompt;
use axenox\GenAI\Common\AbstractAiTaskHandler;
use axenox\GenAI\Common\AiResponse;
use axenox\GenAI\Common\AiToolCall;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Events\OnAiRequestWaitEvent;
use axenox\GenAI\Events\OnAiQueryResponseReceivedEvent;
use axenox\GenAI\Interfaces\AiQueryInterface;
use axenox\GenAI\Events\OnAiToolCallEvent;
use axenox\GenAI\Events\OnBeforeAiToolCallEvent;
use axenox\GenAI\Facades\AiChatFacade;
use axenox\GenAI\Facades\AiChatFacade\StreamingResponseBody;
use axenox\GenAI\Facades\AiChatFacade\ToolCallObserver;
use axenox\GenAI\Interfaces\AiAgentInterface;
use axenox\GenAI\Interfaces\AiToolInterface;
use exface\Core\CommonLogic\Selectors\FacadeSelector;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Interfaces\Actions\ServiceParameterInterface;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Events\DataConnection\OnBeforeQueryEvent;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * Covers lazy SSE delivery, batch replacement and safe previews without a persisted metamodel.
 */
class AiChatStreamingTest extends TestCase
{
    /**
     * A frame reaches the emitter before execution advances, and draining never replays the prompt.
     */
    public function testReadsOneFrameBeforeAdvancingExecution() : void
    {
        $advanced = false;
        $stream = new StreamingResponseBody(function (StreamingResponseBody $body) use (&$advanced) : void {
            $body->emit('status', ['phase' => 'thinking']);
            $advanced = true;
            $body->heartbeat();
            $body->emit('result', ['text' => 'Done']);
        });
        self::assertFalse($advanced);
        self::assertStringContainsString('event: status', $stream->read(8192));
        self::assertFalse($advanced);
        self::assertSame(": heartbeat\n\n", $stream->read(8192));
        self::assertTrue($advanced);
        self::assertStringContainsString('event: result', $stream->read(8192));
        self::assertSame('', $stream->read(8192));
        self::assertTrue($stream->eof());
        self::assertSame('', $stream->getContents());
    }

    /**
     * Small reads preserve complete wire data rather than dropping the remainder of a frame.
     */
    public function testSmallReadsPreserveUnicodeAndFrameBoundaries() : void
    {
        $stream = new StreamingResponseBody(static function (StreamingResponseBody $body) : void {
            $body->emit('result', ['text' => "Gr\u{00fc}\u{00df}e"]);
        });
        $wire = '';
        while (! $stream->eof()) {
            $wire .= $stream->read(1);
        }
        self::assertSame("event: result\ndata: {\"text\":\"Gr\u{00fc}\u{00df}e\"}\n\n", $wire);
    }

    /**
     * Repeated names remain separate; thinking retains the batch and the next batch resets it.
     */
    public function testBatchReplacementAndCompletedCount() : void
    {
        $progress = new ToolCallObserver();
        $tool = $this->createStub(AiToolInterface::class);
        $tool->method('getArguments')->willReturn([]);
        $first = new AiToolCall('ReadOrder', 'first', ['id' => 1]);
        $second = new AiToolCall('ReadOrder', 'second', ['id' => 2]);
        $progress->startBatch([$first, $second]);
        self::assertTrue($progress->startCall($first, $tool));
        self::assertSame('1', $progress->buildTemporaryMessage()['calls'][0]['argumentsPreview']);
        self::assertTrue($progress->finishCall($first, false));
        self::assertFalse($progress->finishCall($first, false));
        self::assertTrue($progress->startCall($second, $tool));
        self::assertTrue($progress->finishCall($second, true));
        $progress->startThinking();
        self::assertSame(['ReadOrder', 'ReadOrder'], array_column($progress->buildTemporaryMessage()['calls'], 'name'));
        self::assertSame(['completed', 'failed'], array_column($progress->buildTemporaryMessage()['calls'], 'state'));
        self::assertSame(2, $progress->buildStatus()['completedToolCalls']);
        self::assertSame('thinking', $progress->buildStatus()['phase']);
        $third = new AiToolCall('UpdateOrder', 'third', ['id' => 1]);
        $progress->startBatch([$third]);
        $progress->startCall($third, $tool);
        self::assertSame(['UpdateOrder'], array_column($progress->buildTemporaryMessage()['calls'], 'name'));
        self::assertSame(2, $progress->buildStatus()['completedToolCalls']);
        self::assertFalse($progress->startCall($first, $tool));
    }

    /**
     * Masks typed secrets and nested credential keys before bounding the complete preview.
     */
    public function testRedactsAndTruncatesArgumentPreviews() : void
    {
        $type = $this->createStub(DataTypeInterface::class);
        $type->method('isSensitiveData')->willReturn(true);
        $parameter = $this->createStub(ServiceParameterInterface::class);
        $parameter->method('getName')->willReturn('privateValue');
        $parameter->method('getDataType')->willReturn($type);
        $tool = $this->createStub(AiToolInterface::class);
        $tool->method('getArguments')->willReturn([$parameter]);
        $call = new AiToolCall('ReadOrder', 'call', [
            'privateValue' => 'typed-secret',
            'options' => ['api_key' => 'nested-secret'],
            'text' => str_repeat('x', 300)
        ]);
        $progress = new ToolCallObserver();
        $progress->startBatch([$call]);
        $progress->startCall($call, $tool);
        $preview = $progress->buildTemporaryMessage()['calls'][0]['argumentsPreview'];
        self::assertStringNotContainsString('typed-secret', $preview);
        self::assertStringNotContainsString('nested-secret', $preview);
        self::assertStringContainsString('[redacted]', $preview);
        self::assertLessThanOrEqual(160, mb_strlen($preview));
        self::assertStringEndsWith('...', $preview);
    }

    /**
     * Only top-level argument values are displayed; nested keys remain available for redaction.
     */
    public function testArgumentValuesPreserveOrderAndRedactBeforeRemovingNames() : void
    {
        $tool = $this->createStub(AiToolInterface::class);
        $tool->method('getArguments')->willReturn([]);
        $call = new AiToolCall('ReadOrder', 'call', [
            'object_alias' => 'test.App.ORDER',
            'password' => 'secret-value',
            'options' => ['api_key' => 'nested-value', 'limit' => 2],
            'active' => true,
            'empty' => null
        ]);
        $progress = new ToolCallObserver();
        $progress->startBatch([$call]);
        $progress->startCall($call, $tool);
        self::assertSame(
            'test.App.ORDER, [redacted], {"api_key":"[redacted]","limit":2}, true, null',
            $progress->buildTemporaryMessage()['calls'][0]['argumentsPreview']
        );
        $empty = new AiToolCall('ReadOrder', 'empty', []);
        $progress->startBatch([$empty]);
        $progress->startCall($empty, $tool);
        self::assertSame('', $progress->buildTemporaryMessage()['calls'][0]['argumentsPreview']);
    }

    /**
     * JSON/UXON text and ordinary strings stay readable without another layer of quotes or escapes.
     */
    public function testStringArgumentPreviewsAreShownWithoutJsonEncoding() : void
    {
        $tool = $this->createStub(AiToolInterface::class);
        $tool->method('getArguments')->willReturn([]);
        $call = new AiToolCall('ValidateUxon', 'call', [
            'uxon' => '{"schema_name":"project","row_limit":10}',
            'label' => 'My "project"',
            'path' => 'C:\\Projects\\demo',
            'options' => ['url' => 'https://example.test/project']
        ]);
        $observer = new ToolCallObserver();
        $observer->startBatch([$call]);
        $observer->startCall($call, $tool);
        self::assertSame(
            '{"schema_name":"project","row_limit":10}, My "project", C:\\Projects\\demo, {"url":"https://example.test/project"}',
            $observer->buildTemporaryMessage()['calls'][0]['argumentsPreview']
        );
    }

    /**
     * Public response construction is lazy, emits real progress and retains terminal metadata.
     */
    public function testFacadeStreamsProgressAndCleansUpListeners() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'chat-stream-test']);
        $prompt = new AiPrompt($workbench);
        $executed = false;
        $tool = $this->createStub(AiToolInterface::class);
        $tool->method('getWorkbench')->willReturn($workbench);
        $tool->method('getArguments')->willReturn([]);
        $call = new AiToolCall('ReadOrder', 'first', ['id' => 1]);
        $query = $this->createStub(AiQueryInterface::class);
        $query->method('hasToolCalls')->willReturn(true);
        $query->method('getToolCalls')->willReturn([$call]);
        $answer = $this->createStub(AiQueryInterface::class);
        $answer->method('hasToolCalls')->willReturn(false);
        $agent = $this->createStub(AiAgentInterface::class);
        $agent->method('handle')->willReturnCallback(function () use ($workbench, $prompt, $tool, $call, $query, $answer, &$executed) {
            $executed = true;
            $workbench->eventManager()->dispatch(new OnAiQueryResponseReceivedEvent(new AiPrompt($workbench), $query));
            $workbench->eventManager()->dispatch(new OnAiQueryResponseReceivedEvent($prompt, $query));
            $workbench->eventManager()->dispatch(new OnAiQueryResponseReceivedEvent($prompt, $answer));
            $workbench->eventManager()->dispatch(new OnBeforeAiToolCallEvent($tool, $call, $prompt));
            $workbench->eventManager()->dispatch(new OnAiToolCallEvent($tool, $call, new AiToolResultString($workbench), $prompt, 1));
            return new AiResponse($prompt, 'Done', 'saved-conversation');
        });
        $facade = $this->getMockBuilder(AiChatFacade::class)
            ->setConstructorArgs([new FacadeSelector($workbench, AiChatFacade::class)])
            ->onlyMethods(['buildHeadersCommon', 'findAgent', 'setupStreaming'])->getMock();
        $facade->method('buildHeadersCommon')->willReturn([]);
        $facade->method('findAgent')->willReturn($agent);
        $request = (new ServerRequest('POST', '/api/aichat/test.App.Agent/deepchat', ['Accept' => 'text/event-stream']))
            ->withAttribute(AiChatFacade::REQUEST_ATTR_TASK, $prompt);
        $response = (new ReflectionMethod(AiChatFacade::class, 'createResponse'))->invoke($facade, $request);
        self::assertFalse($executed);
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        $wire = (string) $response->getBody();
        self::assertTrue($executed);
        self::assertStringContainsString('"name":"ReadOrder"', $wire);
        self::assertStringContainsString('"completedToolCalls":1', $wire);
        self::assertStringContainsString('event: result', $wire);
        self::assertStringContainsString('"conversation":"saved-conversation"', $wire);
        self::assertStringContainsString('"effects":[]', $wire);
        foreach ([OnBeforeQueryEvent::getEventName(), OnAiQueryResponseReceivedEvent::getEventName(), OnBeforeAiToolCallEvent::getEventName(),
            OnAiToolCallEvent::getEventName(), OnAiRequestWaitEvent::getEventName()] as $name) {
            self::assertSame([], $workbench->eventManager()->getListeners($name));
        }
    }

    /**
     * A zero-quality event stream does not change the legacy response mode.
     */
    public function testAcceptNegotiationHonorsQualityZero() : void
    {
        $facade = (new \ReflectionClass(AiChatFacade::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(AiChatFacade::class, 'acceptsEventStream');
        self::assertFalse($method->invoke($facade, new ServerRequest('POST', '/', ['Accept' => 'text/event-stream;q=0, application/json'])));
        self::assertFalse($method->invoke($facade, new ServerRequest('POST', '/')));
        self::assertTrue($method->invoke($facade, new ServerRequest('POST', '/', ['Accept' => 'application/json, text/event-stream;q=1'])));
    }

    /**
     * An exception after the initial frame becomes a structured terminal error and removes listeners.
     */
    public function testRuntimeFailureKeepsConversationMetadataAndCleansUp() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'chat-stream-error-test']);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('logException');
        (new \ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, $logger);
        $prompt = new AiPrompt($workbench);
        $agent = $this->createStub(AiAgentInterface::class);
        $agent->method('handle')->willThrowException(new \RuntimeException('Agent failed'));
        $facade = $this->getMockBuilder(AiChatFacade::class)
            ->setConstructorArgs([new FacadeSelector($workbench, AiChatFacade::class)])
            ->onlyMethods(['buildHeadersCommon', 'findAgent', 'setupStreaming', 'createResponseFromError'])->getMock();
        $facade->method('buildHeadersCommon')->willReturn([]);
        $facade->method('findAgent')->willReturn($agent);
        $facade->method('createResponseFromError')->willReturn(new Response(
            500, ['Content-Type' => 'application/json'],
            '{"error":"Agent failed","conversation":"saved-on-error","logId":"log-id"}'
        ));
        $request = (new ServerRequest('POST', '/api/aichat/test.App.Agent/deepchat', ['Accept' => 'text/event-stream']))
            ->withAttribute(AiChatFacade::REQUEST_ATTR_TASK, $prompt);
        $response = (new ReflectionMethod(AiChatFacade::class, 'createResponse'))->invoke($facade, $request);
        self::assertSame(200, $response->getStatusCode());
        $wire = (string) $response->getBody();
        self::assertStringContainsString('event: error', $wire);
        self::assertStringContainsString('"conversation":"saved-on-error"', $wire);
        self::assertStringContainsString('"logId":"log-id"', $wire);
        self::assertStringContainsString('"effects":[]', $wire);
        self::assertStringNotContainsString('event: result', $wire);
        foreach ([OnBeforeQueryEvent::getEventName(), OnAiQueryResponseReceivedEvent::getEventName(), OnBeforeAiToolCallEvent::getEventName(),
            OnAiToolCallEvent::getEventName(), OnAiRequestWaitEvent::getEventName()] as $name) {
            self::assertSame([], $workbench->eventManager()->getListeners($name));
        }
    }

    /**
     * Closing at a tool boundary runs cleanup and prevents any remaining invocation.
     */
    #[DataProvider('toolClosureStages')]
    public function testClosingPartialStreamCancelsToolsAndRemovesListeners(bool $afterInvocation) : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'chat-stream-close-test']);
        $prompt = new AiPrompt($workbench);
        $tool = $this->createMock(AiToolInterface::class);
        $tool->method('getName')->willReturn('ReadOrder');
        $tool->method('getWorkbench')->willReturn($workbench);
        $tool->method('getArguments')->willReturn([]);
        $tool->method('normalizeArguments')->willReturn([]);
        $tool->expects(self::exactly($afterInvocation ? 1 : 0))->method('invoke')
            ->willReturn(new AiToolResultString($workbench));
        $handler = new class($workbench, $tool) extends AbstractAiTaskHandler {
            /**
             * Supplies real execution with a local tool instead of a persisted model.
             */
            public function __construct(Workbench $workbench, AiToolInterface $tool)
            {
                $this->workbench = $workbench;
                $this->tools = [$tool];
            }
        };
        $call = new AiToolCall('ReadOrder', 'first', []);
        $query = $this->createStub(AiQueryInterface::class);
        $query->method('hasToolCalls')->willReturn(true);
        $query->method('getToolCalls')->willReturn([$call]);
        $agent = $this->createStub(AiAgentInterface::class);
        $agent->method('handle')->willReturnCallback(function () use ($workbench, $prompt, $call, $query, $handler) {
            $workbench->eventManager()->dispatch(new OnAiQueryResponseReceivedEvent($prompt, $query));
            $handler->callTool($prompt, $call);
            $handler->callTool($prompt, new AiToolCall('ReadOrder', 'second', []));
            return new AiResponse($prompt, 'Must not finish', 'saved');
        });
        $facade = $this->getMockBuilder(AiChatFacade::class)
            ->setConstructorArgs([new FacadeSelector($workbench, AiChatFacade::class)])
            ->onlyMethods(['buildHeadersCommon', 'findAgent', 'setupStreaming'])->getMock();
        $facade->method('buildHeadersCommon')->willReturn([]);
        $facade->method('findAgent')->willReturn($agent);
        $request = (new ServerRequest('POST', '/api/aichat/test.App.Agent/deepchat', ['Accept' => 'text/event-stream']))
            ->withAttribute(AiChatFacade::REQUEST_ATTR_TASK, $prompt);
        $response = (new ReflectionMethod(AiChatFacade::class, 'createResponse'))->invoke($facade, $request);
        $body = $response->getBody();
        self::assertStringContainsString('event: status', $body->read(8192));
        self::assertStringContainsString('event: temporary', $body->read(8192));
        if ($afterInvocation) {
            self::assertStringContainsString('event: status', $body->read(8192));
            self::assertStringContainsString('"state":"completed"', $body->read(8192));
        }
        $body->close();
        self::assertTrue($body->eof());
        foreach ([OnBeforeQueryEvent::getEventName(), OnAiQueryResponseReceivedEvent::getEventName(),
            OnBeforeAiToolCallEvent::getEventName(), OnAiToolCallEvent::getEventName(), OnAiRequestWaitEvent::getEventName()] as $name) {
            self::assertSame([], $workbench->eventManager()->getListeners($name));
        }
        $body->detach();
        $this->expectException(\exface\Core\Exceptions\RuntimeException::class);
        $body->read(8192);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function toolClosureStages() : array
    {
        return ['tool start' => [false], 'tool finish' => [true]];
    }

    /**
     * Detaching a partially read heartbeat unwinds resource cleanup without advancing execution.
     */
    public function testDetachUnwindsHeartbeatWait() : void
    {
        $cleanedUp = false;
        $advanced = false;
        $stream = new StreamingResponseBody(function (StreamingResponseBody $body) use (&$cleanedUp, &$advanced) : void {
            try {
                $body->heartbeat();
                $advanced = true;
            } finally {
                $cleanedUp = true;
            }
        });
        self::assertSame(':', $stream->read(1));
        $stream->detach();
        self::assertTrue($cleanedUp);
        self::assertFalse($advanced);
        self::assertTrue($stream->eof());
        $stream->close();
    }
}
