<?php
namespace axenox\GenAI\Exceptions;

use axenox\GenAI\Common\Messages\ToolCallDiagnostics;
use axenox\GenAI\Interfaces\AiToolCallMessageInterface;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\RuntimeException;

/**
 * An incomplete historical batch was left out of the model context.
 */
class AiIncompleteToolBatchWarning extends RuntimeException
{
    private string $sourceMessageUid;
    private array $calls = [];

    public function __construct(AiToolCallMessageInterface $message)
    {
        $this->sourceMessageUid = $message->getUid();
        $names = [];
        $details = [];
        foreach (ToolCallDiagnostics::getCallsWithoutResults($message) as $position => $call) {
            $this->calls[] = ['index' => $position, 'call_id' => $call->getCallId()];
            $names[] = MarkdownDataType::escapeCodeInline($call->getToolName());
            $arguments = $call->getRawArguments() ?? json_encode(
                $call->getOriginalArguments(),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );
            $signature = $call->getToolName() . '(' . ($arguments === false ? '[arguments could not be displayed]' : $arguments) . ')';
            $details[] = "Call #{$position}:\n\n" . StringDataType::indent($signature, '    ');
        }
        $total = count($message->getCalls());
        $text = $details === []
            ? 'An empty tool-call batch was omitted from the model context.'
            : implode(', ', array_unique($names)) . ': ' . (count($details) === 1 ? 'result not recorded' : 'results not recorded')
                . '. The entire batch (' . $total . ($total === 1 ? ' call' : ' calls') . ') was omitted from the model context.';
        if ($details !== []) {
            $text .= "\n\n" . implode("\n\n", $details);
            if ($this->sourceMessageUid !== '') {
                $text .= "\n\nSource tool message: " . MarkdownDataType::escapeCodeInline($this->sourceMessageUid) . '.';
            }
            $text .= "\n\nA missing result does not mean the tool failed. Check the execution record and logs before retrying.";
        }
        parent::__construct($text);
    }

    /**
     * @return array{source_message_uid: string, calls: list<array{index: int, call_id: string}>}
     */
    public function getBatchData() : array
    {
        return [
            'source_message_uid' => $this->sourceMessageUid,
            'calls' => $this->calls
        ];
    }
}
