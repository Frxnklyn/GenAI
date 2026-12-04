<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Conversation;

use axenox\GenAI\Common\AiToolCall;
use axenox\GenAI\Common\Messages\ToolCallMessage;
use PHPUnit\Framework\TestCase;

/**
 * Verifies tool identity in the designer-facing call summary.
 */
class ToolCallMessageSummaryTest extends TestCase
{
    /**
     * The retained alias follows the advertised name and positional arguments.
     *
     * @return void
     */
    public function testSummaryIncludesToolAliasAlongsideCall() : void
    {
        $call = new AiToolCall(
            'ReadVendorFile',
            'read',
            ['axenox/example/README.md', 200, 1],
            null,
            null,
            'axenox.GenAI.FileReadTool'
        );
        $message = new ToolCallMessage('', [$call]);

        self::assertStringContainsString(
            '> 1. `ReadVendorFile(axenox/example/README.md, 200, 1)` - [axenox\.GenAI\.FileReadTool](#1-readvendorfile)',
            $message->toMarkdown()
        );
        self::assertStringContainsString("\n## 1. ReadVendorFile()\n", $message->toMarkdown());
    }

    /**
     * Calls without a recorded alias offer a link after the call summary.
     *
     * @return void
     */
    public function testSummaryOmitsAliasSuffixWhenUnavailable() : void
    {
        foreach ([null, ''] as $alias) {
            $call = new AiToolCall('Search', 'search', ['example'], null, null, $alias);
            $message = new ToolCallMessage('', [$call]);

            self::assertStringContainsString('> 1. `Search(example)` - [View result](#1-search)', $message->toMarkdown());
        }
    }
}
