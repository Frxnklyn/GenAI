<?php

namespace axenox\GenAI\Tests\PHPUnit\Unit\Facades;

use axenox\GenAI\Common\AiPrompt;
use axenox\GenAI\Exceptions\AiPromptError;
use axenox\GenAI\Exceptions\AiTimeoutError;
use axenox\GenAI\Facades\AiChatFacade;
use axenox\GenAI\Interfaces\AiAgentInterface;
use exface\Core\CommonLogic\ContextManager;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Security\AuthenticationToken\AnonymousAuthToken;
use exface\Core\CommonLogic\Security\SecurityManager;
use exface\Core\CommonLogic\Selectors\FacadeSelector;
use exface\Core\CommonLogic\Workbench;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Verifies timeout serialization and translations, not the authentication lifecycle.
 */
class AiChatTimeoutResponseTest extends TestCase
{
    /**
     * The first timed-out request returns its newly saved UID with actionable translated guidance.
     */
    #[DataProvider('locales')]
    public function testTimeoutIncludesContinuationGuidanceAndConversationId(string $locale, string $guidance) : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'chat-timeout-test']);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, new Model($workbench));
        (new ReflectionProperty(Workbench::class, 'context'))->setValue($workbench, new ContextManager($workbench));
        $workbench->getContext()->getScopeSession()->setSessionLocale($locale);
        $security = (new ReflectionClass(SecurityManager::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(SecurityManager::class, 'authenticatedToken'))->setValue(
            $security, new AnonymousAuthToken($workbench)
        );
        (new ReflectionProperty(Workbench::class, 'security'))->setValue($workbench, $security);
        $facade = $this->getMockBuilder(AiChatFacade::class)
            ->setConstructorArgs([new FacadeSelector($workbench, AiChatFacade::class)])
            ->onlyMethods(['buildHeadersCommon'])
            ->getMock();
        $facade->method('buildHeadersCommon')->willReturn([]);
        $prompt = new AiPrompt($workbench);
        $prompt->setConversationUid('0x1234567890abcdef1234567890abcdef');
        $error = new AiPromptError(
            $this->createStub(AiAgentInterface::class),
            $prompt,
            'Failed to query LLM.',
            null,
            new AiTimeoutError('AI agent thinking time limit reached.')
        );

        $response = (new ReflectionMethod(AiChatFacade::class, 'createResponseFromError'))->invoke(
            $facade, $error, new ServerRequest('POST', '/api/aichat/test.App.Agent/deepchat')
        );
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(500, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame($prompt->getConversationUid(), $body['conversation']);
        self::assertStringContainsString($guidance, $body['error']);
        self::assertStringContainsString('"continue"', $body['error']);
        self::assertSame($error->getId(), $body['logId']);
    }

    /**
     * Covers both maintained chat languages.
     */
    public static function locales() : array
    {
        return ['English' => ['en_US', 'The time limit'], 'German' => ['de_DE', 'Das Zeitlimit']];
    }
}
