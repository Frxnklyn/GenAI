<?php

namespace axenox\GenAI\Tests\PHPUnit\Unit\Facades;

use axenox\GenAI\Common\AiPrompt;
use axenox\GenAI\Common\AbstractAiTaskHandler;
use axenox\GenAI\Common\AiToolCall;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Events\OnAiToolCallEvent;
use axenox\GenAI\Events\OnBeforeAiToolCallEvent;
use axenox\GenAI\Facades\AiChatFacade;
use axenox\GenAI\Interfaces\AiAgentInterface;
use axenox\GenAI\Interfaces\AiResponseInterface;
use axenox\GenAI\Interfaces\AiToolInterface;
use exface\Core\CommonLogic\DataManager;
use exface\Core\CommonLogic\DataSheets\DataSheet;
use exface\Core\CommonLogic\DataTransaction;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Selectors\FacadeSelector;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Events\DataSheet\OnCreateDataEvent;
use exface\Core\Events\DataSheet\OnDeleteDataEvent;
use exface\Core\Events\DataSheet\OnReadDataEvent;
use exface\Core\Events\DataSheet\OnUpdateDataEvent;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Log\LoggerInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Covers reply effects and exception-safe tool scope cleanup with a real event manager.
 */
final class AiChatEffectsTest extends TestCase
{
    /**
     * Emits only tool writes, including nested and repeated calls, in successful and failed replies.
     */
    #[DataProvider('responseCases')]
    public function testResponseEffectsSurviveNestedCallsAndFailures(string $route, bool $fail) : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'chat-effects-test']);
        $logger = $this->createMock(LoggerInterface::class);
        if ($fail) {
            $logger->expects(self::once())->method('logException');
        }
        (new ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, $logger);
        $object = new MetaObject(new Model($workbench));
        $object->setAlias('ITEM');
        $object->setNamespace('test.App');
        $sheet = new DataSheet($object);
        $outsideObject = new MetaObject(new Model($workbench));
        $outsideObject->setAlias('CONVERSATION');
        $outsideObject->setNamespace('test.App');
        $outsideSheet = new DataSheet($outsideObject);
        $transaction = new DataTransaction(new DataManager($workbench));
        $tool = $this->createMock(AiToolInterface::class);
        $tool->method('getWorkbench')->willReturn($workbench);
        $result = new AiToolResultString($workbench);
        $answer = $this->createMock(AiResponseInterface::class);
        $answer->method('getMessage')->willReturn('Done');
        $answer->method('getConversationId')->willReturn('conversation-id');
        $answer->method('getStatusMessages')->willReturn([]);
        $answer->method('toArray')->willReturn(['text' => 'Done']);
        $agent = $this->createMock(AiAgentInterface::class);
        $agent->method('handle')->willReturnCallback(static function () use ($workbench, $sheet, $outsideSheet, $transaction, $tool, $result, $answer, $fail) {
            $events = $workbench->eventManager();
            $outerCall = new AiToolCall('write', 'outer', []);
            $nestedCall = new AiToolCall('write', 'nested', []);
            $nextCall = new AiToolCall('write', 'next', []);
            $events->dispatch(new OnCreateDataEvent($outsideSheet, $transaction, 1));
            $events->dispatch(new OnBeforeAiToolCallEvent($tool, $outerCall));
            $events->dispatch(new OnBeforeAiToolCallEvent($tool, $nestedCall));
            $events->dispatch(new OnDeleteDataEvent($sheet, $transaction, 1));
            $events->dispatch(new OnAiToolCallEvent($tool, $nestedCall, $result));
            self::assertNotEmpty($events->getListeners(OnUpdateDataEvent::getEventName()));
            $events->dispatch(new OnUpdateDataEvent($sheet, $transaction, 1));
            $events->dispatch(new OnAiToolCallEvent($tool, $outerCall, $result));
            self::assertSame([], $events->getListeners(OnUpdateDataEvent::getEventName()));
            $events->dispatch(new OnBeforeAiToolCallEvent($tool, $nextCall));
            $events->dispatch(new OnDeleteDataEvent($sheet, $transaction, 1));
            if ($fail) {
                $error = new \RuntimeException('Reply failed after writing');
                $events->dispatch(new OnAiToolCallEvent(
                    $tool, $nextCall, (new AiToolResultString($workbench))->setFailed(true), null, null, $error
                ));
                self::assertSame([], $events->getListeners(OnUpdateDataEvent::getEventName()));
                $events->dispatch(new OnUpdateDataEvent($outsideSheet, $transaction, 1));
                throw $error;
            }
            $events->dispatch(new OnAiToolCallEvent($tool, $nextCall, $result));
            $events->dispatch(new OnUpdateDataEvent($outsideSheet, $transaction, 1));
            return $answer;
        });
        $facade = $this->getMockBuilder(AiChatFacade::class)
            ->setConstructorArgs([new FacadeSelector($workbench, AiChatFacade::class)])
            ->onlyMethods(['findAgent', 'buildHeadersCommon', 'createResponseFromError'])
            ->getMock();
        $facade->method('findAgent')->willReturn($agent);
        $facade->method('buildHeadersCommon')->willReturn([]);
        $facade->method('createResponseFromError')->willReturn(new Response(
            500, ['Content-Type' => 'application/json'], '{"error":"Reply failed after writing"}'
        ));
        $request = (new ServerRequest('POST', '/api/aichat/test.App.Agent/' . $route))
            ->withAttribute(AiChatFacade::REQUEST_ATTR_TASK, new AiPrompt($workbench));
        $response = (new ReflectionMethod(AiChatFacade::class, 'createResponse'))->invoke($facade, $request);
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($fail ? 500 : 200, $response->getStatusCode());
        self::assertSame([['name' => '', 'effected_object' => 'test.App.ITEM', 'handles_changes' => false]], $body['effects']);
        self::assertSame($fail ? 'Reply failed after writing' : 'Done', $body[$fail ? 'error' : 'text']);
        foreach ([OnBeforeAiToolCallEvent::getEventName(), OnAiToolCallEvent::getEventName(),
            OnCreateDataEvent::getEventName(), OnUpdateDataEvent::getEventName(), OnDeleteDataEvent::getEventName()] as $event) {
            self::assertSame([], $workbench->eventManager()->getListeners($event));
        }
    }

    /**
     * Returns prompt response formats and the partial-write failure scenario.
     *
     * @return array<string, array{string, bool}>
     */
    public static function responseCases() : array
    {
        return ['deepchat' => ['deepchat', false], 'completions' => ['completions', false], 'failed reply' => ['deepchat', true]];
    }

    /**
     * Logs a broken observer and leaves read-only replies and subsequent requests unaffected.
     */
    public function testObserverFailureDoesNotStopTheReplyOrLeakIntoTheNextRequest() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'chat-effects-error-test']);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('logException')->with(self::callback(
            static fn (\Throwable $error) : bool => str_contains($error->getMessage(), 'Broken data event')
        ));
        (new ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, $logger);
        $sheet = new DataSheet(new MetaObject(new Model($workbench)));
        $transaction = new DataTransaction(new DataManager($workbench));
        $brokenEvent = new class($sheet, $transaction, 1) extends OnCreateDataEvent {
            /**
             * {@inheritDoc}
             * @see OnCreateDataEvent::getEventName()
             */
            public static function getEventName() : string
            {
                return OnCreateDataEvent::getEventName();
            }

            /**
             * {@inheritDoc}
             * @see OnCreateDataEvent::getDataSheet()
             */
            public function getDataSheet() : DataSheetInterface
            {
                throw new \RuntimeException('Broken data event');
            }
        };
        $tool = $this->createMock(AiToolInterface::class);
        $tool->method('getWorkbench')->willReturn($workbench);
        $answer = $this->createMock(AiResponseInterface::class);
        $agent = $this->createMock(AiAgentInterface::class);
        $agent->method('handle')->willReturnCallback(static function () use ($workbench, $tool, $brokenEvent, $answer) {
            $call = new AiToolCall('write', 'call', []);
            $workbench->eventManager()->dispatch(new OnBeforeAiToolCallEvent($tool, $call));
            $workbench->eventManager()->dispatch($brokenEvent);
            $workbench->eventManager()->dispatch(new OnAiToolCallEvent($tool, $call, new AiToolResultString($workbench)));
            return $answer;
        });
        $facade = new AiChatFacade(new FacadeSelector($workbench, AiChatFacade::class));
        $handle = new ReflectionMethod(AiChatFacade::class, 'handlePromptWithEffects');
        $effects = [];
        self::assertSame($answer, $handle->invokeArgs($facade, [$agent, new AiPrompt($workbench), &$effects]));
        self::assertSame([], $effects);

        $readAgent = $this->createMock(AiAgentInterface::class);
        $readAgent->method('handle')->willReturnCallback(static function () use ($workbench, $tool, $sheet, $answer) {
            $call = new AiToolCall('read', 'call', []);
            $workbench->eventManager()->dispatch(new OnBeforeAiToolCallEvent($tool, $call));
            $workbench->eventManager()->dispatch(new OnReadDataEvent($sheet, null, 0, 1));
            $workbench->eventManager()->dispatch(new OnAiToolCallEvent($tool, $call, new AiToolResultString($workbench)));
            return $answer;
        });
        self::assertSame($answer, $handle->invokeArgs($facade, [$readAgent, new AiPrompt($workbench), &$effects]));
        self::assertSame([], $effects);
        self::assertSame([], $workbench->eventManager()->getListeners(OnCreateDataEvent::getEventName()));
    }

    /**
     * Stops tracking a failed real tool before an earlier-registered result observer throws.
     */
    public function testFailedToolCleanupPrecedesThrowingResultObserver() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'chat-effects-completion-test']);
        $object = new MetaObject(new Model($workbench));
        $object->setNamespace('test.App');
        $object->setAlias('ITEM');
        $sheet = new DataSheet($object);
        $outsideObject = new MetaObject(new Model($workbench));
        $outsideObject->setNamespace('test.App');
        $outsideObject->setAlias('CONVERSATION');
        $outsideSheet = new DataSheet($outsideObject);
        $transaction = new DataTransaction(new DataManager($workbench));
        $tool = $this->createMock(AiToolInterface::class);
        $tool->method('getName')->willReturn('write');
        $tool->expects(self::once())->method('invoke')->willReturnCallback(static function () use ($workbench, $sheet, $transaction) {
            $workbench->eventManager()->dispatch(new OnDeleteDataEvent($sheet, $transaction, 1));
            throw new \LogicException('Failed after writing');
        });
        $handler = new class($workbench, $tool) extends AbstractAiTaskHandler {
            /**
             * Creates a handler without persisted model configuration.
             *
             * @param Workbench $workbench
             * @param AiToolInterface $tool
             */
            public function __construct(Workbench $workbench, AiToolInterface $tool)
            {
                $this->workbench = $workbench;
                $this->tools = [$tool];
            }
        };
        $observer = static function (OnAiToolCallEvent $event) use ($workbench) : void {
            self::assertTrue($event->isError());
            self::assertNotNull($event->getException());
            self::assertSame([], $workbench->eventManager()->getListeners(OnDeleteDataEvent::getEventName()));
            throw new \RuntimeException('Result observer failed');
        };
        $answer = $this->createMock(AiResponseInterface::class);
        $agent = $this->createMock(AiAgentInterface::class);
        $agent->method('handle')->willReturnCallback(static function ($prompt) use ($handler, $workbench, $outsideSheet, $transaction, $answer) {
            self::assertTrue($handler->callTool($prompt, new AiToolCall('write', 'call', []))->isFailed());
            self::assertSame('Result observer failed', $handler->getToolOperationalErrors()[0]->getMessage());
            $workbench->eventManager()->dispatch(new OnUpdateDataEvent($outsideSheet, $transaction, 1));
            return $answer;
        });
        $facade = new AiChatFacade(new FacadeSelector($workbench, AiChatFacade::class));
        $effects = [];
        try {
            $workbench->eventManager()->addListener(OnAiToolCallEvent::getEventName(), $observer);
            $response = (new ReflectionMethod(AiChatFacade::class, 'handlePromptWithEffects'))->invokeArgs(
                $facade, [$agent, new AiPrompt($workbench), &$effects]
            );
        } finally {
            $workbench->eventManager()->removeListener(OnAiToolCallEvent::getEventName(), $observer);
        }
        self::assertSame($answer, $response);
        self::assertSame([['name' => '', 'effected_object' => 'test.App.ITEM', 'handles_changes' => false]], $effects);
        self::assertSame([], $workbench->eventManager()->getListeners(OnAiToolCallEvent::getEventName()));
    }
}
