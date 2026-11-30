<?php
namespace axenox\GenAI\AI\Tools;

use axenox\GenAI\AI\Traits\SearchToolTrait;
use axenox\GenAI\Common\AbstractAiTool;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Exceptions\AiToolRuntimeWarning;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use axenox\GenAI\Interfaces\AiToolResultInterface;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Searches a configured object by its first configured attribute.
 *
 * The `data_sheet` configuration defines the object to search, additional
 * filters and the attributes returned as a compact Markdown table. Its first
 * column is used as the search attribute.
 * 
 * ```json
 * {"alias": "axenox.GenAI.ModelObjectSearchTool", "data_sheet": {"object_alias": "exface.Core.OBJECT", "columns": [{"attribute_alias": "ALIAS"}]}}
 * 
 * ```
 * 
 * @author GitHub Copilot
 */
class ModelObjectSearchTool extends AbstractAiTool
{
    use SearchToolTrait;

    public const ARG_OBJECT_NAME = 'object_name';

    /**
     * Default columns returned for object search results.
     */
    private const DEFAULT_RESULT_COLUMNS = [
        'NAME',
        'UID',
        'ALIAS',
        'ALIAS_WITH_NS',
        'LABEL',
        'SHORT_DESCRIPTION',
        'APP',
        'READABLE_FLAG',
        'WRITABLE_FLAG',
        'DATA_SOURCE',
        'PARENT_OBJECT',
        'HAS_DEFAULT_EDITOR',
        'INHERIT_DATA_SOURCE_BASE_OBJECT'
    ];

    private ?UxonObject $dataSheetUxon = null;

    /**
     * {@inheritDoc}
     * @see \axenox\GenAI\Interfaces\AiToolInterface::invoke()
     */
    public function invoke(AiTaskHandlerInterface $agent, TaskInterface $prompt, array $arguments): AiToolResultInterface
    {
        $objectName = trim($this->stringifySearchQuery($arguments[0]));
        if ($objectName === '') {
            throw new AiToolRuntimeError($this, $prompt, 'Missing required argument: object_name');
        }

        try {
            $ds = $this->createConfiguredDataSheet();
            $filterAttribute = $this->getSearchAttribute($ds);
            $ds->getFilters()->addConditionFromString($filterAttribute, $objectName, ComparatorDataType::IS);
            if ($ds->getRowsLimit() === null || $ds->getRowsLimit() > 100) {
                $ds->setRowsLimit(100);
            }
            $ds->dataRead();
        } catch (\Throwable $e) {
            throw new AiToolRuntimeError($this, $prompt, 'Failed to read objects: ' . $e->getMessage(), null, $e);
        }

        $rows = $ds->getRows();
        if (empty($rows)) {
            $msg = 'No objects found for object_name "' . $objectName . '".';
            $warning = new AiToolRuntimeWarning($this, $prompt, $msg);
            return new AiToolResultString($this->getWorkbench(), $msg, $this->getReturnDataType(), [], [$warning]);
        }

        $resultColumns = [];
        foreach ($ds->getColumns() as $column) {
            $resultColumns[] = $column->getName();
        }
        $table = MarkdownDataType::buildMarkdownTableFromArray($rows, $resultColumns);
        $result = <<<MD
# Object search result

    Filter: `{$filterAttribute} IS "{$objectName}"`

{$table}
MD;

        return new AiToolResultString($this->getWorkbench(), $result, $this->getReturnDataType());
    }

    /**
     * {@inheritDoc}
     * @see \axenox\GenAI\Common\AbstractAiTool::getArgumentsTemplates()
     */
    protected static function getArgumentsTemplates(WorkbenchInterface $workbench): array
    {
        $self = new self($workbench);

        return [
            self::createSearchQueryParameter($self, self::ARG_OBJECT_NAME)
                ->setDescription('Text or number matched exactly against the first configured DataSheet attribute.')
                ->setRequired(true)
                ->setExamples([
                    'User',
                    'Role',
                    'Page'
                ])
        ];
    }

    /**
     * DataSheet configuration used to search and render model objects.
     * 
     * The configured object and columns are imported by the standard DataSheet
     * prototype. The first column is used as search attribute and reads are
     * limited to 100 rows.
     * 
     * @uxon-property data_sheet
     * @uxon-type \exface\Core\CommonLogic\DataSheets\DataSheet
      * @uxon-template {"object_alias":"exface.Core.OBJECT","columns":[{"attribute_alias":"NAME"},{"attribute_alias":"UID"},{"attribute_alias":"ALIAS_WITH_NS"},{"attribute_alias":"APP"},{"attribute_alias":"DATA_SOURCE"}]}
     * 
     * @param UxonObject $dataSheetUxon
     * @return ModelObjectSearchTool
     */
    protected function setDataSheet(UxonObject $dataSheetUxon): ModelObjectSearchTool
    {
        $this->dataSheetUxon = $dataSheetUxon;
        return $this;
    }

    /**
     * @return UxonObject
     */
    protected function getDataSheet(): UxonObject
    {
        if ($this->dataSheetUxon === null) {
            $columns = [];
            foreach (self::DEFAULT_RESULT_COLUMNS as $column) {
                $columns[] = ['attribute_alias' => $column];
            }
            $this->dataSheetUxon = new UxonObject([
                'object_alias' => 'exface.Core.OBJECT',
                'columns' => $columns
            ]);
        }

        return $this->dataSheetUxon;
    }

    /**
     * Creates the effective DataSheet used by the search and tool introduction.
     * 
     * @return DataSheetInterface
     */
    private function createConfiguredDataSheet(): DataSheetInterface
    {
        $dataSheet = DataSheetFactory::createFromUxon($this->getWorkbench(), $this->getDataSheet());
        if ($dataSheet->getColumns()->isEmpty()) {
            $dataSheet->getColumns()->addMultiple(self::DEFAULT_RESULT_COLUMNS);
        }

        return $dataSheet;
    }

    /**
     * Returns the expression of the first configured column used for filtering.
     * 
     * @param DataSheetInterface|null $dataSheet
     * @return string
     * 
     * @throws \LogicException
     */
    protected function getSearchAttribute(?DataSheetInterface $dataSheet = null): string
    {
        $dataSheet = $dataSheet ?? $this->createConfiguredDataSheet();
        foreach ($dataSheet->getColumns() as $column) {
            return $column->getExpressionObj()->__toString();
        }

        throw new \LogicException('The search DataSheet must contain at least one column.');
    }

    /**
     * {@inheritDoc}
     * @see \axenox\GenAI\Interfaces\AiToolInterface::getRules()
     */
    public function getRules(): ?string
    {
        $dataSheet = $this->createConfiguredDataSheet();
        $filterAttribute = $this->getSearchAttribute($dataSheet);
        $resultAttributes = [];
        foreach ($dataSheet->getColumns() as $column) {
            $resultAttributes[] = '`' . $column->getExpressionObj()->__toString() . '`';
        }

        return implode("\n", [
            '- Searches object `' . $dataSheet->getMetaObject()->getAliasWithNamespace() . '`.',
            '- Uses the first configured attribute `' . $filterAttribute . '` as the search attribute.',
            '- Matches the value of argument `' . self::ARG_OBJECT_NAME . '` exactly against that attribute.',
            '- Returns these configured attributes or expressions: ' . implode(', ', $resultAttributes) . '.',
            '- Also applies filters configured in `data_sheet` and returns at most 100 rows.'
        ]);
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