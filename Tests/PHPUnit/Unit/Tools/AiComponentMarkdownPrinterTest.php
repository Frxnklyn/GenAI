<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Tools;

use axenox\GenAI\Common\MarkdownPrinters\AbstractAiComponentMarkdownPrinter;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Facades\MarkdownPrinterInterface;
use PHPUnit\Framework\TestCase;

class AiComponentMarkdownPrinterTest extends TestCase
{
    public function testRedactsNestedSensitivePropertiesWithoutChangingInput() : void
    {
        $printer = new TestAiComponentMarkdownPrinter();
        $config = new UxonObject([
            'url' => 'https://example.test',
            'Password' => 'secret-one',
            'tools' => [
                'api' => ['access_token' => 'secret-two', 'api_key' => 'secret-three', 'description' => 'visible'],
                'list' => [['client_secret' => 'secret-four']]
            ]
        ]);
        $markdown = $printer->printConfig($config);
        foreach (['secret-one', 'secret-two', 'secret-three', 'secret-four'] as $value) {
            self::assertStringNotContainsString($value, $markdown);
        }
        self::assertStringContainsString('visible', $markdown);
        self::assertSame(4, substr_count($markdown, '***'));
        self::assertSame('secret-one', $config->getProperty('Password'));
    }

    public function testComponentLinkEncodesSelector() : void
    {
        $printer = new TestAiComponentMarkdownPrinter();
        self::assertSame(
            'api/docs/exface/Core/Docs/Metamodel/Model_components.md?component=ai_agent_version&selector=app.agent%3A1.0%2Btest',
            $printer->componentUrl('ai_agent_version', 'app.agent:1.0+test')
        );
    }
}

class TestAiComponentMarkdownPrinter extends AbstractAiComponentMarkdownPrinter
{
    public static function constructForInstance(object $instance) : MarkdownPrinterInterface
    {
        return new self();
    }

    public function getMarkdown() : string
    {
        return '';
    }

    public function printConfig(UxonObject $uxon) : string
    {
        return $this->buildUxonConfig($uxon);
    }

    public function componentUrl(string $component, string $selector) : string
    {
        return $this->buildComponentDocsUrl($component, $selector);
    }
}
