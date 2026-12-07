<?php
namespace axenox\GenAI\Exceptions;

use exface\Core\Exceptions\RuntimeException;

/**
 * Stops a cooperatively executing request rather than allowing the next tool or model round.
 */
class AiRequestCancelledError extends RuntimeException
{
}
