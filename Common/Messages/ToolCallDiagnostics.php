<?php
namespace axenox\GenAI\Common\Messages;

use axenox\GenAI\Interfaces\AiToolCallInterface;
use axenox\GenAI\Interfaces\AiToolCallMessageInterface;
use exface\Core\DataTypes\StringDataType;

final class ToolCallDiagnostics
{
    /**
     * @return array<int,AiToolCallInterface> Missing calls keyed by their one-based batch position
     */
    public static function getCallsWithoutResults(AiToolCallMessageInterface $message) : array
    {
        $missing = [];
        $results = $message->getToolResults();
        foreach (array_values($message->getCalls()) as $index => $call) {
            if (! isset($results[$call->getCallId()])) {
                $missing[$index + 1] = $call;
            }
        }
        return $missing;
    }

    public static function summarizeCall(AiToolCallInterface $call) : string
    {
        return StringDataType::truncate(preg_replace('/\s+/', ' ', (string) $call), 120, false, true, true, true);
    }
}
