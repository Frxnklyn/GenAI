<?php

namespace axenox\GenAI\AI\Concepts;

use axenox\GenAI\Common\AbstractConcept;
use axenox\GenAI\Exceptions\AiConceptConfigurationError;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Templates\BracketHashStringTemplateRenderer;
use exface\Core\Templates\Placeholders\DataRowPlaceholders;

/**
 * Reads a data sheet and prints each row into the agent instructions using a template.
 * 
 * Define the columns and filters in `data_sheet` and reference the columns in `template`
 * using `[#~data:ATTRIBUTE_ALIAS#]`. The template is repeated for every returned row,
 * separated by a blank line. No matching rows produce empty output.
 * 
 * The caller resolves input placeholders such as `[#~input:UID#]` before creating this
 * concept. GenericAssistant and GenericSkill preserve `~data:` placeholders until
 * the matching data row is rendered. Keep the data sheet narrowly filtered and bounded.
 * 
 * ```json
 * {
 *   "instructions": "Current webservice:\n\n[#current_webservice#]",
 *   "concepts": {
 *     "current_webservice": {
 *          "alias": "axenox.GenAI.DataPrintoutConcept",
 *          "data_sheet": {
 *              "object_alias": "axenox.ETL.webservice",
 *              "filters": {
 *                  "operator": "AND",
 *                  "conditions": [
 *                      {"attribute_alias": "UID", "comparator": "==", "value": "[#~input:UID#]"}
 *                  ]
 *              },
 *              "columns": [
 *                  {"attribute_alias": "NAME"},
 *                  {"attribute_alias": "DESCRIPTION"}
 *             ]
 *          },
 *          "template": "## [#~data:NAME#]\n\n[#~data:DESCRIPTION#]"
 *      }
 *   }
 * }
 * 
 * ```
 */
class DataPrintoutConcept extends AbstractConcept
{
    private ?UxonObject $dataSheetUxon = null;
    
    private ?string $template = null;
    
    /**
     * {@inheritDoc}
     * @see AbstractConcept::getOutput()
     */
    protected function getOutput() : string
    {
        if ($this->dataSheetUxon === null) {
            throw new AiConceptConfigurationError($this, 'Missing required data_sheet configuration.');
        }
        if ($this->template === null) {
            throw new AiConceptConfigurationError($this, 'Missing required template configuration.');
        }
        $unresolved = StringDataType::findPlaceholders($this->dataSheetUxon->toJson());
        if (! empty($unresolved)) {
            throw new AiConceptConfigurationError(
                $this,
                'Resolve caller placeholders in data_sheet before rendering the concept: '
                . implode(', ', $unresolved)
            );
        }

        $dataSheet = DataSheetFactory::createFromUxon($this->getWorkbench(), $this->dataSheetUxon);
        $dataSheet->dataRead();
        $renderer = new BracketHashStringTemplateRenderer($this->getWorkbench());
        $rows = [];
        foreach (array_keys($dataSheet->getRows()) as $rowIndex) {
            $rowRenderer = $renderer->copy();
            $rowRenderer->addPlaceholder(new DataRowPlaceholders($dataSheet, $rowIndex, '~data:'));
            $rows[] = $rowRenderer->render($this->template);
        }
        return implode("\n\n", $rows);
    }

    /**
     * Defines the object, columns, filters, sorting and pagination of the data to print.
     * 
     * The caller must resolve input placeholders before the concept is created.
     * Include all columns used by the row template to avoid additional reads.
     * 
     * @uxon-property data_sheet
     * @uxon-type \exface\Core\CommonLogic\DataSheets\DataSheet
     * @uxon-template {"object_alias": "", "columns": [{"attribute_alias": ""}], "filters": {"operator": "AND","conditions":[{"expression": "","comparator": "=","value": ""}]}}
     * @uxon-required true
     * @uxon-placeholder ~data:
     * 
     * @param UxonObject $uxon
     * @return DataPrintoutConcept
     */
    protected function setDataSheet(UxonObject $uxon) : DataPrintoutConcept
    {
        $this->dataSheetUxon = $uxon;
        return $this;
    }

    /**
     * Text to repeat for each row, using formatted column values in `[#~data:ATTRIBUTE_ALIAS#]`.
     * 
     * Rows are separated by a blank line. Values are inserted as text without Markdown escaping.
     * 
     * @uxon-property template
     * @uxon-type string
     * @uxon-placeholder [#~data:ATTRIBUTE_ALIAS#]
     * @uxon-required true
     * 
     * @param string $template
     * @return DataPrintoutConcept
     */
    protected function setTemplate(string $template) : DataPrintoutConcept
    {
        $this->template = $template;
        return $this;
    }
}