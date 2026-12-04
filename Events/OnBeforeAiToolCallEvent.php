<?php
namespace axenox\GenAI\Events;

use axenox\GenAI\Interfaces\AiToolInterface;
use exface\Core\Events\AbstractEvent;

/**
 * Event fired immediately before an AI tool is invoked.
 *
 * Unknown tools and invalid arguments are rejected before this event. Once dispatch is attempted,
 * OnAiToolCallEvent reports the outcome even if a before-listener or the tool throws. Use that
 * after-event for cleanup on both success and failure.
 */
class OnBeforeAiToolCallEvent extends AbstractEvent
{
    private AiToolInterface $tool;
    /**
     * @param AiToolInterface $tool
     */
    public function __construct(AiToolInterface $tool)
    {
        $this->tool = $tool;
    }

    /**
     * @return AiToolInterface
     */
    public function getTool(): AiToolInterface
    {
        return $this->tool;
    }

    /**
     * {@inheritDoc}
     * @see AbstractEvent::getWorkbench()
     */
    public function getWorkbench()
    {
        return $this->tool->getWorkbench();
    }

    /**
     * {@inheritDoc}
     * @see AbstractEvent::getEventName()
     */
    public static function getEventName(): string
    {
        return 'axenox.GenAI.OnBeforeAiToolCall';
    }
}