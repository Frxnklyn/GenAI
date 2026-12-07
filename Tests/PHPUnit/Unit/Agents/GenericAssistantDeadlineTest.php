<?php

namespace axenox\GenAI\Tests\PHPUnit\Unit\Agents;

use axenox\GenAI\AI\Agents\GenericAssistant;
use axenox\GenAI\Common\AiPrompt;
use axenox\GenAI\Common\AiToolCall;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Common\DataQueries\AiQuery;
use axenox\GenAI\Common\Selectors\AiAgentSelector;
use axenox\GenAI\Exceptions\AiTimeoutError;
use axenox\GenAI\Factories\AiFactory;
use axenox\GenAI\Interfaces\AiConversationInterface;
use axenox\GenAI\Interfaces\AiToolInterface;
use axenox\GenAI\Interfaces\HttpResponseAdapterInterface;
use axenox\GenAI\Interfaces\AiConnectorInterface;
use axenox\GenAI\Common\Messages\OutputMessage;
use axenox\GenAI\Events\OnAiQueryResponseReceivedEvent;
use exface\Core\CommonLogic\Workbench;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Exercises cumulative prompt deadlines without sleeping or calling an LLM.
 */
class GenericAssistantDeadlineTest extends TestCase
{
    /**
     * Every received exchange is announced once before persistence, including the final non-tool answer.
     */
    public function testQueryResponsesAreAnnouncedBeforePersistenceAcrossToolRounds() : void
    {
        $workbench = new Workbench();
        $prompt = new AiPrompt($workbench);
        $conversation = $this->createMock(AiConversationInterface::class);
        $tool = $this->createMock(AiToolInterface::class);
        $tool->method('getName')->willReturn('Read');
        $tool->method('getAliasWithNamespace')->willReturn('test.App.Read');
        $tool->method('normalizeArguments')->willReturn([]);
        $tool->expects(self::exactly(2))->method('invoke')->willReturn(new AiToolResultString($workbench, 'Read'));
        $queries = [];
        foreach ([
            AiFactory::createToolCallMessage('', [new AiToolCall('Read', 'first', [])])->withIdentity('batch1', 'conversation', 1),
            AiFactory::createToolCallMessage('', [new AiToolCall('Read', 'second', [])])->withIdentity('batch2', 'conversation', 2),
            new OutputMessage('Done')
        ] as $message) {
            $adapter = $this->createMock(HttpResponseAdapterInterface::class);
            $adapter->expects(self::once())->method('getResponseMessage')->willReturn($message);
            $queries[] = (new AiQuery($workbench, $conversation))->withResponse(new Response(), $adapter);
        }
        $received = [];
        $workbench->eventManager()->addListener(OnAiQueryResponseReceivedEvent::getEventName(),
            static function (OnAiQueryResponseReceivedEvent $event) use ($prompt, &$received) : void {
                self::assertSame($prompt, $event->getPrompt());
                $received[] = $event->getQuery();
                self::assertNotNull($event->getQuery()->getResponseMessage());
            }
        );
        $conversation->expects(self::exactly(2))->method('saveToolCalls')->willReturnCallback(
            static function ($message, $query) use (&$received) {
                self::assertSame($query, end($received));
                return $message;
            }
        );
        $conversation->method('saveToolCallStart')->willReturn('detail');
        $conversation->expects(self::exactly(2))->method('saveToolResults');
        $connector = $this->createMock(AiConnectorInterface::class);
        $connector->expects(self::exactly(2))->method('query')->willReturn($queries[1], $queries[2]);
        $agent = $this->getMockBuilder(GenericAssistant::class)
            ->setConstructorArgs([new AiAgentSelector($workbench, 'test.App.Agent')])
            ->onlyMethods(['getTools', 'createQuery', 'getConnection'])->getMock();
        $agent->method('getTools')->willReturn([$tool]);
        $agent->method('getConnection')->willReturn($connector);
        $agent->expects(self::exactly(2))->method('createQuery')->willReturn(new AiQuery($workbench, $conversation));
        $result = (new ReflectionMethod(GenericAssistant::class, 'handleToolCalls'))->invoke(
            $agent, $prompt, $queries[0], $conversation
        );
        self::assertSame($queries[2], $result);
        self::assertSame($queries, $received);
    }

    /**
     * Receipt is announced before lazy parsing, and a subsequent parsing failure still propagates.
     */
    public function testReceivedEventDoesNotForceResponseParsing() : void
    {
        $workbench = new Workbench();
        $received = false;
        $workbench->eventManager()->addListener(OnAiQueryResponseReceivedEvent::getEventName(),
            static function () use (&$received) : void {
                $received = true;
            }
        );
        $adapter = $this->createMock(HttpResponseAdapterInterface::class);
        $failure = new \RuntimeException('Invalid response');
        $adapter->expects(self::once())->method('getResponseMessage')->willReturnCallback(
            static function () use (&$received, $failure) {
                self::assertTrue($received);
                throw $failure;
            }
        );
        $query = (new AiQuery($workbench))->withResponse(new Response(), $adapter);
        $agent = new GenericAssistant(new AiAgentSelector($workbench, 'test.App.Agent'));
        try {
            (new ReflectionMethod(GenericAssistant::class, 'handleToolCalls'))->invoke(
                $agent, new AiPrompt($workbench), $query, $this->createStub(AiConversationInterface::class)
            );
            self::fail('Response parsing should fail.');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertTrue($received);
    }

    /**
     * Subsequent queries share the original deadline instead of receiving a new budget.
     */
    public function testQueriesShareDeadlineAndRefuseAnExpiredBudget() : void
    {
        $workbench = new Workbench();
        $agent = $this->getMockBuilder(GenericAssistant::class)
            ->setConstructorArgs([new AiAgentSelector($workbench, 'test.App.Agent')])
            ->onlyMethods(['getTools'])
            ->getMock();
        $agent->method('getTools')->willReturn([]);
        $conversation = $this->createStub(AiConversationInterface::class);
        $conversation->method('getMessagesActive')->willReturn([]);
        $deadline = hrtime(true) / 1e9 + 60;
        $timer = new ReflectionProperty(GenericAssistant::class, 'thinkingDeadline');
        $timer->setValue($agent, $deadline);
        $create = new ReflectionMethod(GenericAssistant::class, 'createQuery');
        self::assertSame($deadline, $create->invoke($agent, $conversation)->getDeadline());
        self::assertSame($deadline, $create->invoke($agent, $conversation)->getDeadline());

        $timer->setValue($agent, hrtime(true) / 1e9 - 1);
        $this->expectException(AiTimeoutError::class);
        $create->invoke($agent, $conversation);
    }

    /**
     * A completed effect is saved once and later tools are explicitly skipped before stopping.
     */
    public function testTimeoutPreservesCompletedResultsAndDoesNotStartRemainingTools() : void
    {
        $workbench = new Workbench();
        $agent = $this->getMockBuilder(GenericAssistant::class)
            ->setConstructorArgs([new AiAgentSelector($workbench, 'test.App.Agent')])
            ->onlyMethods(['getTools', 'createQuery'])
            ->getMock();
        $timer = new ReflectionProperty(GenericAssistant::class, 'thinkingDeadline');
        $timer->setValue($agent, hrtime(true) / 1e9 + 60);
        $completed = new AiToolResultString($workbench, 'Write completed.');
        $tool = $this->createMock(AiToolInterface::class);
        $tool->method('getName')->willReturn('Write');
        $tool->method('getAliasWithNamespace')->willReturn('test.App.Write');
        $tool->method('normalizeArguments')->willReturn([]);
        $tool->expects(self::once())->method('invoke')->willReturnCallback(
            static function () use ($completed, $timer, $agent) : AiToolResultString {
                $timer->setValue($agent, hrtime(true) / 1e9 - 1);
                return $completed;
            }
        );
        $agent->method('getTools')->willReturn([$tool]);
        $agent->expects(self::never())->method('createQuery');
        $message = AiFactory::createToolCallMessage('', [
            new AiToolCall('Write', 'first', []),
            new AiToolCall('Write', 'second', [])
        ])->withIdentity('batch', 'conversation', 1);
        $adapter = $this->createStub(HttpResponseAdapterInterface::class);
        $adapter->method('getResponseMessage')->willReturn($message);
        $query = (new AiQuery($workbench))->withResponse(new Response(), $adapter);
        $conversation = $this->createMock(AiConversationInterface::class);
        $conversation->expects(self::once())->method('saveToolCalls')->willReturn($message);
        $conversation->expects(self::once())->method('saveToolCallStart')->willReturn('detail');
        $conversation->expects(self::once())->method('saveToolCallEnd')->with('detail', $completed, self::anything());
        $conversation->expects(self::once())->method('saveToolResults')->willReturnCallback(
            static function (string $id, array $results) use ($completed) : void {
                self::assertSame('batch', $id);
                self::assertSame($completed, $results['first']);
                self::assertTrue($results['second']->isFailed());
                self::assertStringContainsString('Not executed:', $results['second']->getValue());
                self::assertCount(1, $results['second']->getWarnings());
                self::assertSame([], $results['second']->getErrors());
            }
        );
        $conversation->expects(self::never())->method('reportOperationalError');

        $this->expectException(AiTimeoutError::class);
        (new ReflectionMethod(GenericAssistant::class, 'handleToolCalls'))->invoke(
            $agent, new AiPrompt($workbench), $query, $conversation
        );
    }
}
