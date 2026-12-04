<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Conversation;

use axenox\GenAI\Common\AiToolCall;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Common\Messages\ToolCallMessage;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\Factories\DataTypeFactory;
use PHPUnit\Framework\TestCase;

/**
 * Verifies fence boundaries for previews containing Windows line endings.
 */
class ToolCallMessageLineEndingsTest extends TestCase
{
    /**
     * A CRLF fence in the accompanying text is closed before the overview.
     *
     * @return void
     */
    public function testUnclosedCrlfIntroKeepsCallNavigable() : void
    {
        $message = new ToolCallMessage("```text\r\nChecking", [new AiToolCall('Search', 'search', [])]);
        $markdown = $message->toMarkdown();

        self::assertStringContainsString('[View result](#1-search)', $markdown);
        self::assertStringContainsString('<h2>1. Search()</h2>', MarkdownDataType::convertMarkdownToHtml($markdown));
    }

    /**
     * Truncated CRLF results do not absorb subsequent call headings.
     *
     * @return void
     */
    public function testTruncatedCrlfFenceKeepsLaterCallNavigable() : void
    {
        $workbench = new Workbench();
        $message = new ToolCallMessage('', [
            new AiToolCall('First', 'first', []),
            new AiToolCall('Last', 'last', [])
        ], [
            'first' => new AiToolResultString(
                $workbench,
                "~~~text\r\n" . str_repeat("line\r\n", 4000) . "~~~\r\n",
                DataTypeFactory::createFromPrototype($workbench, MarkdownDataType::class)
            )
        ]);
        $markdown = $message->toMarkdown();

        self::assertLessThanOrEqual(ToolCallMessage::MAX_MARKDOWN_LENGTH, mb_strlen($markdown));
        self::assertStringContainsString('[View result](#2-last)', $markdown);
        self::assertStringContainsString('<h2>2. Last()</h2>', MarkdownDataType::convertMarkdownToHtml($markdown));
    }
}
