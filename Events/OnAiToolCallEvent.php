<?php
namespace axenox\GenAI\Events;

use axenox\GenAI\Interfaces\AiToolResultInterface;
use exface\Core\Events\AbstractEvent;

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
 */
class OnAiToolCallEvent extends AbstractEvent
{
    private AiToolResultInterface $result;
    private ?float $durationMs;
    private ?\Throwable $exception;

    /**
     * Creates an outcome event while preserving the existing result/duration constructor arguments.
     *
     * @param AiToolResultInterface $result
     * @param float|null $durationMs
     * @param \Throwable|null $exception
     */
    public function __construct(AiToolResultInterface $result, ?float $durationMs = null, ?\Throwable $exception = null)
    {
        $this->result = $result;
        $this->durationMs = $durationMs;
        $this->exception = $exception;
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
        return $this->result->getWorkbench();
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