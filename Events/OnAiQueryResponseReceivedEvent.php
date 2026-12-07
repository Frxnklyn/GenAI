<?php
namespace axenox\GenAI\Events;

use axenox\GenAI\Interfaces\AiPromptInterface;
use axenox\GenAI\Interfaces\AiQueryInterface;
use exface\Core\Events\AbstractEvent;

/**
 * Announces a received query response before persistence or tool execution, including answers without tools.
 *
 * Dispatch does not force message parsing; listeners parse the response lazily through the query.
 */
class OnAiQueryResponseReceivedEvent extends AbstractEvent
{
    /**
     * @param AiPromptInterface $prompt
     * @param AiQueryInterface $query The returned query carrying the response.
     */
    public function __construct(private AiPromptInterface $prompt, private AiQueryInterface $query)
    {
    }

    /**
     * @return AiPromptInterface
     */
    public function getPrompt() : AiPromptInterface
    {
        return $this->prompt;
    }

    /**
     * @return AiQueryInterface
     */
    public function getQuery() : AiQueryInterface
    {
        return $this->query;
    }

    /**
     * {@inheritDoc}
     * @see AbstractEvent::getWorkbench()
     */
    public function getWorkbench()
    {
        return $this->prompt->getWorkbench();
    }

    /**
     * {@inheritDoc}
     * @see AbstractEvent::getEventName()
     */
    public static function getEventName() : string
    {
        return 'axenox.GenAI.OnAiQueryResponseReceived';
    }
}
