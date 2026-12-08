<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Conversation;

use axenox\GenAI\Common\AiToolResultString;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\JsonDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\DataTypeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verifies that Markdown JSON formatting leaves retained values and direct tool responses intact.
 */
class ToolResultJsonFormattingTest extends TestCase
{
    /**
     * JSON is indented before diagnostics are appended, without changing the stored value.
     * 
     * @return void
     */
    public function testFormatsOnlyMarkdown(): void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $json = '{"rows":[{"PRICE":0,"ACTIVE":false,"OPTIONAL":null}],"empty":{}}';
        $result = new AiToolResultString(
            $workbench,
            $json,
            DataTypeFactory::createFromPrototype($workbench, JsonDataType::class),
            [],
            [new RuntimeException('Example diagnostic')]
        );

        $markdown = $result->getValueAsMarkdown();
        self::assertStringContainsString("\n    \"rows\": [\n", $markdown);
        self::assertEquals(
            json_decode($json, false, 512, JSON_THROW_ON_ERROR),
            json_decode(substr($markdown, strpos($markdown, "\n") + 1, -4), false, 512, JSON_THROW_ON_ERROR)
        );
        self::assertStringNotContainsString('Example diagnostic', $markdown);
        self::assertStringContainsString("\n    \"rows\": [\n", $result->getValueAsMarkdown(true));
        self::assertStringContainsString("}\n\nERROR: Example diagnostic", $result->getValueAsMarkdown(true));
        self::assertSame($json, $result->getValue());
        self::assertSame($json . "\n\nERROR: Example diagnostic\n\nTool execution failed. Do not repeat the same call unchanged.", $result->getValueWithMetadata());
        self::assertSame($json, $result->exportUxonObject()->getProperty('value'));
    }

    /**
     * Human-readable tool messages use fast formatting while retaining exact raw output.
     *
     * @return void
     */
    public function testUsesNonLosslessFormattingForToolMessages(): void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $json = '{"value":1.2300,"key":1,"key":2}';
        $result = new AiToolResultString(
            $workbench,
            $json,
            DataTypeFactory::createFromPrototype($workbench, JsonDataType::class)
        );

        self::assertStringContainsString("\n    \"value\": 1.23,\n    \"key\": 2\n", $result->getValueAsMarkdown());
        self::assertSame($json, $result->getValue());
        self::assertSame($json, $result->getValueWithMetadata());
    }

    /**
     * Formatting must not replace malformed output or reinterpret plain text as JSON.
     * 
     * @param string $value
     * @param string $type
     * @return void
     */
    #[DataProvider('unchangedValues')]
    public function testPreservesOtherOutput(string $value, string $type): void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $result = new AiToolResultString($workbench, $value, DataTypeFactory::createFromPrototype($workbench, $type));

        $markdown = $result->getValueAsMarkdown();
        self::assertSame($value, substr($markdown, strpos($markdown, "\n") + 1, -4));
        self::assertSame($value, $result->getValueWithMetadata());
    }

    /**
     * @return iterable<string,array{string,string}>
     */
    public static function unchangedValues(): iterable
    {
        yield 'empty JSON result' => ['', JsonDataType::class];
        yield 'invalid JSON result' => ['{"incomplete":', JsonDataType::class];
        yield 'plain text containing JSON' => ['{"rows":[1,2]}', StringDataType::class];
    }
}
