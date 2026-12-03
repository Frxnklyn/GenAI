<?php
namespace axenox\GenAI\AI\Tools;

use axenox\GenAI\Common\AbstractAiTool;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Exceptions\AiToolRuntimeWarning;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use axenox\GenAI\Interfaces\AiToolResultInterface;
use exface\Core\CommonLogic\Actions\ServiceParameter;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\JsonSchemaDataType;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\DataTypes\RegularExpressionDataType;
use exface\Core\Exceptions\DataSheets\DataSheetReadError;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\Facades\DocsFacade\MarkdownPrinters\ObjectMarkdownPrinter;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * This AI tool allows an LLM to read data from any metaobject accessible to the current user using DataSheets.
 * 
 * The tool supports columns, filters (with nested condition groups), sorters, aggregators,
 * pagination via limit/offset. Results use a Markdown table by default; configure
 * `output_mode` to select Markdown or JSON instead.
 * Runtime rules require verified attribute aliases for columns and filters. Allowed
 * filter comparators are listed in the argument schema.
 * Use `allowed_objects` to restrict the main query object to fully qualified aliases
 * or delimited regular expressions. Without this restriction, any object accessible
 * to the current user can be read.
 * 
 * ## Example tool
 * 
 * ```json
 *  {
 *      "instructions": "You help users analyze business data",
 *      "tools": {
 *          "read_data": {
 *              "alias": "axenox.GenAI.DataSheetReadTool",
 *              "description": "Read data from a business object"
 *          }
 *      }
 *  }
 * 
 * ```
 * 
 * ### Example tool call
 * 
 * Pass the following arguments to `read_data` as a JSON object, not a JSON-encoded
 * string. All DataSheet properties shown below are required by the tool schema;
 * use `null` for unused nullable query options and `0` for the initial row offset.
 * 
 * ```json
 * {
 *   "data_sheet": {
 *       "object_alias": "exface.Core.WIDGET_SETUP",
 *       "columns": [
 *           {"expression": "NAME"},
 *           {"expression": "VISIBILITY"}
 *       ],
 *       "filters": {
 *           "operator": "AND",
 *           "conditions": [
 *               {
 *                   "expression": "PAGE",
 *                   "comparator": "==",
 *                   "value": "0x11ef9d7a355bec329d7a005056bef75d"
 *               }
 *           ],
 *           "nested_groups": []
 *       },
 *       "sorters": null,
 *       "aggregators": null,
 *       "rows_limit": 25,
 *       "rows_offset": 0
 *   }
 * }
 * 
 * ```
 * 
 * ### Example result
 * 
 * The default result includes an introductory sentence, the data table and an
 * object description. Example data table excerpt:
 * 
 * ```markdown
 * ## Data
 * 
 * | NAME | VISIBILITY |
 * | --- | --- |
 * | Example setup | PRIVATE |
 * 
 * ```
 * 
 * ## Handling optional properties
 * 
 * Strict tool schemas require every property to be present. Use `null` for unused
 * `filters`, `sorters`, `aggregators` and `rows_limit`. The tool removes
 * these null properties before creating the DataSheet, just as if they were omitted.
 * The default row limit remains 100; a null limit does not mean unlimited.
 * `rows_offset` is a non-negative integer, defaults to `0` and does not accept `null`.
 * 
 * ## Filters
 * 
 * Filters use the ConditionGroup UXON format, which supports nested condition groups
 * for complex filtering logic:
 * 
 * ```json
 *  {
 *      "operator": "AND",
 *      "conditions": [
 *          {"expression": "NAME", "comparator": "=", "value": "test"},
 *          {"expression": "ACTIVE", "comparator": "==", "value": "1"}
 *      ],
 *      "nested_groups": [
 *          {
 *              "operator": "OR",
 *              "conditions": [
 *                  {"expression": "STATUS", "comparator": "==", "value": "open"},
 *                  {"expression": "STATUS", "comparator": "==", "value": "pending"}
 *              ]
 *          }
 *      ]
 *  }
 * 
 * ```
 * 
 * @author Andrej Kabachnik
 */
class DataSheetReadTool extends AbstractAiTool
{
    public const ARG_DATA_SHEET = 'data_sheet';

    public const OUTPUT_MARKDOWN_TABLE = 'markdown_table';
    public const OUTPUT_JSON = 'json';
    public const OUTPUT_MARKDOWN = 'markdown';
    
    private const DEFAULT_LIMIT = 100;
    private const MAX_LIMIT = 1000;

    private const NULLABLE_DATA_SHEET_PROPERTIES = [
        'filters',
        'sorters',
        'aggregators',
        'rows_limit'
    ];
    
    private $outputMode = self::OUTPUT_MARKDOWN_TABLE;
    private $headerLevel = 2;
    private $includeObjectDescription = null;
    private array $warnings = [];
    private array $allowedObjects = [];

    /**
     * Restrict the main query object to exact aliases or regular expressions.
     * 
     * Use fully qualified object aliases, matched case-insensitively, or delimited
     * regular expressions such as `/^exface\.Core\./`. Regex flags control case
     * sensitivity. An omitted or empty array allows any object accessible to the
     * current user. Related attributes remain subject to normal DataSheet permissions.
     * 
     * @uxon-property allowed_objects
     * @uxon-type array
     * @uxon-default []
     * @uxon-template ["exface.Core.PAGE", "/^exface\\.Core\\./"]
     * 
     * @param UxonObject $patterns
     * @return DataSheetReadTool
     */
    protected function setAllowedObjects(UxonObject $patterns): DataSheetReadTool
    {
        $validated = [];
        foreach ($patterns as $pattern) {
            if (! is_string($pattern) || trim($pattern) === '') {
                throw new UnexpectedValueException('allowed_objects entries must be non-empty strings.');
            }
            $pattern = trim($pattern);
            if (RegularExpressionDataType::isRegex($pattern) && @preg_match($pattern, '') === false) {
                throw new UnexpectedValueException('Invalid regular expression in allowed_objects: ' . $pattern);
            }
            $validated[] = $pattern;
        }
        $this->allowedObjects = array_values(array_unique($validated));
        return $this;
    }

    /**
     * Rejects a resolved main object alias that does not match the configured allow-list.
     * 
     * @param string $objectAlias
     * @param TaskInterface $prompt
     * @return void
     */
    protected function checkObjectAllowed(string $objectAlias, TaskInterface $prompt): void
    {
        if ($this->allowedObjects === []) {
            return;
        }
        foreach ($this->allowedObjects as $pattern) {
            if (RegularExpressionDataType::isRegex($pattern)) {
                $match = preg_match($pattern, $objectAlias);
                if ($match === false) {
                    throw new AiToolRuntimeError($this, $prompt, 'Failed to match allowed_objects pattern: ' . preg_last_error_msg());
                }
                if ($match === 1) {
                    return;
                }
            } elseif (strcasecmp($objectAlias, $pattern) === 0) {
                return;
            }
        }
        throw new AiToolRuntimeError($this, $prompt, 'Object "' . $objectAlias . '" is not in allowed_objects.');
    }

    /**
     * @uxon-property output_mode
     * @uxon-type [markdown_table, markdown, json]
     * @uxon-default markdown_table
     * 
     * @param string $mode
     * @return $this
     * 
     * @throws \InvalidArgumentException
     */
    protected function setOutputMode(string $mode)
    {
        $allowedModes = [
            self::OUTPUT_MARKDOWN_TABLE,
            self::OUTPUT_MARKDOWN,
            self::OUTPUT_JSON
        ];

        if (!in_array($mode, $allowedModes, true)) {
            throw new \InvalidArgumentException('Invalid output_mode "' . $mode . '" for DataSheetReadTool. Allowed values: ' . implode(', ', $allowedModes));
        }

        $this->outputMode = $mode;
        return $this;
    }

    /**
     * @uxon-property header_level
     * @uxon-type integer
     * @uxon-default 2
     * 
     * @param int $level
     * @return $this
     */
    protected function setHeaderLevel(int $level)
    {
        if ($level < 1 || $level > 6) {
            $this->warnings[] = 'Invalid header_level "' . $level . '" for DataSheetReadTool. Falling back to default level 2.';
            $level = 2;
        }

        $this->headerLevel = $level;
        return $this;
    }

    /**
     * @uxon-property include_object_description
     * @uxon-type boolean
     * @uxon-default true for markdown_table, false otherwise
     * 
     * @param bool $includeObjectDescription
     * @return $this
     */
    protected function setIncludeObjectDescription(bool $includeObjectDescription)
    {
        $this->includeObjectDescription = $includeObjectDescription;
        return $this;
    }

    /**
     * Reports whether object descriptions should be included in the output.
     * 
     * @return bool
     */
    protected function isObjectDescriptionEnabled() : bool
    {
        if ($this->includeObjectDescription !== null) {
            return $this->includeObjectDescription;
        }

        return $this->outputMode === self::OUTPUT_MARKDOWN_TABLE;
    }


    /**
     * {@inheritDoc}
     * @see \axenox\GenAI\Interfaces\AiToolInterface::invoke()
     */
    public function invoke(AiTaskHandlerInterface $agent, TaskInterface $prompt, array $arguments): AiToolResultInterface
    {
        $dataSheetArg = $arguments[0];
        if ($dataSheetArg === null || $dataSheetArg === '') {
            throw new AiToolRuntimeError($this, $prompt, 'Missing required argument: data_sheet');
        }

        try {
            $dataSheetArg = self::normalizeDataSheetInput($dataSheetArg);
            $dataSheet = DataSheetFactory::createFromAnything($this->getWorkbench(), $dataSheetArg);
        } catch (\Throwable $e) {
            throw new AiToolRuntimeError($this, $prompt, 'Invalid data_sheet UXON: ' . $e->getMessage(), null, $e);
        }

        $this->checkObjectAllowed($dataSheet->getMetaObject()->getAliasWithNamespace(), $prompt);

        if ($dataSheet->getColumns()->isEmpty()) {
            foreach ($dataSheet->getMetaObject()->getAttributes()->getReadable() as $attr) {
                $dataSheet->getColumns()->addFromAttribute($attr);
            }
        }

        $limit = $dataSheet->getRowsLimit();
        if ($limit === null) {
            $dataSheet->setRowsLimit(self::DEFAULT_LIMIT);
        } elseif ($limit > self::MAX_LIMIT) {
            $dataSheet->setRowsLimit(self::MAX_LIMIT);
        }

        try {
            $dataSheet->dataRead();
        } catch (DataSheetReadError $e) {
            throw new AiToolRuntimeError($this, $prompt, 'Failed to read data: ' . $e->getMessage(), null, $e);
        } catch (\Throwable $e) {
            throw new AiToolRuntimeError($this, $prompt, 'Unexpected error reading data: ' . $e->getMessage(), null, $e);
        }

        $this->warnings = [];

        $rendered = $this->renderOutput($dataSheet, $prompt);

        $result = new AiToolResultString(
            $this->getWorkbench(),
            $rendered,
            $this->getReturnDataType()
        );

        foreach ($this->warnings as $warning) {
            if ($warning instanceof \Throwable) {
                $result->addException($warning);
            } else {
                $result->addException(new AiToolRuntimeWarning($this, $prompt, (string)$warning));
            }
        }

        if (empty($dataSheet->getRows())) {
            $warning = new AiToolRuntimeWarning(
                $this,
                $prompt,
                'No rows found for DataSheet query on object ' . $dataSheet->getMetaObject()->__toString() . '.'
            );
            $this->warnings[] = $warning;
            $result->addException($warning);
        }

        $this->warnings = [];

        return $result;
    }
    
    /**
     * Treats null optional query properties as omitted while preserving prepared DataSheets.
     *
     * @param mixed $input
     * @return DataSheetInterface|UxonObject
     */
    private static function normalizeDataSheetInput(mixed $input) : DataSheetInterface|UxonObject
    {
        if ($input instanceof DataSheetInterface) {
            return $input;
        }

        $uxon = UxonObject::fromAnything($input);
        foreach (self::NULLABLE_DATA_SHEET_PROPERTIES as $property) {
            if ($uxon->getProperty($property) === null) {
                $uxon->unsetProperty($property);
            }
        }
        return $uxon;
    }

    /**
     * Render the current data sheet in the configured output mode and return the final
     * tool output string.
     * 
     * The returned value always starts with a short sentence describing the object, then
     * adds the rendered payload (JSON, markdown table or plain markdown), and optionally
     * appends a more detailed object description block if enabled.
     * 
     * @param DataSheetInterface $dataSheet
    * @param TaskInterface|null $prompt
     * @return string Final text for the tool result. Never returns null.
     */
    protected function renderOutput(DataSheetInterface $dataSheet, ?TaskInterface $prompt = null) : string
    {
        $output = 'Read data of object ' . $dataSheet->getMetaObject()->__toString();

        try {
            switch ($this->outputMode) {
                case self::OUTPUT_JSON:
                    $rendered = $dataSheet->exportUxonObject()->toJson(true);
                    break;
                case self::OUTPUT_MARKDOWN_TABLE:
                    $rendered = $this->toMarkdownTable($dataSheet, $prompt);
                    break;
                case self::OUTPUT_MARKDOWN:
                    $rendered = $this->toMarkdown($dataSheet, $prompt);
                    break;
                default:
                    $this->warnings[] = new AiToolRuntimeWarning(
                        $this,
                        $prompt,
                        'Unsupported output mode "' . $this->outputMode . '" for DataSheetReadTool. Falling back to markdown_table.'
                    );
                    $rendered = $this->toMarkdownTable($dataSheet, $prompt);
                    break;
            }
        } catch (\Throwable $e) {
            $warning = new AiToolRuntimeWarning(
                $this,
                $prompt,
                'Failed to render markdown output for DataSheetReadTool. ' . $e->getMessage(),
                null,
                $e
            );
            $this->warnings[] = $warning;
            $rendered = $this->toMarkdownTable($dataSheet, $prompt);
        }

        if (trim((string) $rendered) !== '') {
            $output .= "\n\n" . $rendered;
        }

        if ($this->isObjectDescriptionEnabled()) {
            $infoObject = $this->getInfoObjectMarkdown($dataSheet, null, $prompt);
            if ($infoObject !== '') {
                $output .= "\n\n" . $infoObject;
            }
        }

        return $output;
    }
    
    /**
     * Create a plain markdown representation of the data sheet.
     * 
     * Returns a markdown document with a heading and either a single-item bullet list or
     * one section per row. The method is intended for human-readable output and returns
     * the markdown text only; it does not attach warnings or modify the tool result.
     * 
     * @param DataSheetInterface $dataSheet
    * @param TaskInterface|null $prompt
     * @return string Markdown text generated from the data sheet rows.
     */
    protected function toMarkdown(DataSheetInterface $dataSheet, ?TaskInterface $prompt = null) : string
    {
        $rows = $dataSheet->getRows();
        $columns = [];
        foreach ($dataSheet->getColumns() as $column) {
            $columns[] = $column->getExpressionObj()->__toString();
        }

        if (empty($rows)) {
            return <<<MD
## Data

Read data of object {$dataSheet->getMetaObject()->__toString()}.

No rows found.
MD;
        }

        $header = MarkdownDataType::buildMarkdownHeader('Data', $this->headerLevel);

        if (count($rows) === 1) {
            $lines = [$header];
            $lines[] = '';
            foreach ($columns as $columnName) {
                $value = $rows[0][$columnName] ?? null;
                $lines[] = '- **' . $columnName . '**: ' . $this->formatMarkdownValue($value);
            }
            return implode("\n", $lines);
        }

        $sections = [$header];
        $sections[] = '';

        $entryLevel = min(6, max(2, $this->headerLevel + 1));
        foreach ($rows as $index => $row) {
            $title = $this->getMarkdownRowTitle($row, $columns);
            if ($title === null || trim($title) === '') {
                $title = 'Entry ' . ($index + 1);
            }
            $sections[] = MarkdownDataType::buildMarkdownHeader($title, $entryLevel);
            foreach ($columns as $columnName) {
                $value = $row[$columnName] ?? null;
                $sections[] = '- **' . $columnName . '**: ' . $this->formatMarkdownValue($value);
            }
            $sections[] = '';
        }

        return implode("\n", $sections);
    }

    /**
     * Determine a readable title for a markdown row section.
     * 
     * The first non-empty, non-null value from the row is used as a display title. If no
     * meaningful value exists, the method returns null and the caller can fall back to a
     * generic entry label such as "Entry 1".
     * 
     * @param array<array-key,mixed> $row
     * @param array<array-key,mixed> $columns
     * @return string|null Human readable row title or null if no useful value was found.
     */
    protected function getMarkdownRowTitle(array $row, array $columns) : ?string
    {
        foreach ($columns as $columnName) {
            $value = $row[$columnName] ?? null;
            if ($value === null) {
                continue;
            }

            $formatted = $this->formatMarkdownValue($value);
            if ($formatted === 'null' || trim($formatted) === '') {
                continue;
            }

            return trim((string) $formatted);
        }

        return null;
    }

    /**
     * Try to fetch a markdown description for the meta object behind the data sheet.
     * 
     * This method is optional and can be disabled via configuration. When available, it
     * returns a markdown block describing the object; otherwise it returns an empty string.
     * Recoverable failures are captured as warnings and do not break the tool response.
     * 
     * @param DataSheetInterface $dataSheet
     * @param string|null $filters
    * @param TaskInterface|null $prompt
     * @return string Object description markdown or an empty string if unavailable.
     */
    protected function getInfoObjectMarkdown(DataSheetInterface $dataSheet, ?string $filters = null, ?TaskInterface $prompt = null) : string
    {
        if (! $this->isObjectDescriptionEnabled()) {
            return '';
        }

        $baseText = 'Read data of object ' . $dataSheet->getMetaObject()->__toString();
        if ($filters !== null && trim($filters) !== '') {
            $baseText .= ' ' . $filters;
        }

        try {
            $description = (new ObjectMarkdownPrinter($this->getWorkbench(), $dataSheet->getMetaObject()->getId(), 0, 2))->getMarkdown();
            if (! empty(trim((string) $description))) {
                return $baseText . "\n\n" . $description;
            }
            return $baseText;
        } catch (\Throwable $e) {
            $this->warnings[] = new AiToolRuntimeWarning(
                $this,
                $prompt,
                'Failed to render object information for object ' . $dataSheet->getMetaObject()->__toString() . '. ' . $e->getMessage(),
                null,
                $e
            );
            return '';
        }
    }

    /**
     * Normalize a scalar, array or object value into a markdown-safe string.
     * 
     * This is used for table and list output so values can be inserted into markdown without
     * causing formatting issues. The method always returns a string; null values are rendered
     * as "null".
     * 
     * @param mixed $value
     * @return string String representation safe to embed in markdown output.
     */
    protected function formatMarkdownValue($value) : string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            return implode(', ', array_map([$this, 'formatMarkdownValue'], $value));
        }

        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?? 'null';
    }
    
    /**
     * Create a markdown table from the data sheet rows.
     * 
     * Returns a markdown header plus a table body generated from the selected columns. This
     * is the default output mode for the tool and is intended to produce compact, LLM-friendly
     * data output.
     * 
     * @param DataSheetInterface $dataSheet
    * @param TaskInterface|null $prompt
     * @return string Markdown table string with a heading section.
     */
    protected function toMarkdownTable(DataSheetInterface $dataSheet, ?TaskInterface $prompt = null) : string
    {
        $colNames = [];
        foreach ($dataSheet->getColumns() as $column) {
            $colNames[] = $column->getExpressionObj()->__toString();
        }
        $table = MarkdownDataType::buildMarkdownTableFromArray($dataSheet->getRows(), $colNames);
        if ($dataSheet->getFilters()->isEmpty(true)) {
            $filters = 'without filters';
        } else {
            $filters = 'filtered by `' . $dataSheet->getFilters()->__toString() . '`';
        }
        $header = MarkdownDataType::buildMarkdownHeader('Data', $this->headerLevel);
        $parts = [$header];
        $parts[] = '';
        $parts[] = $table;
        return implode("\n", $parts);

    }

    /**
     * {@inheritDoc}
     * @see \axenox\GenAI\Interfaces\AiToolInterface::getRules()
     */
    public function getRules(): ?string
    {
        $rules = [
            '- Verify object and attribute aliases against the object metadata before querying; never guess aliases.',
            '- `columns[].expression` and every filter condition\'s `expression`, including nested filter groups, MUST be valid attribute aliases for `object_alias`, including valid relation paths. Do not use display labels or raw SQL.',
            '- Choose filter comparators from the enum in the argument schema. For strings, `=` means case-insensitive contains and `==` means exact equality; `[` means IN, not contains. Supply condition values as strings.',
            '- Read only the columns and rows needed. The default row limit is ' . self::DEFAULT_LIMIT . '; explicit limits above ' . self::MAX_LIMIT . ' are capped at ' . self::MAX_LIMIT . '.'
        ];
        if ($this->allowedObjects !== []) {
            $rules[] = '- Read only main objects whose fully qualified alias matches allowed_objects: '
                . implode(', ', $this->allowedObjects) . '. Plain aliases are case-insensitive; regex flags control case sensitivity.';
        }
        return implode("\n", $rules);
    }

    /**
     * Returns the JSON schema definitions for complex arguments.
     * 
     * @return array<array-key,mixed> Associative array of argument name => JSON schema
     */
    public static function getArgumentsJsonSchema(): array
    {
        return [
            self::ARG_DATA_SHEET => self::buildSchemaForDataSheet()
        ];
    }

    /**
     * Builds the JSON schema for the DataSheet UXON argument.
     * 
     * @return array<array-key,mixed>
     * 
     * @param bool $requireAllProperties
     */
    protected static function buildSchemaForDataSheet(bool $requireAllProperties = true): array
    {
        $schema = [
            'type' => 'object',
            'description' => 'UXON model of the DataSheet to read',
            'required' => ['object_alias', 'columns'],
            'additionalProperties' => false,
            'properties' => [
                'object_alias' => [
                    'type' => 'string',
                    'description' => 'Fully qualified alias (with namespace) of the meta object to read data from'
                ],
                'columns' => [
                    'type' => 'array',
                    'description' => 'Array of columns to read',
                    'items' => JsonSchemaDataType::buildSchemaForDataSheetColumn()
                ],
                'filters' => JsonSchemaDataType::buildSchemaForConditionGroup(),
                'sorters' => [
                    'type' => 'array',
                    'description' => 'Array of sorter definitions',
                    'items' => JsonSchemaDataType::buildSchemaForDataSheetSorter()
                ],
                'aggregators' => JsonSchemaDataType::buildSchemaForDataSheetAggregators(),
                'rows_limit' => [
                    'type' => 'integer',
                    'description' => 'Maximum number of rows to return',
                ],
                'rows_offset' => [
                    'type' => 'integer',
                    'description' => 'Number of rows to skip (for pagination). Defaults to 0.',
                    'minimum' => 0
                ]
            ]
        ];
        foreach (self::NULLABLE_DATA_SHEET_PROPERTIES as $property) {
            $schema['properties'][$property] = [
                'anyOf' => [$schema['properties'][$property], ['type' => 'null']]
            ];
        }
        if ($requireAllProperties) {
            $schema['required'] = array_keys($schema['properties']);
        }
        return $schema;
    }

    /**
     * {@inheritDoc}
     * @see \axenox\GenAI\Common\AbstractAiTool::getArgumentsTemplates()
     */
    protected static function getArgumentsTemplates(WorkbenchInterface $workbench): array
    {
        $self = new self($workbench);
        $schemas = self::getArgumentsJsonSchema();

        return [
            (new ServiceParameter($self))
                ->setName(self::ARG_DATA_SHEET)
                ->setDescription('DataSheet UXON object to read. Include object_alias, columns, filters, sorters, aggregators, rows_limit and rows_offset. Use null for unused nullable query options and 0 for the initial rows_offset.')
                ->setRequired(true)
                ->setExample('{"object_alias":"exface.Core.PAGE","columns":[{"expression":"NAME"}],"filters":null,"sorters":null,"aggregators":null,"rows_limit":50,"rows_offset":0}')
                ->setCustomProperties(new UxonObject(['json_schema' => json_encode($schemas[self::ARG_DATA_SHEET])]))
        ];
    }

    /**
     * {@inheritDoc}
     * @see \axenox\GenAI\Interfaces\AiToolInterface::getReturnDataType()
     */
    public function getReturnDataType(): DataTypeInterface
    {
        return DataTypeFactory::createFromPrototype($this->getWorkbench(), MarkdownDataType::class);
    }
}