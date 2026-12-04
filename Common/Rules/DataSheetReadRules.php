<?php
namespace axenox\GenAI\Common\Rules;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\JsonSchemaDataType;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;

/**
 * Shares DataSheet read schemas, input preparation and model-facing usage rules.
 */
class DataSheetReadRules
{
    public const DEFAULT_LIMIT = 100;
    public const MAX_LIMIT = 1000;

    private const NULLABLE_PROPERTIES = ['filters', 'sorters', 'aggregators', 'rows_limit'];

    /**
     * Treats unused nullable query options as omitted without changing the caller's input.
     * 
     * @param mixed $input
     * @return DataSheetInterface|UxonObject
     */
    public static function normalizeInput(mixed $input): DataSheetInterface|UxonObject
    {
        if ($input instanceof DataSheetInterface) {
            return $input;
        }
        $uxon = UxonObject::fromAnything($input);
        foreach (self::NULLABLE_PROPERTIES as $property) {
            if ($uxon->getProperty($property) === null) {
                $uxon->unsetProperty($property);
            }
        }
        return $uxon;
    }

    /**
     * Adds default and system columns and applies read limits before accessing data.
     * 
     * @param DataSheetInterface $sheet
     * @return void
     */
    public static function prepareSheet(DataSheetInterface $sheet): void
    {
        if ($sheet->getColumns()->isEmpty()) {
            foreach ($sheet->getMetaObject()->getAttributes()->getReadable() as $attribute) {
                $sheet->getColumns()->addFromAttribute($attribute);
            }
        }
        if (! $sheet->hasAggregations() && ! $sheet->hasAggregateAll()) {
            foreach ($sheet->getMetaObject()->getAttributes()->getSystem() as $attribute) {
                if (! $sheet->getColumns()->getByAttribute($attribute)) {
                    $sheet->getColumns()->addFromAttribute($attribute);
                }
            }
        }
        $limit = $sheet->getRowsLimit();
        if ($limit === null) {
            $sheet->setRowsLimit(self::DEFAULT_LIMIT);
        } elseif ($limit > self::MAX_LIMIT) {
            $sheet->setRowsLimit(self::MAX_LIMIT);
        }
    }

    /**
     * Returns the common alias, query, system-column and row-limit instructions.
     * 
     * @return string
     */
    public static function getRules(): string
    {
        return implode("\n", [
            '- Verify object and attribute aliases against the object metadata before querying; never guess aliases.',
            '- `columns[].expression` and every filter condition\'s `expression`, including nested filter groups, MUST be valid attribute aliases for `object_alias`, including valid relation paths. Do not use display labels or raw SQL.',
            '- Choose filter comparators from the enum in the argument schema. For strings, `=` means case-insensitive contains and `==` means exact equality; `[` means IN, not contains. Supply condition values as strings.',
            '- Read only the columns and rows needed. The default row limit is ' . self::DEFAULT_LIMIT . '; explicit limits above ' . self::MAX_LIMIT . ' are capped at ' . self::MAX_LIMIT . '.',
            '- Non-aggregated reads automatically include system columns, such as UIDs and concurrency timestamps, even when not requested. Preserve original concurrency values for later updates. System columns are not automatically requested for grouped or aggregate-all queries.'
        ]);
    }

    /**
     * Builds the shared DataSheet query schema, optionally requiring all strict-schema fields.
     * 
     * @param bool $requireAllProperties
     * @return array<string,mixed>
     */
    public static function getSchema(bool $requireAllProperties = true): array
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
                'rows_limit' => ['type' => 'integer', 'description' => 'Maximum number of rows to return'],
                'rows_offset' => [
                    'type' => 'integer',
                    'description' => 'Number of rows to skip (for pagination). Defaults to 0.',
                    'minimum' => 0
                ]
            ]
        ];
        foreach (self::NULLABLE_PROPERTIES as $property) {
            $schema['properties'][$property] = ['anyOf' => [$schema['properties'][$property], ['type' => 'null']]];
        }
        if ($requireAllProperties) {
            $schema['required'] = array_keys($schema['properties']);
        }
        return $schema;
    }
}
