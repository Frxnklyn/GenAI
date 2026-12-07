<?php
namespace axenox\GenAI\Events;

use axenox\GenAI\Interfaces\AiConnectorInterface;
use exface\Core\Events\AbstractEvent;

/**
 * Announces a provider wait and lets a UI request cooperative heartbeat opportunities.
 *
 * Without a heartbeat listener, the connector retains its ordinary synchronous transport.
 */
class OnAiRequestWaitEvent extends AbstractEvent
{
    private ?\Closure $heartbeat = null;

    /**
     * @param AiConnectorInterface $connector
     */
    public function __construct(private AiConnectorInterface $connector)
    {
    }

    /**
     * @param callable(): void $callback
     * @return void
     */
    public function setHeartbeatCallback(callable $callback) : void
    {
        $this->heartbeat = \Closure::fromCallable($callback);
    }

    /**
     * @return \Closure|null
     */
    public function getHeartbeatCallback() : ?\Closure
    {
        return $this->heartbeat;
    }

    /**
     * {@inheritDoc}
     * @see AbstractEvent::getWorkbench()
     */
    public function getWorkbench()
    {
        return $this->connector->getWorkbench();
    }

    /**
     * {@inheritDoc}
     * @see AbstractEvent::getEventName()
     */
    public static function getEventName() : string
    {
        return 'axenox.GenAI.OnAiRequestWait';
    }
}
