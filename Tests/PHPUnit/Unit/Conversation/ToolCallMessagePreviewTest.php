<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Conversation;

use axenox\GenAI\Common\AiToolCall;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Common\Messages\ToolCallMessage;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\MarkdownDataType;
use PHPUnit\Framework\TestCase;

/**
 * Verifies bounded, navigable previews without changing retained tool results.
 */
class ToolCallMessagePreviewTest extends TestCase
{
    /**
     * Every long response retains a heading and a preview, including repeated tool names.
     *
     * @return void
     */
    public function testLongResponsesShareBudgetAndKeepAllTargets() : void
    {
        $workbench = new Workbench();
        $calls = [];
        $results = [];
        foreach (['first', 'second', 'third'] as $id) {
            $calls[] = new AiToolCall('ReadFile', $id, [$id]);
            $results[$id] = new AiToolResultString($workbench, $id . "\n```\n" . str_repeat("\u{00FC}", 16000));
        }
        $message = new ToolCallMessage('', $calls, $results);
        $markdown = $message->toMarkdown();
        $html = MarkdownDataType::convertMarkdownToHtml($markdown);

        self::assertLessThanOrEqual(ToolCallMessage::MAX_MARKDOWN_LENGTH, mb_strlen($markdown));
        self::assertSame(3, substr_count($markdown, 'Preview truncated;'));
        foreach (array_keys($results) as $index => $id) {
            $position = $index + 1;
            self::assertStringContainsString("[View result](#{$position}-readfile)", $markdown);
            self::assertStringContainsString("<h2>{$position}. ReadFile()</h2>", $html);
            self::assertStringContainsString("````\n{$id}\n```\n", $markdown);
            self::assertSame($id . "\n```\n" . str_repeat("\u{00FC}", 16000), $results[$id]->getValue());
        }
    }

    /**
     * Small results remain complete and leave their unused space to longer results.
     *
     * @return void
     */
    public function testShortResponseLeavesBudgetForLongResponse() : void
    {
        $workbench = new Workbench();
        $message = new ToolCallMessage('', [
            new AiToolCall('Long', 'long', []),
            new AiToolCall('Short', 'short', [])
        ], [
            'long' => new AiToolResultString($workbench, str_repeat('x', 20000)),
            'short' => new AiToolResultString($workbench, 'complete short result')
        ]);
        $markdown = $message->toMarkdown();

        self::assertLessThanOrEqual(ToolCallMessage::MAX_MARKDOWN_LENGTH, mb_strlen($markdown));
        self::assertGreaterThan(14000, substr_count($markdown, 'x'));
        self::assertSame(1, substr_count($markdown, 'Preview truncated;'));
        self::assertStringContainsString('complete short result', $markdown);
        self::assertStringContainsString('<h2>2. Short()</h2>', MarkdownDataType::convertMarkdownToHtml($markdown));
    }

    /**
     * Oversized arguments and accompanying model text cannot consume later response targets.
     *
     * @return void
     */
    public function testLargeIntroAndArgumentsRemainBounded() : void
    {
        $message = new ToolCallMessage(str_repeat('intro ', 4000), [
            new AiToolCall('First', 'first', [str_repeat('argument ', 3000)]),
            new AiToolCall('Last', 'last', [])
        ]);
        $markdown = $message->toMarkdown();

        self::assertLessThanOrEqual(ToolCallMessage::MAX_MARKDOWN_LENGTH, mb_strlen($markdown));
        self::assertStringContainsString('[View result](#2-last)', $markdown);
        self::assertStringContainsString('<h2>2. Last()</h2>', MarkdownDataType::convertMarkdownToHtml($markdown));
    }
}
