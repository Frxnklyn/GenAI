<?php

namespace axenox\GenAI\AI\Tools;

use axenox\GenAI\AI\Traits\ComponentRestrictionToolTrait;
use axenox\GenAI\Common\AbstractAiTool;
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
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\Exceptions\ExceptionInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Creates or updates model components using the DataSheet templates of the component registry.
 * 
 * Only component types with `save_component_data` in the component registry can be imported. Every
 * DataSheet passed by the LLM is checked against these templates before saving: its `object_alias` must
 * belong to an allowed component, rows may only contain the template columns, and nested data is only
 * accepted in columns with a `nested_data` template. All DataSheets of one call are saved in a single
 * transaction, so a failure does not leave partial changes behind. The result lists the UIDs of the
 * saved rows, so new components can be referenced in subsequent calls.
 *
 * Updates require `_write_columns` (the exact fields to change) and `_expected_update`
 * (attribute/value timestamps from the original read snapshot). Unselected null placeholders
 * are ignored; selected nulls explicitly clear values. Invalid batches are rejected in full.
 * 
 * ```json
 * {"alias": "axenox.GenAI.ModelComponentImportTool"}
 * 
 * ```
 * 
 * Use `allowed_components` or `allowed_apps` to limit the component types, that can be created or changed:
 * 
 * ```json
 * {
 *     "alias": "axenox.GenAI.ModelComponentImportTool",
 *     "allowed_components": ["ai_agent", "ai_agent_version", "ai_skill"]
 * }
 * 
 * ```
 * 
 * **Caution:** nested data replaces all existing child rows of an updated component. Components, that 
 * must not lose children on update (e.g. versions of an AI agent), should not use `nested_data` in their
 * save templates.
 * 
 * @author GitHub Copilot
 */
class ModelComponentImportTool extends AbstractAiTool
{
    use ComponentRestrictionToolTrait;

    public const ARG_DATASHEET = 'data_sheet';

    private const PAYLOAD_PROPERTIES = ['object_alias', 'rows'];

    /**
     * @var DataSheetSchema[]|null
     */
    private ?array $componentDataSchemas = null;

    /**
     * Validates snapshots and imports registry-approved model component DataSheets in one transaction.
     * 
     * @throws AiToolRuntimeError
     * @param AiTaskHandlerInterface $agent
     * @param TaskInterface $prompt
     * @param array<array-key,mixed> $arguments
     * @return AiToolResultInterface
     */
    public function invoke(AiTaskHandlerInterface $agent, TaskInterface $prompt, array $arguments): AiToolResultInterface
    {
        $transaction = null;
        try {
            $payload = $arguments[0];
            if ($payload === null) {
                throw new AiToolRuntimeError($this, $prompt, 'Missing data argument in ImportTool');
            }

            $uxon = UxonObject::fromAnything($payload);
            $sheetsData = [];
            if ($uxon->isArray()) {
                foreach ($uxon->toArray() as $index => $item) {
                    if (! is_array($item) || array_is_list($item)) {
                        throw new AiToolRuntimeError($this, $prompt, 'Invalid DataSheet at index ' . $index . '. Nothing was imported.');
                    }
                    $sheetsData[] = $item;
                }
            } else {
                $sheetsData[] = $uxon->toArray();
            }
            if ($sheetsData === []) {
                throw new AiToolRuntimeError($this, $prompt, 'The import batch must contain at least one DataSheet.');
            }

            // Validate everything before writing anything
            foreach ($sheetsData as $dataSheetData) {
                $this->validateAgainstSaveTemplates($dataSheetData, $prompt);
                if (($dataSheetData['rows'] ?? []) === []) {
                    throw new AiToolRuntimeError($this, $prompt, 'Every imported DataSheet must contain at least one row.');
                }
            }
            foreach ($sheetsData as &$dataSheetData) {
                $this->prepareImportRows($dataSheetData);
            }
            unset($dataSheetData);

            $messages = [];
            $transaction = $this->getWorkbench()->data()->startTransaction();
            foreach ($sheetsData as $dataSheetData) {
                // Separate sparse rows so a column supplied for one row cannot clear another row.
                foreach ($dataSheetData['rows'] as $row) {
                    $sheet = DataSheetFactory::createFromUxon($this->getWorkbench(), new UxonObject([
                        'object_alias' => $dataSheetData['object_alias'],
                        'rows' => [$row]
                    ]));
                    if ($sheet->hasUidColumn(true)) {
                        $sheet->dataUpdate(false, $transaction);
                    } else {
                        $sheet->dataCreate(true, $transaction);
                    }
                    $messages[] = $this->buildImportMessage($sheet);
                }
            }
            $transaction->commit();

            $message = $messages === [] ? 'No Data Imported' : implode("\n", $messages);
            return new AiToolResultString($this->getWorkbench(), $message, $this->getReturnDataType());
        } catch (\Throwable $e) {
            if ($transaction !== null && $transaction->isStarted() && ! $transaction->isCommitted()) {
                $transaction->rollback();
            }
            $message = 'Error during import: ' . $e->getMessage();
            $exception = $e instanceof ExceptionInterface
                ? $e
                : new AiToolRuntimeError($this, $prompt, 'Error during import. ' . $e->getMessage(), null, $e);

            return (new AiToolResultString($this->getWorkbench(), $message, $this->getReturnDataType()))
                ->addException($exception);
        }
    }

    /**
     * Describes a saved DataSheet including the UIDs of its rows.
     * 
     * @param DataSheetInterface $sheet
     * @return string
     */
    protected function buildImportMessage(DataSheetInterface $sheet) : string
    {
        $message = 'Imported ' . count($sheet->getRows()) . ' row(s) into "' . $sheet->getMetaObject()->getAliasWithNamespace() . '".';
        if ($sheet->hasUidColumn(true)) {
            $message .= ' UIDs: ' . implode(', ', $sheet->getUidColumn()->getValues(false)) . '.';
        }
        return $message;
    }

    /**
     * Throws an error unless the DataSheet matches the save template of at least one allowed component.
     * 
     * @param array<string,mixed> $dataSheetData
     * @param TaskInterface $task
     * @return void
     * 
     * @throws AiToolRuntimeError
     */
    protected function validateAgainstSaveTemplates(array $dataSheetData, TaskInterface $task) : void
    {
        $objectAlias = $dataSheetData['object_alias'] ?? null;
        if (! is_string($objectAlias) || trim($objectAlias) === '') {
            throw new AiToolRuntimeError($this, $task, 'Every imported DataSheet requires an `object_alias`.');
        }

        $templates = $this->getAllowedSaveTemplates();
        $violations = [];
        foreach ($templates as $component => $template) {
            if (strcasecmp((string) ($template['object_alias'] ?? ''), $objectAlias) !== 0) {
                continue;
            }
            $violation = $this->findTemplateViolation($dataSheetData, $template, $objectAlias);
            if ($violation === null) {
                return;
            }
            $violations[] = $violation;
        }

        if ($violations === []) {
            $allowed = [];
            foreach ($templates as $component => $template) {
                $allowed[] = $component . ' (' . ($template['object_alias'] ?? '?') . ')';
            }
            throw new AiToolRuntimeError(
                $this,
                $task,
                'Object "' . $objectAlias . '" is not an allowed component for this tool. Allowed: ' . implode(', ', $allowed) . '.'
            );
        }
        throw new AiToolRuntimeError($this, $task, 'Invalid data for "' . $objectAlias . '": ' . implode(' ', array_unique($violations)));
    }

    /**
     * Returns a description of the first difference between the data and the template or NULL if the data matches.
     * 
     * Templates without `columns` allow every attribute of the object (metamodel fallback).
     * 
     * @param array<string,mixed> $data
     * @param array<string,mixed> $template
     * @param string $path
     * @return string|null
     */
    protected function findTemplateViolation(array $data, array $template, string $path) : ?string
    {
        foreach (array_keys($data) as $property) {
            if (! in_array($property, self::PAYLOAD_PROPERTIES, true)) {
                return 'Property `' . $property . '` is not allowed at `' . $path . '` - only `object_alias` and `rows`.';
            }
        }
        if (strcasecmp((string) ($data['object_alias'] ?? ''), (string) ($template['object_alias'] ?? '')) !== 0) {
            return 'Expected `object_alias` "' . ($template['object_alias'] ?? '') . '" at `' . $path . '`.';
        }
        $rows = $data['rows'] ?? [];
        if (! is_array($rows) || ! array_is_list($rows)) {
            return '`rows` must be a list at `' . $path . '`.';
        }
        if (! array_key_exists('columns', $template)) {
            return null;
        }

        $columns = [];
        foreach ($template['columns'] as $column) {
            $alias = is_array($column) ? ($column['attribute_alias'] ?? null) : null;
            if (is_string($alias) && $alias !== '') {
                $columns[mb_strtoupper($alias)] = $column['nested_data'] ?? null;
            }
        }

        foreach ($rows as $rowIdx => $row) {
            if (! is_array($row) || ($row !== [] && array_is_list($row))) {
                return 'Row ' . $rowIdx . ' at `' . $path . '` must be an object.';
            }
            foreach ($row as $columnName => $value) {
                if (in_array($columnName, ['_write_columns', '_expected_update'], true)) {
                    continue;
                }
                $key = mb_strtoupper((string) $columnName);
                if (! array_key_exists($key, $columns)) {
                    return 'Column `' . $columnName . '` is not allowed at `' . $path . '`. Allowed columns: ' . implode(', ', array_keys($columns)) . '.';
                }
                $nestedTemplate = $columns[$key];
                $looksNested = is_array($value) && array_key_exists('object_alias', $value) && array_key_exists('rows', $value);
                if ($nestedTemplate === null) {
                    if ($looksNested) {
                        return 'Column `' . $columnName . '` at `' . $path . '` does not accept nested data.';
                    }
                    continue;
                }
                if ($value === null) {
                    continue;
                }
                if (! $looksNested) {
                    return 'Column `' . $columnName . '` at `' . $path . '` requires nested data with `object_alias` and `rows`.';
                }
                $violation = $this->findTemplateViolation($value, $nestedTemplate, $path . '.rows[' . $rowIdx . '].' . $columnName);
                if ($violation !== null) {
                    return $violation;
                }
            }
        }
        return null;
    }

    /**
     * Returns the save templates of all allowed components indexed by component key.
     * 
     * @return array<string,array<string,mixed>>
     */
    protected function getAllowedSaveTemplates() : array
    {
        $registry = $this->getWorkbench()->getComponentRegistry();
        $templates = [];
        foreach ($this->getAllowedComponentKeys($registry->getComponentKeys('save_component_data')) as $component) {
            $template = $registry->getComponentSaveData($component);
            if ($template !== null) {
                $templates[$component] = $template->toArray();
            }
        }
        return $templates;
    }

    /**
     * Applies explicit update field masks and checks the timestamps supplied from the read snapshot.
     * 
     * @param array<string,mixed> $dataSheetData
     * 
     * @throws \RuntimeException
     * @return void
     */
    private function prepareImportRows(array &$dataSheetData): void
    {
        $rows = $dataSheetData['rows'] ?? null;
        $objectAlias = $dataSheetData['object_alias'] ?? null;
        if (! is_array($rows) || ! is_string($objectAlias) || $objectAlias === '') {
            return;
        }

        $object = $this->getWorkbench()->model()->getObject($objectAlias);
        $uidAttribute = $object->getUidAttribute();
        $uidAlias = $uidAttribute->getAliasWithRelationPath();

        $updatedOnAttributes = [];
        foreach ($object->getBehaviors()->getByPrototypeClass(TimeStampingBehavior::class) as $behavior) {
            if ($behavior->getCheckForConflictsOnUpdate() && $behavior->hasUpdatedOnAttribute()) {
                $attribute = $behavior->getUpdatedOnAttribute();
                $updatedOnAttributes[$attribute->getAliasWithRelationPath()] = $attribute;
            }
        }

        $rowIndexesByUid = [];
        $expectedUpdates = [];
        foreach ($rows as $rowIndex => &$row) {
            if (! is_array($row) || array_is_list($row)) {
                throw new \RuntimeException('Every imported row must be an object.');
            }
            $mask = $row['_write_columns'] ?? null;
            $expected = $row['_expected_update'] ?? [];
            unset($row['_write_columns'], $row['_expected_update']);
            $uid = $row[$uidAlias] ?? null;
            if ($uid !== null && (! is_string($uid) || trim($uid) === '')) {
                throw new \RuntimeException('An update UID must be a non-empty string; use null for a new row.');
            }
            if ($uid === null) {
                if ($mask !== null || $expected !== []) {
                    throw new \RuntimeException('New rows require null `_write_columns` and empty `_expected_update`.');
                }
                unset($row[$uidAlias]);
            } else {
                if (! is_array($mask) || ! array_is_list($mask) || $mask === []) {
                    throw new \RuntimeException('Updates require a non-empty `_write_columns` list.');
                }
                $selected = [$uidAlias => $uid];
                foreach ($mask as $column) {
                    if (! is_string($column) || ! array_key_exists($column, $row)
                        || $column === $uidAlias || array_key_exists($column, $updatedOnAttributes)) {
                        throw new \RuntimeException('Invalid update column in `_write_columns`; supply only changed writable columns.');
                    }
                    $selected[$column] = $row[$column];
                }
                $row = $selected;
                if (! is_array($expected) || ! array_is_list($expected)) {
                    throw new \RuntimeException('`_expected_update` must be a list of attribute/value pairs from the read snapshot.');
                }
                $expectedUpdates[$rowIndex] = [];
                foreach ($expected as $check) {
                    if (! is_array($check) || count($check) !== 2 || ! isset($check['attribute'], $check['value'])
                        || ! is_string($check['attribute']) || ! is_string($check['value']) || trim($check['value']) === ''
                        || ! array_key_exists($check['attribute'], $updatedOnAttributes)
                        || array_key_exists($check['attribute'], $expectedUpdates[$rowIndex])) {
                        throw new \RuntimeException('Invalid `_expected_update` entry.');
                    }
                    $expectedUpdates[$rowIndex][$check['attribute']] = $check['value'];
                }
                if (count($expectedUpdates[$rowIndex]) !== count($updatedOnAttributes)) {
                    throw new \RuntimeException('Missing update timestamp in `_expected_update`. Read the component again before updating it.');
                }
            }
            foreach ($row as &$value) {
                if (is_array($value) && isset($value['object_alias'], $value['rows'])) {
                    $this->prepareImportRows($value);
                }
            }
            unset($value);
            if ($uid !== null) {
                $rowIndexesByUid[strtolower($uid)][] = $rowIndex;
            }
        }
        unset($row);

        if ($rowIndexesByUid === []) {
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
                    $expected = $expectedUpdates[$rowIndex][$alias];
                    if ((string) $column->getValue($lookupRowIndex) !== $expected) {
                        throw new \RuntimeException('Update conflict for "' . $objectAlias . '". Read the component again and confirm a new draft.');
                    }
                    $rows[$rowIndex][$alias] = $expected;
                }
            }
        }

        $missingUids = array_diff_key($rowIndexesByUid, $foundUids);
        if ($missingUids !== []) {
            throw new \RuntimeException(
                'Cannot update "' . $objectAlias . '": UID(s) not found: ' . implode(', ', array_keys($missingUids)) . '.'
            );
        }

        $dataSheetData['rows'] = $rows;
    }

    /**
     * Returns the DataSheet schemas of all allowed components with save templates in the registry.
     * 
     * @return DataSheetSchema[]
     * 
     * @throws \RuntimeException
     */
    protected function getDataSchemas(): array
    {
        if ($this->componentDataSchemas === null) {
            $this->componentDataSchemas = [];
            foreach ($this->getAllowedSaveTemplates() as $template) {
                $this->componentDataSchemas[] = DataSheetSchema::createFromDataSheetUxon(
                    $this->getWorkbench(),
                    new UxonObject($template)
                );
            }

            if ($this->componentDataSchemas === []) {
                throw new \RuntimeException('No component import templates are configured in the component registry for the components allowed in tool "' . $this->getName() . '".');
            }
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
                ->setDataType(new UxonObject(['alias' => 'exface.Core.Array']))
                ->setCustomProperties(new UxonObject([
                    'json_schema' => json_encode(
                        $this->getDataSheetArgumentSchema(),
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    ),
                ])),
        ];
    }

    /**
     * Combines all registry-approved component schemas into one argument schema.
     * 
     * @return array<string,mixed>
     */
    protected function getDataSheetArgumentSchema(): array
    {
        $schemas = [];
        foreach ($this->getDataSchemas() as $schema) {
            $schemas[] = $this->addImportControlsToSchema($schema->generateJsonSchema());
        }

        if (count($schemas) === 1) {
            return $schemas[0];
        }

        return ['type' => 'array', 'items' => ['anyOf' => $schemas]];
    }

    /**
     * Adds explicit field selection and read-snapshot timestamps to strict LLM row schemas.
     *
     * Unselected null placeholders are ignored on updates; selected nulls explicitly clear fields.
     *
     * @param array<string,mixed> $schema
     * @return array<string,mixed>
     */
    private function addImportControlsToSchema(array $schema) : array
    {
        foreach ($schema['properties'] ?? [] as $name => $property) {
            $schema['properties'][$name] = $this->addImportControlsToSchema($property);
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = $this->addImportControlsToSchema($schema['items']);
        }
        foreach ($schema['anyOf'] ?? [] as $index => $variant) {
            $schema['anyOf'][$index] = $this->addImportControlsToSchema($variant);
        }
        $objectAlias = $schema['properties']['object_alias']['const'] ?? null;
        if (! is_string($objectAlias) || ! isset($schema['properties']['rows']['items']['properties'])) {
            return $schema;
        }
        $object = $this->getWorkbench()->model()->getObject($objectAlias);
        $rowSchema = &$schema['properties']['rows']['items'];
        $columns = array_keys($rowSchema['properties']);
        foreach ($rowSchema['properties'] as &$property) {
            $property = ['anyOf' => [$property, ['type' => 'null']]];
        }
        unset($property);
        $rowSchema['properties']['_write_columns'] = [
            'type' => ['array', 'null'],
            'items' => ['type' => 'string', 'enum' => array_values(array_diff($columns, [$object->getUidAttributeAlias()]))],
            'description' => 'Null for creation. For updates list exactly the changed columns; unselected fields are ignored even when null.'
        ];
        $timestampAliases = [];
        foreach ($object->getBehaviors()->getByPrototypeClass(TimeStampingBehavior::class) as $behavior) {
            if ($behavior->getCheckForConflictsOnUpdate() && $behavior->hasUpdatedOnAttribute()) {
                $timestampAliases[] = $behavior->getUpdatedOnAttribute()->getAliasWithRelationPath();
            }
        }
        $attributeSchema = ['type' => 'string'];
        if ($timestampAliases !== []) {
            $attributeSchema['enum'] = array_values(array_unique($timestampAliases));
        }
        $rowSchema['properties']['_expected_update'] = [
            'type' => 'array',
            'description' => 'Empty for creation. For updates copy the Update check entries from the component documentation without refreshing them after confirmation.',
            'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['attribute', 'value'],
                'properties' => ['attribute' => $attributeSchema, 'value' => ['type' => 'string']]
            ]
        ];
        $rowSchema['required'] = array_keys($rowSchema['properties']);
        unset($rowSchema);
        return $schema;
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