<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Conversation;

use axenox\GenAI\Common\AiToolCall;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Common\Messages\ToolCallMessage;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\HtmlDataType;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\Factories\DataTypeFactory;
use PHPUnit\Framework\TestCase;

/**
 * Verifies navigation across headings and formatted tool output.
 */
class ToolCallMessageNavigationTest extends TestCase
{
    /**
     * Headings from both model text and results participate in Markian's ID deduplication.
     *
     * @return void
     */
    public function testLinksAccountForHeadingsOutsideCallSections() : void
    {
        $workbench = new Workbench();
        $message = new ToolCallMessage("## 1. Search()\n\nIntro", [
            new AiToolCall('Search', 'first', ['](#do-not-replace)']),
            new AiToolCall('Search', 'second', [])
        ], [
            'first' => new AiToolResultString(
                $workbench,
                "## 2. *Search*()\n\nResult",
                DataTypeFactory::createFromPrototype($workbench, MarkdownDataType::class)
            )
        ]);
        $markdown = $message->toMarkdown();

        self::assertStringContainsString('[View result](#1-search-1)', $markdown);
        self::assertStringContainsString('[View result](#2-search-1)', $markdown);
        self::assertStringContainsString('`Search(](#do-not-replace))`', $markdown);
    }

    /**
     * Shortened HTML cannot absorb the next call heading or its truncation notice.
     *
     * @return void
     */
    public function testTruncatedHtmlDoesNotHideLaterCalls() : void
    {
        $workbench = new Workbench();
        $result = '<pre>' . str_repeat('html result ', 2000) . '</pre>';
        $message = new ToolCallMessage('', [
            new AiToolCall('Html', 'html', []),
            new AiToolCall('Next', 'next', [])
        ], [
            'html' => new AiToolResultString(
                $workbench,
                $result,
                DataTypeFactory::createFromPrototype($workbench, HtmlDataType::class)
            )
        ]);
        $markdown = $message->toMarkdown();
        $html = MarkdownDataType::convertMarkdownToHtml($markdown);

        self::assertLessThanOrEqual(ToolCallMessage::MAX_MARKDOWN_LENGTH, mb_strlen($markdown));
        self::assertStringContainsString('```html', $markdown);
        self::assertStringContainsString('<h2>2. Next()</h2>', $html);
        self::assertStringContainsString('[View result](#2-next)', $markdown);
        self::assertSame($result, $message->getToolResults()['html']->getValue());
    }

    /**
     * An unfinished code block in the model's accompanying text stays within that text.
     *
     * @return void
     */
    public function testUnclosedIntroFenceDoesNotHideCallHeading() : void
    {
        $message = new ToolCallMessage("```text\nChecking", [new AiToolCall('Search', 'search', [])]);
        $markdown = $message->toMarkdown();

        self::assertStringContainsString('[View result](#1-search)', $markdown);
        self::assertStringContainsString('<h2>1. Search()</h2>', MarkdownDataType::convertMarkdownToHtml($markdown));
    }
}
