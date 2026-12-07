<?php

namespace axenox\GenAI\Tests\PHPUnit\Unit\Facades;

use axenox\GenAI\DataTypes\AiMessageTypeDataType;
use axenox\GenAI\Common\AiPrompt;
use axenox\GenAI\Facades\AiChatFacade;
use axenox\GenAI\Factories\AiFactory;
use exface\Core\CommonLogic\ContextManager;
use exface\Core\CommonLogic\Selectors\FacadeSelector;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\Facades\HttpFacadeRoutingError;
use exface\Core\Interfaces\Log\LoggerInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Covers history routing, request parsing and transcript formatting.
 */
final class AiChatHistoryTest extends TestCase
{
    /**
     * Verifies that only prompt routes build prompts and that multipart prompts retain the conversation UID.
     */
    public function testHistorySkipsPromptParsingAndMultipartRetainsConversationUid() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'chat-history-test']);
        (new ReflectionProperty(Workbench::class, 'context'))->setValue($workbench, new ContextManager($workbench));
        $facade = new AiChatFacade(new FacadeSelector($workbench, AiChatFacade::class));
        $stack = (new ReflectionMethod(AiChatFacade::class, 'getMiddleware'))->invoke($facade);
        $promptMiddleware = $stack[count($stack) - 2];
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::exactly(2))->method('handle')->willReturnCallback(static function (ServerRequest $request) {
            $prompt = $request->getAttribute(AiChatFacade::REQUEST_ATTR_TASK);
            if (str_ends_with($request->getUri()->getPath(), '/history')) {
                self::assertNull($prompt);
            } else {
                self::assertInstanceOf(AiPrompt::class, $prompt);
                self::assertSame('0x1234567890abcdef1234567890abcdef', $prompt->getConversationUid());
                self::assertSame('Follow-up', $prompt->getUserPrompt());
            }
            return new Response(204);
        });

        $base = '/api/aichat/axenox.GenAI.Example%3A1.0.0';
        $history = (new ServerRequest('GET', $base . '/history'))->withQueryParams(['data' => 'invalid JSON']);
        $promptMiddleware->process($history, $handler);

        $multipart = (new ServerRequest('POST', $base . '/deepchat'))->withParsedBody([
            'conversation' => '0x1234567890abcdef1234567890abcdef',
            'message1' => '{"role":"user","text":"Follow-up"}',
        ]);
        $promptMiddleware->process($multipart, $handler);
    }

    /**
     * Verifies that method and UID validation happen before agent resolution.
     */
    public function testHistoryRouteRejectsInvalidRequestsWithoutResolvingAnAgent() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'chat-history-validation-test']);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('logException');
        (new ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, $logger);
        $facade = $this->getMockBuilder(AiChatFacade::class)
            ->setConstructorArgs([new FacadeSelector($workbench, AiChatFacade::class)])
            ->onlyMethods(['findAgent', 'buildHeadersCommon'])
            ->getMock();
        $facade->expects(self::never())->method('findAgent');
        $facade->method('buildHeadersCommon')->willReturn([]);
        $respond = new ReflectionMethod(AiChatFacade::class, 'createResponse');

        $url = '/api/aichat/axenox.GenAI.Example%3A1.0.0/history';
        $response = $respond->invoke($facade, new ServerRequest('POST', $url));
        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET', $response->getHeaderLine('Allow'));

        $request = (new ServerRequest('GET', $url))->withQueryParams(['conversation' => ['invalid']]);
        $response = $respond->invoke($facade, $request);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
    }

    /**
     * Verifies that the transcript preserves message order and excludes internal or empty messages.
     */
    public function testHistoryContainsOnlyOrderedVisibleText() : void
    {
        $messages = [
            AiFactory::createMessage(AiMessageTypeDataType::SYSTEM, 'Instructions'),
            AiFactory::createMessage(AiMessageTypeDataType::USER, 'First prompt'),
            AiFactory::createToolCallMessage('Internal tool call', []),
            AiFactory::createMessage(AiMessageTypeDataType::WARNING, 'Internal warning'),
            AiFactory::createMessage(AiMessageTypeDataType::ASSISTANT, 'Answer'),
            AiFactory::createMessage(AiMessageTypeDataType::ERROR, 'Internal error'),
            AiFactory::createMessage(AiMessageTypeDataType::USER, ''),
            AiFactory::createMessage(AiMessageTypeDataType::USER, 'Follow-up'),
        ];
        $facade = (new \ReflectionClass(AiChatFacade::class))->newInstanceWithoutConstructor();
        $buildHistory = new ReflectionMethod(AiChatFacade::class, 'buildDeepChatHistory');

        self::assertSame([
            ['role' => 'user', 'text' => 'First prompt'],
            ['role' => 'ai', 'text' => 'Answer'],
            ['role' => 'user', 'text' => 'Follow-up'],
        ], $buildHistory->invoke($facade, $messages));
    }

    /**
     * Verifies that the former listing route is rejected without resolving an agent.
     */
    public function testRemovedConversationListRouteIsNotFound() : void
    {
        $facade = $this->getMockBuilder(AiChatFacade::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findAgent', 'buildHeadersCommon'])
            ->getMock();
        $facade->expects(self::never())->method('findAgent');
        $facade->method('buildHeadersCommon')->willReturn([]);
        $respond = new ReflectionMethod(AiChatFacade::class, 'createResponse');

        $url = '/api/aichat/axenox.GenAI.Example%3A1.0.0/conversations';
        $this->expectException(HttpFacadeRoutingError::class);
        $this->expectExceptionMessage('Route "conversations" not found!');
        $respond->invoke($facade, new ServerRequest('GET', $url));
    }
}
