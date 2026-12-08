<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Mcp;

use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Common\Mcp\AiToolMcpAdapter;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Verifies MCP error text identifies server-side logs without exposing nested diagnostics.
 */
class McpErrorLogIdTest extends TestCase
{
    /**
     * Uses the same exception ID as the logger, not an ID from its nested cause.
     */
    public function testFailureIncludesMatchingLogIdWithoutNestedDetails() : void
    {
        $cause = new \RuntimeException('Private connector details');
        $error = new RuntimeException('The HTTP connector could not complete the request.', null, $cause);
        $error->setLogLevel(LoggerInterface::ERROR);
        $result = new AiToolResultString(new Workbench(), '', null, [], [$error]);

        $converted = AiToolMcpAdapter::convertResult($result, [$error->getId()]);

        $this->assertTrue($converted->isError);
        $this->assertStringContainsString('The HTTP connector could not complete the request.', $converted->content[0]->text);
        $this->assertStringContainsString('Log ID: ' . $error->getId(), $converted->content[0]->text);
        $this->assertStringNotContainsString('LOG-', $converted->content[0]->text);
        $this->assertStringNotContainsString('Private connector details', $converted->content[0]->text);
        $this->assertStringNotContainsString('LOG-', $result->getValueWithMetadata());
    }

    /**
     * Leaves successful tool responses unchanged.
     */
    public function testSuccessfulResultDoesNotGainLogReference() : void
    {
        $result = new AiToolResultString(new Workbench(), 'Tool output');

        $converted = AiToolMcpAdapter::convertResult($result);

        $this->assertFalse($converted->isError);
        $this->assertSame('Tool output', $converted->content[0]->text);
    }

    /**
     * Does not invent a log ID for corrective rejections without exceptions.
     */
    public function testRejectedResultWithoutExceptionDoesNotGainLogReference() : void
    {
        $result = AiToolMcpAdapter::createRejectedResult(new Workbench(), 'Check the input schema.');

        $converted = AiToolMcpAdapter::convertResult($result);

        $this->assertTrue($converted->isError);
        $this->assertStringNotContainsString('LOG-', $converted->content[0]->text);
    }
}
