<?php
namespace axenox\GenAI\Events;

use axenox\GenAI\Interfaces\AiToolInterface;
use axenox\GenAI\Interfaces\AiToolCallInterface;
use exface\Core\Events\AbstractEvent;
use exface\Core\Interfaces\Tasks\TaskInterface;

/**
 * Event fired immediately before an AI tool is invoked.
 *
 * Unknown tools and invalid arguments are rejected before this event. Once dispatch is attempted,
 * OnAiToolCallEvent reports the outcome even if a before-listener or the tool throws. Use that
 * after-event for cleanup on both success and failure.
 *
 * The tool describes the configured capability; the call identifies one invocation and its arguments.
 * The task identifies the owning execution. AiChatFacade uses getTask() to select its current prompt
 * and getCall() to correlate batch entries, including repeated calls to the same tool.
 * 
 * @event axenox.GenAI.OnBeforeAiToolCall
 */
class OnBeforeAiToolCallEvent extends AbstractEvent
{
    /**
     * The promoted call and task parameters are stored as properties automatically by PHP and
     * exposed through getCall() and getTask(); they need no assignments in the constructor body.
     *
     * @param AiToolInterface $tool
     * @param AiToolCallInterface $call Retained invocation identity and original arguments.
     * @param TaskInterface|null $task Task owning this invocation.
     */
    public function __construct(
        private AiToolInterface $tool, 
        private AiToolCallInterface $call, 
        private ?TaskInterface $task = null)
    {}

    /**
     * @return AiToolInterface
     */
    public function getTool(): AiToolInterface
    {
        return $this->tool;
    }

    /**
     * @return AiToolCallInterface
     */
    public function getCall() : AiToolCallInterface
    {
        return $this->call;
    }

    /**
     * @return TaskInterface|null
     */
    public function getTask() : ?TaskInterface
    {
        return $this->task;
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