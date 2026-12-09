<?php
namespace axenox\GenAI\Common\MarkdownPrinters;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\Facades\DocsFacade;
use exface\Core\Interfaces\Facades\MarkdownInstancePrinterInterface;
use exface\Core\Behaviors\TimeStampingBehavior;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;

/**
 * Shared building blocks for Markdown descriptions of persisted AI components like agents and skills.
 * 
 * Configurations are always printed with sensitive properties (tokens, passwords, etc.) redacted.
 */
abstract class AbstractAiComponentMarkdownPrinter implements MarkdownInstancePrinterInterface
{
    private int $headingLevel;

    /**
     * @param int $headingLevel
     */
    public function __construct(int $headingLevel = 1)
    {
        $this->headingLevel = $headingLevel;
    }

    /**
     * Returns a Markdown heading relative to the heading level of this printer (0 = top level).
     * 
     * @param string $text
     * @param int $relativeLevel
     * @return string
     */
    protected function buildHeading(string $text, int $relativeLevel = 0) : string
    {
        return MarkdownDataType::buildMarkdownHeader($text, min(6, $this->headingLevel + $relativeLevel));
    }

    /**
     * Returns a sub-section (one level below the main heading) with consistent spacing.
     * 
     * @param string $title
     * @param string $content
     * @return string
     */
    protected function buildSection(string $title, string $content) : string
    {
        return $this->buildHeading($title, 1) . "\n\n" . trim($content, "\r\n") . "\n\n";
    }

    /**
     * Returns a list item linking the prototype class to its UXON documentation.
     * 
     * @param string|null $class
     * @return string
     */
    protected function buildPrototypeLine(?string $class) : string
    {
        if ($class === null || $class === '') {
            return '- Prototype: unknown';
        }
        if (class_exists($class)) {
            // Classes resolved from file paths may have lowercase namespaces - use the declared name
            $class = (new \ReflectionClass($class))->getName();
        }
        $class = '\\' . ltrim($class, '\\');
        return '- Prototype: [' . $class . '](' . DocsFacade::buildUrlToDocsForUxonPrototype($class) . ')';
    }

    /**
     * Returns a table of named configuration entries (e.g. `tools`, `concepts`, `skills`) of a UXON model.
     * 
     * @param UxonObject|null $items
     * @param string $emptyText
     * @param callable|null $extraColumns function(string $name, UxonObject $item) : array<string,string>
     * @return string
     */
    protected function buildNamedItemsTable(?UxonObject $items, string $emptyText, ?callable $extraColumns = null) : string
    {
        if ($items === null || $items->isEmpty()) {
            return $emptyText;
        }
        $rows = [];
        foreach ($items as $name => $item) {
            $row = [
                'Name' => $name,
                'Prototype' => $item instanceof UxonObject ? (string) ($item->getProperty('alias') ?? $item->getProperty('class') ?? '') : '',
            ];
            if ($extraColumns !== null && $item instanceof UxonObject) {
                $row = array_merge($row, $extraColumns((string) $name, $item));
            }
            $rows[] = $row;
        }
        return $this->buildTable($rows);
    }

    /**
     * Builds a Markdown table keeping aliases, UIDs and paths copyable (no Markdown escaping except pipes).
     * 
     * @param array<int,array<string,mixed>> $rows
     * @return string
     */
    protected function buildTable(array $rows) : string
    {
        if ($rows === []) {
            return '';
        }
        $headings = array_keys($rows[0]);
        $md = '| ' . implode(' | ', $headings) . ' |' . PHP_EOL;
        $md .= '|' . str_repeat(' --- |', count($headings)) . PHP_EOL;
        foreach ($rows as $row) {
            $cells = [];
            foreach ($headings as $heading) {
                $cells[] = $this->toTableCell($row[$heading] ?? '');
            }
            $md .= '| ' . implode(' | ', $cells) . ' |' . PHP_EOL;
        }
        return $md;
    }

    /**
     * Returns the instructions in a code block, so their headings do not mix with the printed document.
     * 
     * @param string|null $instructions
     * @return string
     */
    protected function buildInstructions(?string $instructions) : string
    {
        if ($instructions === null || trim($instructions) === '') {
            return 'No instructions.';
        }
        return MarkdownDataType::escapeCodeBlock($instructions, 'markdown');
    }

    /**
     * Returns the redacted UXON configuration as a JSON code block.
     * 
     * @param UxonObject $uxon
     * @return string
     */
    protected function buildUxonConfig(UxonObject $uxon) : string
    {
        if ($uxon->isEmpty()) {
            return 'No configuration.';
        }

        return MarkdownDataType::escapeCodeBlock(
            UxonObject::fromArray($this->redactSensitiveProperties($uxon->toArray()))->toJson(true),
            'json'
        );
    }

    /**
     * Redacts sensitive property values recursively without changing the source configuration.
     *
     * @param array $properties
     * @return array
     */
    private function redactSensitiveProperties(array $properties) : array
    {
        foreach ($properties as $name => $value) {
            if (is_string($name) && preg_match('/token|secret|password|pwd|api_key|apikey|api-key/i', $name)) {
                $properties[$name] = '***';
            } elseif (is_array($value)) {
                $properties[$name] = $this->redactSensitiveProperties($value);
            }
        }
        return $properties;
    }

    /**
     * Builds a component URL for the route currently registered by DocsFacade.
     *
     * @param string $component
     * @param string $selector
     * @return string
     */
    protected function buildComponentDocsUrl(string $component, string $selector) : string
    {
        return 'api/docs/exface/Core/Docs/Metamodel/Model_components.md?component=' . urlencode($component)
            . '&selector=' . urlencode($selector);
    }

    /**
     * Prints the read-snapshot tokens required to update this component without overwriting a newer draft.
     *
     * @param DataSheetInterface $sheet The same read snapshot used for the component's printed values
     * @return string
     */
    protected function buildUpdateCheck(DataSheetInterface $sheet) : string
    {
        $checks = [];
        foreach ($sheet->getMetaObject()->getBehaviors()->getByPrototypeClass(TimeStampingBehavior::class) as $behavior) {
            if ($behavior->getCheckForConflictsOnUpdate() && $behavior->hasUpdatedOnAttribute()) {
                $alias = $behavior->getUpdatedOnAttribute()->getAliasWithRelationPath();
                if ($sheet->getColumn($alias) === null || $sheet->countRows() !== 1) {
                    throw new \exface\Core\Exceptions\RuntimeException('Missing update snapshot for ' . $sheet->getMetaObject()->getAliasWithNamespace() . '.');
                }
                $checks[] = ['attribute' => $alias, 'value' => (string) $sheet->getCellValue($alias, 0)];
            }
        }
        return '- Update check (`_expected_update`): `' . json_encode($checks, JSON_THROW_ON_ERROR) . '`' . "\n";
    }

    /**
     * Makes a value safe for a single Markdown table cell.
     * 
     * @param mixed $value
     * @return string
     */
    protected function toTableCell($value) : string
    {
        if (is_bool($value)) {
            $value = $value ? 'yes' : 'no';
        }
        return str_replace('|', '\|', trim(preg_replace('/\s+/', ' ', (string) ($value ?? ''))));
    }
}
