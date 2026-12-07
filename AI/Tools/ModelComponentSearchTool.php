<?php
namespace axenox\GenAI\AI\Tools;

use axenox\GenAI\AI\Traits\SearchToolTrait;
use axenox\GenAI\Common\AbstractAiTool;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use axenox\GenAI\Interfaces\AiToolInterface;
use axenox\GenAI\Interfaces\AiToolResultInterface;
use exface\Core\DataTypes\JsonDataType;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Searches installed component keys and returns their complete registry metadata as JSON.
 * 
 * Use this tool to discover component types and their registered model objects,
 * prototype folders, selectors and documentation. The search matches literal
 * substrings of component keys without case sensitivity. An omitted, empty or
 * whitespace-only query returns every component in the installation's combined registry.
 * It does not search component names, descriptions, model records or PHP prototypes.
 * 
 * ```json
 * {
 *     "alias": "axenox.GenAI.ModelComponentSearchTool",
 *     "name": "SearchComponents"
 * }
 * 
 * ```
 * 
 * @author GitHub Copilot
 */
class ModelComponentSearchTool extends AbstractAiTool
{
    use SearchToolTrait;

    public const ARG_SEARCH_QUERY = 'search_query';

    /**
     * {@inheritDoc}
     * @see AiToolInterface::invoke()
     */
    public function invoke(AiTaskHandlerInterface $agent, TaskInterface $prompt, array $arguments): AiToolResultInterface
    {
        $query = $arguments[0] ?? '';
        if (! is_scalar($query)) {
            throw new AiToolRuntimeError($this, $prompt, 'Argument search_query must be text or a number.');
        }
        $query = trim($this->stringifySearchQuery($query));
        $registry = $this->getWorkbench()->getComponentRegistry();
        $components = [];
        foreach ($registry->getComponentKeys() as $key) {
            if ($query === '' || mb_stripos($key, $query) !== false) {
                $components[$key] = (object) $registry->getComponentModel($key);
            }
        }

        return new AiToolResultString(
            $this->getWorkbench(),
            JsonDataType::encodeJson((object) $components, true),
            $this->getReturnDataType()
        );
    }

    /**
     * {@inheritDoc}
     * @see AbstractAiTool::getArgumentsTemplates()
     */
    protected static function getArgumentsTemplates(WorkbenchInterface $workbench): array
    {
        $self = new self($workbench);
        return [
            self::createSearchQueryParameter($self, self::ARG_SEARCH_QUERY)
                ->setDescription('Case-insensitive literal substring of a component key. Empty returns the entire registry.')
                ->setRequired(false)
                ->setDefaultValue('')
                ->setExamples(['ai_', 'object', ''])
        ];
    }

    /**
     * {@inheritDoc}
     * @see AiToolInterface::getReturnDataType()
     */
    public function getReturnDataType(): DataTypeInterface
    {
        return DataTypeFactory::createFromPrototype($this->getWorkbench(), JsonDataType::class);
    }
}
