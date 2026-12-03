<?php
namespace axenox\GenAI\AI\Tools;

use axenox\GenAI\AI\Traits\AllowedObjectsTrait;
use axenox\GenAI\Common\AbstractAiTool;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use axenox\GenAI\Interfaces\AiToolResultInterface;
use exface\Core\CommonLogic\Actions\ServiceParameter;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\JsonSchemaDataType;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Create or update rows in explicitly allowed objects using compact DataSheets.
 * 
 * Configure a non-empty `allowed_objects` array of fully qualified aliases or
 * delimited regular expressions. No object can be written without this configuration.
 * Unlike DataSheetImportTool, no per-object field schema is needed.
 * 
 * ```json
 * {
 *     "alias": "axenox.GenAI.DataSheetWriteTool",
 *     "name": "write_products",
 *     "allowed_objects": ["my.App.PRODUCT"]
 * }
 * 
 * ```
 * 
 * Pass a separate `operation` argument (`create` or `update`) and a structured
 * `data_sheet`. Row values correspond to the columns in their declared order.
 * The tool converts these positional rows to standard DataSheet UXON and imports
 * it normally. Cells accept strings, numbers, booleans or null, not nested sheets.
 * 
 * ```json
 * {
 *     "operation": "update",
 *     "data_sheet": {
 *         "object_alias": "my.App.PRODUCT",
 *         "columns": [{"expression": "UID"}, {"expression": "NAME"}],
 *         "rows": [["123", "Updated product"]]
 *     }
 * }
 * 
 * ```
 * 
 * Use only verified, direct attribute aliases. Relation-path writes and nested
 * sheets and aggregated columns are not supported; write each allowed object
 * separately. Updates require a single, non-empty UID in every row and never
 * create missing records. Creates never update existing records. Updates cannot
 * clear required attributes. Defaults on create and fixed values or behaviors can
 * override supplied values according to the normal DataSheet rules.
 * The result reports the affected row count.
 */
class DataSheetWriteTool extends AbstractAiTool
{
    use AllowedObjectsTrait {
        setAllowedObjects as private setAllowedObjectPatterns;
    }

    public const ARG_DATA_SHEET = 'data_sheet';
    public const ARG_OPERATION = 'operation';

    /**
     * Allow writes only to explicitly listed objects or matching regex patterns.
     * 
     * Plain aliases are case-insensitive; regex flags control case sensitivity.
     * Missing, empty or invalid configuration is an error, never unrestricted access.
     * 
     * @uxon-property allowed_objects
     * @uxon-type array
     * @uxon-required true
     * @uxon-template ["my.App.PRODUCT", "/^my\\.App\\./"]
     * 
     * @param UxonObject $patterns
     * @return $this
     */
    protected function setAllowedObjects(UxonObject $patterns): self
    {
        if (! $patterns->isArray() || $patterns->isEmpty()) {
            throw new UnexpectedValueException('DataSheetWriteTool requires a non-empty allowed_objects array.');
        }
        return $this->setAllowedObjectPatterns($patterns);
    }

    /**
     * Rejects omitted configuration before exposing or executing write arguments.
     * 
     * @return void
     */
    private function requireAllowedObjects(): void
    {
        if ($this->getAllowedObjects() === []) {
            throw new UnexpectedValueException('DataSheetWriteTool requires a non-empty allowed_objects array.');
        }
    }

    /**
     * {@inheritDoc}
     * @see AbstractAiTool::getArguments()
     */
    public function getArguments(): array
    {
        $this->requireAllowedObjects();
        return parent::getArguments();
    }

    /**
     * {@inheritDoc}
     * @see \axenox\GenAI\Interfaces\AiToolInterface::invoke()
     */
    public function invoke(AiTaskHandlerInterface $agent, TaskInterface $prompt, array $arguments): AiToolResultInterface
    {
        $this->requireAllowedObjects();
        $operation = $arguments[1] ?? null;
        if (! in_array($operation, ['create', 'update'], true)) {
            throw new AiToolRuntimeError($this, $prompt, 'operation must be "create" or "update".');
        }

        try {
            $uxon = self::normalizeDataSheetInput($arguments[0] ?? null);
            $sheet = DataSheetFactory::createFromUxon($this->getWorkbench(), $uxon);
        } catch (\Throwable $e) {
            throw new AiToolRuntimeError($this, $prompt, 'Invalid data_sheet UXON: ' . $e->getMessage(), null, $e);
        }

        $this->validateWriteSheet($sheet, $operation, $prompt);

        try {
            $count = $operation === 'create' ? $sheet->dataCreate(false) : $sheet->dataUpdate(false);
        } catch (\Throwable $e) {
            throw new AiToolRuntimeError($this, $prompt, 'Failed to ' . $operation . ' data: ' . $e->getMessage(), null, $e);
        }

        return new AiToolResultString(
            $this->getWorkbench(),
            ($operation === 'create' ? 'Created ' : 'Updated ') . $count . ' row(s) in "' . $sheet->getMetaObject()->getAliasWithNamespace() . '".',
            $this->getReturnDataType()
        );
    }

    /**
     * Validates the resolved object, write attributes and update row identities before writing.
     * 
     * @param DataSheetInterface $sheet
     * @param string $operation
     * @param TaskInterface $prompt
     * @return void
     */
    private function validateWriteSheet(DataSheetInterface $sheet, string $operation, TaskInterface $prompt): void
    {
        $this->checkObjectAllowed($sheet->getMetaObject()->getAliasWithNamespace(), $prompt);
        foreach ($sheet->getColumns() as $column) {
            $attribute = $column->getAttribute();
            if (! $attribute || $column->hasAggregator() || ! $attribute->getRelationPath()->isEmpty()) {
                throw new AiToolRuntimeError($this, $prompt, 'Write columns must be direct attribute aliases, not formulas, constants, aggregators or relation paths.');
            }
            if (! $column->isWritable() && $column !== $sheet->getUidColumn()) {
                throw new AiToolRuntimeError($this, $prompt, 'Attribute "' . $column->getName() . '" is not writable.');
            }
            if ($operation === 'update' && $attribute->isRequired() && $column->hasEmptyValues()) {
                throw new AiToolRuntimeError($this, $prompt, 'Cannot clear required attribute "' . $column->getName() . '" during update.');
            }
        }

        if ($operation === 'update') {
            $uidColumn = $sheet->getUidColumn();
            if ($uidColumn === null) {
                throw new AiToolRuntimeError($this, $prompt, 'Updates require a UID column and a non-empty UID in every row.');
            }
            foreach ($uidColumn->getValues() as $uid) {
                if ($uid === null || trim((string) $uid) === '') {
                    throw new AiToolRuntimeError($this, $prompt, 'Updates require a non-empty UID in every row.');
                }
                if (str_contains((string) $uid, $uidColumn->getValueListDelimiter())) {
                    throw new AiToolRuntimeError($this, $prompt, 'Updates require a single UID per row, not a delimiter-separated UID list.');
                }
            }
        }

    }

    /**
     * Converts positional rows to regular DataSheet UXON without changing the caller's input.
     * 
     * @param mixed $input
     * @return UxonObject
     */
    private static function normalizeDataSheetInput(mixed $input): UxonObject
    {
        $data = UxonObject::fromAnything($input)->toArray();
        if (array_diff(array_keys($data), ['object_alias', 'columns', 'rows']) !== []
            || ! is_string($data['object_alias'] ?? null) || trim($data['object_alias']) === ''
        ) {
            throw new UnexpectedValueException('data_sheet requires object_alias, columns and rows only.');
        }
        $columns = $data['columns'] ?? null;
        $rows = $data['rows'] ?? null;
        if (! is_array($columns) || ! array_is_list($columns) || $columns === []
            || ! is_array($rows) || ! array_is_list($rows) || $rows === []
        ) {
            throw new UnexpectedValueException('columns and rows must be non-empty arrays.');
        }
        $aliases = [];
        foreach ($columns as $column) {
            if (! is_array($column) || array_keys($column) !== ['expression']
                || ! is_string($column['expression']) || trim($column['expression']) === ''
            ) {
                throw new UnexpectedValueException('Each column requires a non-empty expression only.');
            }
            $aliases[] = $column['expression'];
        }
        if (count(array_unique($aliases)) !== count($aliases)) {
            throw new UnexpectedValueException('Duplicate column expressions are not allowed.');
        }
        foreach ($rows as $index => $row) {
            if (! is_array($row) || ! array_is_list($row) || count($row) !== count($aliases)) {
                throw new UnexpectedValueException('Row ' . $index . ' must contain exactly one positional value per column.');
            }
            foreach ($row as $value) {
                if ($value !== null && ! is_scalar($value)) {
                    throw new UnexpectedValueException('Cells must be strings, numbers, booleans or null; nested sheets are not supported.');
                }
            }
            $data['rows'][$index] = array_combine($aliases, $row);
        }
        return new UxonObject($data);
    }

    /**
     * {@inheritDoc}
     * @see \axenox\GenAI\Interfaces\AiToolInterface::getRules()
     */
    public function getRules(): ?string
    {
        $this->requireAllowedObjects();
        return implode("\n", [
            '- Write only objects matching allowed_objects: ' . implode(', ', $this->getAllowedObjects()) . '. Plain aliases are case-insensitive; regex flags control case sensitivity.',
            '- Verify object and attribute aliases against metadata; never guess aliases. Columns MUST be direct writable attribute aliases, except the UID used to identify rows.',
            '- Supply one positional value per column in every row, in column order. Null requests an empty value; omit columns that should remain unchanged. Updates cannot clear required attributes. Defaults on create, fixed values and behaviors follow normal DataSheet rules.',
            '- Use operation=create for new records and operation=update for existing records. Updates require a single, non-empty UID in every row, not a UID list, and never create missing records.',
            '- Relation-path writes, aggregated columns, nested sheets, filters and bulk updates without row UIDs are not supported.'
        ]);
    }

    /**
     * Returns strict, object-independent schemas for the write arguments.
     * 
     * @return array<string,array>
     */
    public static function getArgumentsJsonSchema(): array
    {
        return [
            self::ARG_DATA_SHEET => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['object_alias', 'columns', 'rows'],
                'properties' => [
                    'object_alias' => ['type' => 'string', 'description' => 'Fully qualified alias of the object to write.'],
                    'columns' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'items' => JsonSchemaDataType::buildSchemaForDataSheetColumn()
                    ],
                    'rows' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'description' => 'Positional row values in column order.',
                        'items' => [
                            'type' => 'array',
                            'items' => ['type' => ['string', 'number', 'boolean', 'null']]
                        ]
                    ]
                ]
            ],
            self::ARG_OPERATION => ['type' => 'string', 'enum' => ['create', 'update']]
        ];
    }

    /**
     * {@inheritDoc}
     * @see AbstractAiTool::getArgumentsTemplates()
     */
    protected static function getArgumentsTemplates(WorkbenchInterface $workbench): array
    {
        $self = new self($workbench);
        $schemas = self::getArgumentsJsonSchema();
        return [
            (new ServiceParameter($self))
                ->setName(self::ARG_DATA_SHEET)
                ->setDescription('DataSheet with object_alias, columns and positional rows. Each row must have one scalar or null value per column.')
                ->setRequired(true)
                ->setCustomProperties(new UxonObject(['json_schema' => json_encode($schemas[self::ARG_DATA_SHEET], JSON_THROW_ON_ERROR)])),
            (new ServiceParameter($self))
                ->setName(self::ARG_OPERATION)
                ->setDescription('Create new rows or update existing rows identified by UID; no upsert.')
                ->setRequired(true)
                ->setCustomProperties(new UxonObject(['json_schema' => json_encode($schemas[self::ARG_OPERATION], JSON_THROW_ON_ERROR)]))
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
