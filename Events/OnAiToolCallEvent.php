<?php
namespace axenox\GenAI\Events;

use axenox\GenAI\Interfaces\AiToolResultInterface;
use axenox\GenAI\Interfaces\AiToolCallInterface;
use axenox\GenAI\Interfaces\AiToolInterface;
use exface\Core\Events\AbstractEvent;
use exface\Core\Interfaces\Tasks\TaskInterface;

/**
 * Reports the outcome of an AI tool execution, including failures.
 *
 * Fired once after OnBeforeAiToolCallEvent dispatch has been attempted, even if a before-listener or
 * the tool throws. The result and measured duration remain available on failure. getException()
 * returns the execution exception retained in the result (wrapped as AiToolCriticalError where
 * applicable); its previous exception preserves the original cause. isError() also recognizes failed
 * results returned without throwing, in which case getException() may be NULL.
 *
 * Unknown tools and invalid arguments are rejected before this lifecycle starts: neither the before-
 * nor the after-event is fired for them. Failures while resolving tools likewise do not start a scope.
 *
 * Listeners must not assume success. Cleanup listeners should run on both outcomes; success-only
 * observers should check isError(). Exceptions thrown by after-listeners are operational errors of
 * the handler, not execution exceptions, and do not replace the tool result. Standard event dispatch
 * still stops at the first throwing listener.
 * 
 * @event axenox.GenAI.OnAiToolCall
 */
class OnAiToolCallEvent extends AbstractEvent
{
    private AiToolInterface $tool;
    private AiToolCallInterface $call;
    private AiToolResultInterface $result;
    private ?float $durationMs;
    private ?\Throwable $exception;

    /**
     * Creates an outcome event for a retained invocation, optionally associated with its owning task.
     *
     * @param AiToolInterface $tool The configured instance selected for execution.
     * @param AiToolCallInterface $call Retained invocation identity.
     * @param AiToolResultInterface $result
     * @param TaskInterface|null $task Task owning this invocation.
     * @param float|null $durationMs
     * @param \Throwable|null $exception
     */
    public function __construct(AiToolInterface $tool, AiToolCallInterface $call, AiToolResultInterface $result, private ?TaskInterface $task = null, ?float $durationMs = null, ?\Throwable $exception = null)
    {
        $this->tool = $tool;
        $this->call = $call;
        $this->result = $result;
        $this->durationMs = $durationMs;
        $this->exception = $exception;
    }

    /**
     * Returns the same configured tool instance exposed by the before-event.
     *
     * @return AiToolInterface
     */
    public function getTool() : AiToolInterface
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
     * Returns the deliverable result, including diagnostics on failure.
     *
     * @return AiToolResultInterface
     */
    public function getResult(): AiToolResultInterface
    {
        return $this->result;
    }

    /**
     * Returns the measured execution duration in milliseconds.
     *
     * @return float|null
     */
    public function getDurationMs(): ?float
    {
        return $this->durationMs;
    }

    /**
     * Returns the caught execution exception, or NULL when execution did not throw.
     *
     * @return \Throwable|null
     */
    public function getException() : ?\Throwable
    {
        return $this->exception;
    }

    /**
     * Returns TRUE when execution threw or the returned result reports failure.
     *
     * @return bool
     */
    public function isError() : bool
    {
        return $this->exception !== null || $this->result->isFailed();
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
        return 'axenox.GenAI.OnAiToolCall';
    }
}