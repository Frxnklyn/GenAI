<?php

namespace axenox\GenAI\AI\Traits;

use axenox\GenAI\Common\AbstractAiTool;
use axenox\GenAI\Interfaces\AiToolInterface;
use exface\Core\CommonLogic\Actions\ServiceParameter;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\StringDataType;

/**
 * Provides search arguments that accept text and numbers by default.
 */
trait SearchToolTrait
{
    private const SEARCH_QUERY_JSON_SCHEMA = '{"type":["string","number"]}';

    /**
     * Creates a search argument that accepts text and numbers.
     */
    protected static function createSearchQueryParameter(AiToolInterface $tool, string $name) : ServiceParameter
    {
        $parameter = new ServiceParameter($tool);
        $parameter->setName($name);
        $parameter->setCustomProperties(new UxonObject(['json_schema' => self::SEARCH_QUERY_JSON_SCHEMA]));
        return $parameter;
    }

    /**
     * Configure tool arguments. A custom search data type replaces the default text-or-number schema.
     *
     * @uxon-property arguments
     * @uxon-type \exface\Core\CommonLogic\Actions\ServiceParameter[]
     * @uxon-template [{"name": "", "description": ""}]
     *
     * {@inheritDoc}
     * @see AbstractAiTool::setArguments()
     */
    protected function setArguments(UxonObject $arrayOfServiceParams) : AiToolInterface
    {
        parent::setArguments($arrayOfServiceParams);
        $parameters = $this->getArguments();
        foreach ($arrayOfServiceParams as $index => $uxon) {
            $parameter = $parameters[$index] ?? null;
            if ($parameter?->getCustomProperty('json_schema') !== self::SEARCH_QUERY_JSON_SCHEMA) {
                continue;
            }
            $properties = [];
            foreach ($uxon as $name => $value) {
                $properties[strtolower(StringDataType::convertCaseUnderscoreToPascal($name))] = true;
            }
            if (isset($properties['datatype']) && ! isset($properties['customproperties'])) {
                $parameter->getCustomProperties()->unsetProperty('json_schema');
            }
        }
        return $this;
    }

    /**
     * Converts a search value to text without rounding decimals to PHP's string-cast precision.
     */
    protected function stringifySearchQuery(string|int|float|bool|null $query) : string
    {
        return is_float($query) ? json_encode($query, JSON_THROW_ON_ERROR) : (string) $query;
    }
}
