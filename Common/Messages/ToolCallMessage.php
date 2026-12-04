<?php
namespace axenox\GenAI\Common\Messages;

use axenox\GenAI\DataTypes\AiMessageTypeDataType;
use axenox\GenAI\Interfaces\AiToolCallInterface;
use axenox\GenAI\Interfaces\AiToolCallMessageInterface;
use axenox\GenAI\Interfaces\AiToolResultInterface;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\DataTypes\StringDataType;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Node\Inline\AbstractStringContainer;
use League\CommonMark\Parser\MarkdownParser;

/**
 * Tool calls requested by the LLM together with their results - an output message
 * 
 * The calls are created by the response adapter. The results are added by the conversation
 * via `withToolResults()` after the agent ran the tools.
 * 
 * @author Andrej Kabachnik
 */
class ToolCallMessage extends OutputMessage implements AiToolCallMessageInterface
{
    const MAX_MARKDOWN_LENGTH = 16000;

    private array $calls;
    private array $results = [];

    /**
     * @param string $text What the LLM said together with the tool request (may be empty)
     * @param AiToolCallInterface[] $calls In the order requested by the LLM
     * @param array<string,AiToolResultInterface> $results Indexed by call ID
     * @param array<string,array<array-key,mixed>> $adapterData
     * @param string $type AiMessageTypeDataType value for subclasses with other tool call types
     * @throws \InvalidArgumentException
     */
    public function __construct(string $text, array $calls, array $results = [], array $adapterData = [], string $type = AiMessageTypeDataType::TOOL)
    {
        parent::__construct($text, [], $adapterData, $type);
        foreach ($calls as $call) {
            if (! $call instanceof AiToolCallInterface) {
                throw new \InvalidArgumentException('Tool call messages accept instances of AiToolCallInterface only.');
            }
        }
        $this->calls = array_values($calls);
        $this->results = $this->validateResults($results);
    }

    /**
     * {@inheritDoc}
     * @see AiToolCallMessageInterface::getCalls()
     */
    public function getCalls() : array
    {
        return $this->calls;
    }

    /**
     * {@inheritDoc}
     * @see AiToolCallMessageInterface::getToolResults()
     */
    public function getToolResults() : array
    {
        return $this->results;
    }

    /**
     * {@inheritDoc}
     * @see AiToolCallMessageInterface::isComplete()
     */
    public function isComplete() : bool
    {
        return $this->calls !== [] && ToolCallDiagnostics::getCallsWithoutResults($this) === [];
    }

    /**
     * Returns a copy with additional results for calls of this message
     * 
     * @internal
     * @param array<string,AiToolResultInterface> $results Indexed by call ID
     * @throws \InvalidArgumentException If a result does not belong to a call of this message
     * @return static
     */
    public function withToolResults(array $results) : static
    {
        $clone = clone $this;
        $clone->results = array_replace($this->results, $this->validateResults($results));
        return $clone;
    }

    /**
     * Makes sure, every result belongs to a call of this message
     * 
     * @param array<string,AiToolResultInterface> $results
     * @throws \InvalidArgumentException
     * @return array<string,AiToolResultInterface>
     */
    private function validateResults(array $results) : array
    {
        $ids = [];
        foreach ($this->calls as $call) {
            $ids[$call->getCallId()] = true;
        }
        $validated = [];
        foreach ($results as $id => $result) {
            if (! $result instanceof AiToolResultInterface || ! isset($ids[(string) $id])) {
                throw new \InvalidArgumentException('Tool results must reference a call of the same message.');
            }
            $validated[(string) $id] = $result;
        }
        return $validated;
    }

    /**
     * Renders a bounded designer preview with a call summary and typed results
     * 
     * {@inheritDoc}
     * @see OutputMessage::toMarkdown()
     */
    public function toMarkdown() : string
    {
        $missing = ToolCallDiagnostics::getCallsWithoutResults($this);
        $text = $this->calls === [] ? "No tool calls were recorded.\n\n" : '';
        if ($missing !== []) {
            $labels = [];
            foreach ($missing as $position => $call) {
                $labels[] = '#' . $position . ' ' . MarkdownDataType::escapeCodeInline($call->getToolName() . '()');
            }
            $text .= 'Result missing for ' . implode(', ', $labels) . ".\n\n";
            $text .= "Open **Individual tool calls** to check the recorded execution state. A missing result does not mean the tool failed.\n\n";
        }
        $intro = $this->getText();
        $summary = '';
        $summaryLinks = [];
        $summary .= '> **' . count($this->calls) . "** tool calls:\n";
        foreach ($this->calls as $index => $call) {
            $alias = $call->getToolAlias();
            $label = $alias !== null && $alias !== '' ? MarkdownDataType::escapeString($alias) : 'View result';
            $heading = ($index + 1) . '. ' . $call->getToolName() . '()';
            // Match Markian's automatically generated heading IDs.
            $anchor = $this->buildHeadingAnchor($heading);
            $row = '> ' . ($index + 1) . '. '
                . MarkdownDataType::escapeCodeInline(ToolCallDiagnostics::summarizeCall($call))
                . ' - [' . $label . '](#';
            $summaryLinks[] = [strlen($summary . $row), strlen($anchor)];
            $summary .= $row . $anchor . ')'
                . (isset($missing[$index + 1]) ? ' - **Result not recorded**' : '') . "\n";
        }
        $summary .= "\n";
        $headings = [];
        $dividers = [];
        $previews = [$intro];
        foreach ($this->calls as $index => $call) {
            $headings[] = '## ' . ($index + 1) . '. ' . MarkdownDataType::escapeString($call->getToolName()) . "()\n\n";
            $previews[] = StringDataType::indent((string) $call, '    ');
            if (isset($this->results[$call->getCallId()])) {
                $result = $this->results[$call->getCallId()];
                $dividers[] = MarkdownDataType::makeHorizontalLine();
                $previews[] = MarkdownDataType::convertFrontMatterToMarkdown($result->getValueAsMarkdown(true));
            } else {
                $dividers[] = '';
                $previews[] = "**Result not recorded.**";
            }
        }
        $budget = self::MAX_MARKDOWN_LENGTH - mb_strlen($text . $summary . implode('', $headings) . implode('', $dividers))
            // Reserve six characters per link for duplicate-heading suffixes.
            - 10 * count($headings) - ($intro !== '' ? 2 : 0);
        if ($budget < 0) {
            return 'Tool-call overview exceeds the preview limit. Open **Individual tool calls** to inspect all calls and full results.';
        }

        // Share space fairly, redistributing unused space from short responses.
        $lengths = array_map('mb_strlen', $previews);
        $low = 0;
        $high = $budget;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            $required = array_sum(array_map(static fn(int $length) : int => min($length, $middle), $lengths));
            if ($required <= $budget) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }
        if ($intro !== '') {
            $text .= $this->truncatePreview($intro, $low) . "\n\n";
        }
        $summaryOffset = strlen($text);
        $text .= $summary;
        $callLines = [];
        foreach ($headings as $index => $heading) {
            $callLines[substr_count($text, "\n") + 1] = $index;
            $text .= $heading . $this->truncatePreview($previews[2 * $index + 1], $low) . "\n\n"
                . $dividers[$index] . $this->truncatePreview($previews[2 * $index + 2], $low);
            if ($index < count($headings) - 1) {
                $text .= "\n\n";
            }
        }
        $used = [];
        $anchors = [];
        $walker = $this->createPreviewParser()->parse($text)->walker();
        while ($event = $walker->next()) {
            $node = $event->getNode();
            if (! $event->isEntering() || ! $node instanceof Heading) {
                continue;
            }
            $label = '';
            $children = $node->walker();
            while ($child = $children->next()) {
                if ($child->isEntering() && $child->getNode() instanceof AbstractStringContainer) {
                    $label .= $child->getNode()->getLiteral();
                }
            }
            $base = $this->buildHeadingAnchor($label);
            $anchor = $base;
            $suffix = 0;
            while (isset($used[$anchor])) {
                $anchor = $base . '-' . (++$suffix);
            }
            $used[$anchor] = true;
            if (isset($callLines[$node->getStartLine()])) {
                $anchors[$callLines[$node->getStartLine()]] = $anchor;
            }
        }
        $linkedSummary = $summary;
        foreach (array_reverse($summaryLinks, true) as $index => [$offset, $length]) {
            $linkedSummary = substr_replace($linkedSummary, $anchors[$index], $offset, $length);
        }
        return substr_replace($text, $linkedSummary, $summaryOffset, strlen($summary));
    }

    /**
     * Parses preview structure using the CommonMark/GFM syntax also used by Markian.
     *
     * @return MarkdownParser
     */
    private function createPreviewParser() : MarkdownParser
    {
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new GithubFlavoredMarkdownExtension());
        return new MarkdownParser($environment);
    }

    /**
     * Builds the base heading slug used by Markian before duplicate suffixes.
     *
     * @param string $label
     * @return string
     */
    private function buildHeadingAnchor(string $label) : string
    {
        return preg_replace('/\s/u', '-', preg_replace('/[^\p{L}\p{N}\s_-]/u', '', mb_strtolower($label)));
    }

    /**
     * Bounds one preview and closes a truncated code fence before the next section.
     *
     * @param string $text
     * @param int $limit
     * @return string
     */
    private function truncatePreview(string $text, int $limit) : string
    {
        $fence = $this->getOpenPreviewFence($text);
        $closing = $fence !== '' ? "\n" . $fence : '';
        if (mb_strlen($text . $closing) <= $limit) {
            return $text . $closing;
        }
        if (str_contains($text, '<')) {
            $walker = $this->createPreviewParser()->parse($text)->walker();
            while ($event = $walker->next()) {
                if ($event->getNode() instanceof HtmlBlock || $event->getNode() instanceof HtmlInline) {
                    // A cut HTML tag or block can swallow every subsequent call heading.
                    $text = MarkdownDataType::escapeCodeBlock($text, 'html');
                    break;
                }
            }
        }
        $notice = "\n\nPreview truncated; full results are available in the message data.";
        if ($limit <= mb_strlen($notice)) {
            return mb_substr($notice, 0, $limit);
        }
        $text = mb_substr($text, 0, $limit - mb_strlen($notice));
        do {
            $fence = $this->getOpenPreviewFence($text);
            $rendered = $text . ($fence !== '' ? "\n" . $fence : '') . $notice;
            $excess = mb_strlen($rendered) - $limit;
            if ($excess > 0) {
                $text = mb_substr($text, 0, max(0, mb_strlen($text) - $excess));
            }
        } while ($excess > 0);
        return $rendered;
    }

    /**
     * Finds a code fence which must be closed before another call section starts.
     *
     * @param string $text
     * @return string
     */
    private function getOpenPreviewFence(string $text) : string
    {
        $fence = '';
        preg_match_all('/^ {0,3}(`{3,}|~{3,})([^\r\n]*)\r?$/m', $text, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if ($fence === '') {
                $fence = $match[1];
            } elseif ($match[1][0] === $fence[0] && strlen($match[1]) >= strlen($fence) && trim($match[2]) === '') {
                $fence = '';
            }
        }
        return $fence;
    }
}