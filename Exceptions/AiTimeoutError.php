<?php
namespace axenox\GenAI\Exceptions;

use exface\Core\Exceptions\RuntimeException;

/**
 * Signals an exhausted thinking-time budget so a prompt can be continued in the same conversation.
 */
class AiTimeoutError extends RuntimeException
{
}
