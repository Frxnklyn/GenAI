<?php

namespace axenox\GenAI\Tests\PHPUnit\Unit\Agents;

use axenox\GenAI\AI\Agents\GenericAssistant;
use axenox\GenAI\Common\Selectors\AiAgentSelector;
use axenox\GenAI\Interfaces\AiPromptInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\UnexpectedValueException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verifies that agent execution limits take effect before prompt preparation.
 */
class GenericAssistantThinkingTimeTest extends TestCase
{
    /**
     * The hard limit includes time to persist and deliver a graceful timeout.
     */
    #[DataProvider('thinkingTimeConfigurations')]
    public function testAppliesLimitBeforeInitializing(array $configuration, int $expected) : void
    {
        $previousLimit = (int) ini_get('max_execution_time');
        try {
            set_time_limit(120);
            $agent = $this->getMockBuilder(GenericAssistant::class)
                ->setConstructorArgs([
                    new AiAgentSelector(new Workbench(), 'test.App.Assistant'),
                    new UxonObject($configuration)
                ])
                ->onlyMethods(['init'])
                ->getMock();
            $stop = new \RuntimeException('Stop before conversation persistence.');
            $agent->expects(self::once())->method('init')->willReturnCallback(
                static function () use ($expected, $stop) : void {
                    self::assertSame($expected + 30, (int) ini_get('max_execution_time'));
                    throw $stop;
                }
            );
            $this->expectExceptionObject($stop);
            $agent->handle($this->createStub(AiPromptInterface::class));
        } finally {
            set_time_limit($previousLimit);
        }
    }

    /**
     * Covers the default and an agent-specific override.
     */
    public static function thinkingTimeConfigurations() : array
    {
        return [
            'default ten minutes' => [[], 600],
            'configured limit' => [['max_thinking_time_seconds' => 900], 900]
        ];
    }

    /**
     * Rejects values that would disable the timer or fail when handling a prompt.
     */
    #[DataProvider('invalidThinkingTimes')]
    public function testRejectsNonPositiveLimit(int $seconds) : void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('max_thinking_time_seconds must be a positive integer.');
        new GenericAssistant(
            new AiAgentSelector(new Workbench(), 'test.App.Assistant'),
            new UxonObject(['max_thinking_time_seconds' => $seconds])
        );
    }

    /**
     * Supplies invalid execution limits.
     */
    public static function invalidThinkingTimes() : array
    {
        return ['zero' => [0], 'negative' => [-1]];
    }
}
