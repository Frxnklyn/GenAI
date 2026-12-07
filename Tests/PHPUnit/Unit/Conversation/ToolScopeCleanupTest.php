<?php

namespace axenox\GenAI\Tests\PHPUnit\Unit\Conversation;

use axenox\GenAI\Common\AbstractAiTaskHandler;
use axenox\GenAI\Common\AiToolCall;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Events\OnAiToolCallEvent;
use axenox\GenAI\Events\OnBeforeAiToolCallEvent;
use axenox\GenAI\Exceptions\AiToolCriticalError;
use axenox\GenAI\Interfaces\AiToolInterface;
use exface\Core\CommonLogic\Tasks\GenericTask;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Interfaces\Events\EventManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers outcome reporting and ordinary event-based cleanup through the shared execution boundary.
 */
final class ToolScopeCleanupTest extends TestCase
{
    /**
     * Runs high-priority after-event cleanup even when preparation or invocation throws.
     */
    #[DataProvider('failureCases')]
    public function testCleanupRunsOnEveryExecutionExit(bool $preparationFails, bool $invocationFails) : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'tool-scope-test']);
        $tool = $this->createMock(AiToolInterface::class);
        $tool->method('getName')->willReturn('tool');
        $tool->method('getWorkbench')->willReturn($workbench);
        $expected = new AiToolResultString($workbench, 'Done');
        if ($preparationFails) {
            $tool->expects(self::never())->method('invoke');
        } elseif ($invocationFails) {
            $tool->expects(self::once())->method('invoke')->willThrowException(new \LogicException('Invocation failed'));
        } else {
            $tool->expects(self::once())->method('invoke')->willReturn($expected);
        }
        $cleanups = 0;
        $beforeEvent = null;
        $before = static function (OnBeforeAiToolCallEvent $event) use ($preparationFails, &$beforeEvent) : void {
            $beforeEvent = $event;
            if ($preparationFails) {
                throw new \RuntimeException('Preparation failed');
            }
        };
        $outcome = null;
        $cleanup = static function (OnAiToolCallEvent $event) use (&$cleanups, &$outcome) : void {
            $cleanups++;
            $outcome = $event;
        };
        $after = static function () use (&$cleanups) : void {
            self::assertSame(1, $cleanups);
            throw new \RuntimeException('Result observer failed');
        };
        $handler = $this->createHandler($workbench, $tool);
        $task = new GenericTask($workbench);
        $call = new AiToolCall('tool', 'call', []);
        try {
            $workbench->eventManager()->addListener(OnBeforeAiToolCallEvent::getEventName(), $before);
            $workbench->eventManager()->addListener(OnAiToolCallEvent::getEventName(), $after);
            $workbench->eventManager()->addListener(
                OnAiToolCallEvent::getEventName(), $cleanup, (int) EventManagerInterface::PRIORITY_MAX
            );
            $result = $handler->callTool($task, $call);
        } finally {
            $workbench->eventManager()->removeListener(OnBeforeAiToolCallEvent::getEventName(), $before);
            $workbench->eventManager()->removeListener(OnAiToolCallEvent::getEventName(), $after);
            $workbench->eventManager()->removeListener(OnAiToolCallEvent::getEventName(), $cleanup);
        }
        self::assertSame(1, $cleanups);
        self::assertSame($preparationFails || $invocationFails, $result->isFailed());
        self::assertInstanceOf(OnAiToolCallEvent::class, $outcome);
        self::assertInstanceOf(OnBeforeAiToolCallEvent::class, $beforeEvent);
        self::assertSame($tool, $beforeEvent->getTool());
        self::assertSame($call, $beforeEvent->getCall());
        self::assertSame($task, $beforeEvent->getTask());
        self::assertSame($tool, $outcome->getTool());
        self::assertSame($call, $outcome->getCall());
        self::assertSame($task, $outcome->getTask());
        self::assertSame($result, $outcome->getResult());
        self::assertSame($result->isFailed(), $outcome->isError());
        self::assertSame($result->getDurationMs(), $outcome->getDurationMs());
        self::assertSame('Result observer failed', $handler->getToolOperationalErrors()[0]->getMessage());
        if (!$preparationFails && !$invocationFails) {
            self::assertSame($expected, $result);
            self::assertNull($outcome->getException());
        } else {
            self::assertInstanceOf(AiToolCriticalError::class, $outcome->getException());
            self::assertSame($result->getExceptions()[0], $outcome->getException());
            self::assertSame(
                $preparationFails ? 'Preparation failed' : 'Invocation failed',
                $outcome->getException()->getPrevious()->getMessage()
            );
        }
    }

    /**
     * Describes failures on either side of invocation without changing cleanup expectations.
     *
     * @return array<string, array{bool, bool}>
     */
    public static function failureCases() : array
    {
        return ['success' => [false, false], 'preparation failure' => [true, false], 'invocation failure' => [false, true]];
    }

    /**
     * Reports returned failures without inventing a caught exception.
     */
    public function testReturnedFailureIsAnErrorWithoutAnException() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'tool-scope-error-test']);
        $tool = $this->createMock(AiToolInterface::class);
        $tool->method('getName')->willReturn('tool');
        $tool->method('getWorkbench')->willReturn($workbench);
        $expected = (new AiToolResultString($workbench, 'Rejected'))->setFailed(true);
        $tool->method('invoke')->willReturn($expected);
        $outcome = null;
        $after = static function (OnAiToolCallEvent $event) use (&$outcome) : void {
            $outcome = $event;
        };
        try {
            $workbench->eventManager()->addListener(OnAiToolCallEvent::getEventName(), $after);
            $result = $this->createHandler($workbench, $tool)->callTool(
                new GenericTask($workbench), new AiToolCall('tool', 'call', [])
            );
        } finally {
            $workbench->eventManager()->removeListener(OnAiToolCallEvent::getEventName(), $after);
        }
        self::assertSame($expected, $result);
        self::assertInstanceOf(OnAiToolCallEvent::class, $outcome);
        self::assertTrue($outcome->isError());
        self::assertNull($outcome->getException());
    }

    /**
     * Keeps rejected requests outside the before/after lifecycle.
     */
    public function testUnknownToolsAndInvalidArgumentsDoNotEmitEitherEvent() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'tool-scope-preflight-test']);
        $tool = $this->createMock(AiToolInterface::class);
        $tool->method('getName')->willReturn('tool');
        $tool->method('normalizeArguments')->willThrowException(new \InvalidArgumentException('Invalid arguments'));
        $tool->expects(self::never())->method('invoke');
        $events = [];
        $listener = static function ($event) use (&$events) : void {
            $events[] = $event;
        };
        $handler = $this->createHandler($workbench, $tool);
        try {
            $workbench->eventManager()->addListener(OnBeforeAiToolCallEvent::getEventName(), $listener);
            $workbench->eventManager()->addListener(OnAiToolCallEvent::getEventName(), $listener);
            $task = new GenericTask($workbench);
            self::assertTrue($handler->callTool($task, new AiToolCall('unknown', 'unknown', []))->isFailed());
            self::assertTrue($handler->callTool($task, new AiToolCall('tool', 'invalid', []))->isFailed());
        } finally {
            $workbench->eventManager()->removeListener(OnBeforeAiToolCallEvent::getEventName(), $listener);
            $workbench->eventManager()->removeListener(OnAiToolCallEvent::getEventName(), $listener);
        }
        self::assertSame([], $events);
    }

    /**
     * Supplies a tool without loading persisted handler configuration.
     *
     * @param Workbench $workbench
     * @param AiToolInterface $tool
     * @return AbstractAiTaskHandler
     */
    private function createHandler(Workbench $workbench, AiToolInterface $tool) : AbstractAiTaskHandler
    {
        return new class($workbench, $tool) extends AbstractAiTaskHandler {
            /**
             * Creates an in-memory execution fixture.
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
    }
}
