<?php

namespace axenox\GenAI\AI\Tools;

use axenox\GenAI\Common\AbstractAiTool;
use axenox\GenAI\AI\Traits\ModelComponentObjectsTrait;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Common\DataSheetSchema;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use axenox\GenAI\Interfaces\AiToolResultInterface;
use exface\Core\Behaviors\TimeStampingBehavior;
use exface\Core\CommonLogic\Actions\ServiceParameter;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\Exceptions\ExceptionInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Imports rows into writable model objects described by the component registry.
 *
 * Supply one DataSheet or a list of DataSheets with `object_alias` and named
 * `rows`. All direct writable attributes are available, plus the UID for updates.
 * Strict AI schemas require every field; null retains standard DataSheet empty-value
 * semantics, not "leave unchanged". Use ModelComponentReadWriteTool for partial
 * edits. Core applies defaults, fixed values, behaviors and authorization.
 * Read-only prototype catalogues cannot be
 * imported. Write related objects as separate sheets, not nested rows.
 *
 * Rows without a UID are created; rows with a UID are saved using the standard
 * DataSheet upsert behavior. For compatibility with model imports, the tool
 * loads current optimistic-lock timestamps immediately before saving. Use
 * ModelComponentReadWriteTool instead for reviewed, conflict-checked updates
 * with the original timestamps from an earlier read.
 * 
 * ```json
 * {"alias": "axenox.GenAI.ModelComponentImportTool"}
 * 
 * ```
 * 
 * @author GitHub Copilot
 */
class ModelComponentImportTool extends AbstractAiTool
{
    use ModelComponentObjectsTrait;

    public const ARG_DATASHEET = 'data_sheet';

    /**
     * @var DataSheetSchema[]|null
     */
    private ?array $componentDataSchemas = null;

    /**
     * Enriches and imports registry-approved model component DataSheets.
     * 
     * @throws AiToolRuntimeError
     * @param AiTaskHandlerInterface $agent
     * @param TaskInterface $prompt
     * @param array<array-key,mixed> $arguments
     * @return AiToolResultInterface
     */
    public function invoke(AiTaskHandlerInterface $agent, TaskInterface $prompt, array $arguments): AiToolResultInterface
    {
        try {
            $payload = $arguments[0] ?? null;
            if ($payload === null) {
                throw new AiToolRuntimeError($this, $prompt, 'Missing data argument in ImportTool');
            }

            $uxon = UxonObject::fromAnything($payload);
            $data = $uxon->toArray();
            $sheets = $uxon->isArray() ? $data : [$data];
            if ($sheets === []) {
                throw new InvalidArgumentException('Import requires at least one DataSheet.');
            }
            foreach ($sheets as $sheetData) {
                $this->validateImportData($sheetData);
            }
            if ($uxon->isArray()) {
                foreach ($data as &$dataSheetData) {
                    if (is_array($dataSheetData)) {
                        $this->enrichOptimisticLockValues($dataSheetData);
                    }
                }
                unset($dataSheetData);
            } else {
                $this->enrichOptimisticLockValues($data);
            }

            $uxon = UxonObject::fromAnything($data);
            $messages = [];
            if ($uxon->isArray()) {
                foreach ($uxon as $item) {
                    $sheet = DataSheetFactory::createFromUxon($this->getWorkbench(), $item);
                    $sheet->dataSave();
                    $messages[] = 'Imported ' . count($sheet->getRows()) . ' row(s) into "' . $sheet->getMetaObject()->getAliasWithNamespace() . '".';
                }
            } else {
                $sheet = DataSheetFactory::createFromUxon($this->getWorkbench(), $uxon);
                $sheet->dataSave();
                $messages[] = 'Imported ' . count($sheet->getRows()) . ' row(s) into "' . $sheet->getMetaObject()->getAliasWithNamespace() . '".';
            }

            $message = $messages === [] ? 'No Data Imported' : implode("\n", $messages);
            return new AiToolResultString($this->getWorkbench(), $message, $this->getReturnDataType());
        } catch (\Throwable $e) {
            $message = 'Error during import: ' . $e->getMessage();
            $exception = $e instanceof ExceptionInterface
                ? $e
                : new AiToolRuntimeError($this, $prompt, 'Error during import. ' . $e->getMessage(), null, $e);

            return (new AiToolResultString($this->getWorkbench(), $message, $this->getReturnDataType()))
                ->addException($exception);
        }
    }

    /**
     * Validates every target and field before any sheet in a batch can be written.
     *
     * @param mixed $data
     * @return void
     */
    private function validateImportData(mixed $data): void
    {
        if (! is_array($data)
            || array_diff(array_keys($data), ['object_alias', 'rows']) !== []
            || ! is_string($data['object_alias'] ?? null)
            || ! is_array($data['rows'] ?? null)
            || ! array_is_list($data['rows']) || $data['rows'] === []
        ) {
            throw new InvalidArgumentException('Import DataSheets require only object_alias and a non-empty rows array.');
        }
        $allowedAliases = array_change_key_case($this->getModelObjects(), CASE_LOWER);
        $alias = mb_strtolower($data['object_alias']);
        if (! array_key_exists($alias, $allowedAliases)) {
            throw new InvalidArgumentException('Object "' . $data['object_alias'] . '" is not in the component registry.');
        }
        $schema = $this->getDataSchemas()[$alias] ?? null;
        if ($schema === null) {
            throw new InvalidArgumentException('Object "' . $data['object_alias'] . '" is not writable.');
        }
        $attributes = $schema->getAttributes();
        foreach ($data['rows'] as $row) {
            if (! is_array($row) || array_is_list($row) || array_diff(array_keys($row), $attributes) !== []) {
                throw new InvalidArgumentException('Import rows must contain only direct writable attributes or the UID of "' . $data['object_alias'] . '".');
            }
            foreach ($row as $value) {
                if (is_array($value) && isset($value['object_alias'], $value['rows'])) {
                    throw new InvalidArgumentException('Nested DataSheets are not supported; import each registered object separately.');
                }
            }
        }
    }

    /**
     * Adds configured update timestamps to rows with an existing UID, including nested DataSheets.
     * 
     * @param array<string, mixed> $dataSheetData
     * 
     * @throws RuntimeException
     * @return void
     */
    private function enrichOptimisticLockValues(array &$dataSheetData): void
    {
        $rows = $dataSheetData['rows'] ?? null;
        $objectAlias = $dataSheetData['object_alias'] ?? null;
        if (! is_array($rows) || ! is_string($objectAlias) || $objectAlias === '') {
            return;
        }

        foreach ($rows as &$row) {
            if (! is_array($row)) {
                continue;
            }
            foreach ($row as &$value) {
                if (is_array($value) && isset($value['object_alias'], $value['rows'])) {
                    $this->enrichOptimisticLockValues($value);
                }
            }
            unset($value);
        }
        unset($row);

        $object = $this->getWorkbench()->model()->getObject($objectAlias);
        if (! $object->hasUidAttribute()) {
            $dataSheetData['rows'] = $rows;
            return;
        }
        $uidAttribute = $object->getUidAttribute();
        $uidAlias = $uidAttribute->getAliasWithRelationPath();

        $updatedOnAttributes = [];
        foreach ($object->getBehaviors()->getByPrototypeClass(TimeStampingBehavior::class) as $behavior) {
            if ($behavior->getCheckForConflictsOnUpdate() && $behavior->hasUpdatedOnAttribute()) {
                $attribute = $behavior->getUpdatedOnAttribute();
                $updatedOnAttributes[$attribute->getAliasWithRelationPath()] = $attribute;
            }
        }

        foreach ($rows as &$row) {
            if (array_key_exists($uidAlias, $row) && $row[$uidAlias] === null) {
                unset($row[$uidAlias]);
            }
            foreach ($updatedOnAttributes as $alias => $attribute) {
                unset($row[$alias]);
            }
        }
        unset($row);

        $rowIndexesByUid = [];
        foreach ($rows as $rowIndex => $row) {
            $uid = trim((string) ($row[$uidAlias] ?? ''));
            if ($uid !== '') {
                $rowIndexesByUid[strtolower($uid)][] = $rowIndex;
            }
        }

        if ($rowIndexesByUid === []) {
            $dataSheetData['rows'] = $rows;
            return;
        }

        if ($updatedOnAttributes === []) {
            $dataSheetData['rows'] = $rows;
            return;
        }

        $lookupSheet = DataSheetFactory::createFromObject($object);
        $lookupUidColumn = $lookupSheet->getColumns()->addFromUidAttribute();
        $lookupTimestampColumns = [];
        foreach ($updatedOnAttributes as $alias => $attribute) {
            $lookupTimestampColumns[$alias] = $lookupSheet->getColumns()->addFromAttribute($attribute);
        }
        $lookupSheet->getFilters()->addConditionFromAttribute(
            $uidAttribute,
            implode($uidAttribute->getValueListDelimiter(), array_keys($rowIndexesByUid)),
            ComparatorDataType::IN
        );
        $lookupSheet->dataRead();

        $foundUids = [];
        foreach ($lookupUidColumn->getValues() as $lookupRowIndex => $uid) {
            $normalizedUid = strtolower((string) $uid);
            $foundUids[$normalizedUid] = true;
            foreach ($rowIndexesByUid[$normalizedUid] ?? [] as $rowIndex) {
                foreach ($lookupTimestampColumns as $alias => $column) {
                    $rows[$rowIndex][$alias] = $column->getValue($lookupRowIndex);
                }
            }
        }

        $missingUids = array_diff_key($rowIndexesByUid, $foundUids);
        if ($missingUids !== []) {
            throw new RuntimeException(
                'Cannot update "' . $objectAlias . '": UID(s) not found: ' . implode(', ', array_keys($missingUids)) . '.'
            );
        }

        $dataSheetData['rows'] = $rows;
    }

    /**
     * Returns schemas for writable registered model objects, keyed by normalized alias.
     * 
     * @return array<string,DataSheetSchema>
     * 
     * @throws RuntimeException
     */
    protected function getDataSchemas(): array
    {
        if ($this->componentDataSchemas === null) {
            $schemas = [];
            foreach (array_keys($this->getModelObjects()) as $alias) {
                $object = $this->getWorkbench()->model()->getObject($alias);
                if ($object->isWritable()) {
                    $schemas[mb_strtolower($object->getAliasWithNamespace())]
                        = DataSheetSchema::createFromModelObject($object);
                }
            }

            if ($schemas === []) {
                throw new RuntimeException('No writable model objects are configured in the component registry.');
            }
            $this->componentDataSchemas = $schemas;
        }

        return $this->componentDataSchemas;
    }

    /**
     * Returns the fixed registry-derived component import argument.
     * 
     * @return array<array-key,mixed>
     */
    public function getArguments(): array
    {
        return [
            (new ServiceParameter($this))
                ->setName(self::ARG_DATASHEET)
                ->setDescription('Registry-approved model component DataSheet payload to import.')
                ->setRequired(true)
                ->setDataType(new UxonObject(['alias' => 'exface.Core.Array']))
                ->setCustomProperties(new UxonObject([
                    'json_schema' => json_encode(
                        $this->getDataSheetArgumentSchema(),
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                    ),
                ])),
        ];
    }

    /**
     * Combines all registry-approved component schemas into one argument schema.
     * 
     * @return array<string, mixed>
     */
    protected function getDataSheetArgumentSchema(): array
    {
        $schemas = [];
        foreach ($this->getDataSchemas() as $schema) {
            $schemas[] = $schema->generateJsonSchema();
        }

        $sheetSchema = count($schemas) === 1 ? $schemas[0] : ['anyOf' => $schemas];
        return ['anyOf' => [
            $sheetSchema,
            ['type' => 'array', 'minItems' => 1, 'items' => $sheetSchema]
        ]];
    }

    /**
     * Returns the default argument template used before the registry schema is resolved.
     * 
     * @return ServiceParameter[]
     * 
     * @param WorkbenchInterface $workbench
     */
    protected static function getArgumentsTemplates(WorkbenchInterface $workbench): array
    {
        $self = new self($workbench);

        return [
            (new ServiceParameter($self))
                ->setName(self::ARG_DATASHEET)
                ->setDescription('Registry-approved model component DataSheet payload to import.')
                ->setDataType(new UxonObject(['alias' => 'exface.Core.Array'])),
        ];
    }

    /**
     * Returns markdown for successful imports and import errors.
     * 
     * @return DataTypeInterface
     */
    public function getReturnDataType(): DataTypeInterface
    {
        return DataTypeFactory::createFromPrototype($this->getWorkbench(), MarkdownDataType::class);
    }
}