<?php
namespace axenox\GenAI\Facades\AiChatFacade;

use axenox\GenAI\Interfaces\AiToolCallInterface;
use axenox\GenAI\Interfaces\AiToolInterface;

/**
 * Observes tool-call activity forwarded by the facade and builds snapshots of the current batch for the UI.
 *
 * Argument previews are bounded and redacted; execution itself is not controlled by this observer.
 */
class ToolCallObserver
{
    private array $expected = [];
    private array $calls = [];
    private int $completed = 0;
    private string $phase = 'thinking';
    private float $started;

    /**
     * Starts the elapsed-time clock for this prompt.
     */
    public function __construct()
    {
        $this->started = hrtime(true) / 1e9;
    }

    /**
     * Resets batch state without clearing the previously displayed temporary message.
     *
     * @param AiToolCallInterface[] $calls
     * @return void
     */
    public function startBatch(array $calls) : void
    {
        $this->expected = [];
        foreach ($calls as $call) {
            $this->expected[$call->getCallId()] = true;
        }
        $this->calls = [];
    }

    /**
     * @param AiToolCallInterface $call
     * @param AiToolInterface $tool
     * @return bool Whether this call belongs to the active batch.
     */
    public function startCall(AiToolCallInterface $call, AiToolInterface $tool) : bool
    {
        if (! isset($this->expected[$call->getCallId()])) {
            return false;
        }
        $sensitive = [];
        foreach ($tool->getArguments() as $index => $argument) {
            if ($argument->getDataType()->isSensitiveData()) {
                $sensitive[$argument->getName()] = true;
                $sensitive[$index] = true;
            }
        }
        $arguments = self::redactArguments($call->getArguments(), $sensitive);
        $preview = implode(', ', array_map(
            static fn($value) : string => is_string($value) ? $value : json_encode(
                $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
            ),
            array_values($arguments)
        ));
        if (mb_strlen($preview) > 160) {
            $preview = mb_substr($preview, 0, 157) . '...';
        }
        $this->calls[$call->getCallId()] = [
            'name' => $call->getToolName(),
            'argumentsPreview' => $preview,
            'state' => 'running'
        ];
        $this->phase = 'tools';
        return true;
    }

    /**
     * @param AiToolCallInterface $call
     * @param bool $failed
     * @return bool Whether this execution was displayed.
     */
    public function finishCall(AiToolCallInterface $call, bool $failed) : bool
    {
        $id = $call->getCallId();
        if (! isset($this->calls[$id]) || $this->calls[$id]['state'] !== 'running') {
            return false;
        }
        $this->calls[$id]['state'] = $failed ? 'failed' : 'completed';
        $this->completed++;
        return true;
    }

    /**
     * Retains the last batch while the provider is thinking.
     *
     * @return void
     */
    public function startThinking() : void
    {
        $this->phase = 'thinking';
    }

    /**
     * @return array{phase: string, completedToolCalls: int, elapsedSeconds: int}
     */
    public function buildStatus() : array
    {
        return [
            'phase' => $this->phase,
            'completedToolCalls' => $this->completed,
            'elapsedSeconds' => (int) (hrtime(true) / 1e9 - $this->started)
        ];
    }

    /**
     * @return array{kind: string, calls: array}
     */
    public function buildTemporaryMessage() : array
    {
        return ['kind' => 'tool_batch', 'calls' => array_values($this->calls)];
    }

    /**
     * Masks sensitive typed parameters and common credential keys before truncating any preview.
     *
     * @param array $arguments
     * @param array<array-key, bool> $sensitive
     * @return array
     */
    private static function redactArguments(array $arguments, array $sensitive = []) : array
    {
        $redacted = [];
        foreach ($arguments as $key => $value) {
            if (isset($sensitive[$key]) || (is_string($key) && preg_match(
                '/password|passwd|secret|token|authorization|cookie|api[_-]?key|credential/i', $key
            ))) {
                $redacted[$key] = '[redacted]';
            } elseif (is_array($value) || $value instanceof \stdClass) {
                $redacted[$key] = self::redactArguments((array) $value);
            } else {
                $redacted[$key] = $value;
            }
        }
        return $redacted;
    }
}
