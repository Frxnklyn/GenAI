<?php
namespace axenox\GenAI\AI\Tools;

use axenox\GenAI\AI\Traits\ComponentRestrictionToolTrait;
use axenox\GenAI\Common\AbstractAiTool;
use axenox\GenAI\Common\AiToolResultString;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Exceptions\AiToolRuntimeWarning;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use axenox\GenAI\Interfaces\AiToolResultInterface;
use exface\Core\CommonLogic\Actions\ServiceParameter;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\DataTypes\ModelComponentDataType;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\Exceptions\NotFoundExceptionInterface;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Interfaces\WorkbenchInterface;

/**
 * Get detailed information about any model component: object, action, page, etc.
 * 
 * ```json
 * {"alias": "axenox.GenAI.ModelComponentInfoTool"}
 * 
 * ```
 * 
 * Use `allowed_apps` or `allowed_components` to limit the component types the tool may describe:
 * 
 * ```json
 * {"alias": "axenox.GenAI.ModelComponentInfoTool", "allowed_apps": ["axenox.GenAI"]}
 * 
 * ```
 * 
 * @author GitHub Copilot
 */
class ModelComponentInfoTool extends AbstractAiTool
{
    use ComponentRestrictionToolTrait;

    const ARG_COMPONENT = 'component';
    const ARG_SELECTOR = 'selector';

    /**
     * Executes the configured tool and returns its typed outcome.
     * 
     * @throws AiToolRuntimeWarning
     * @throws AiToolRuntimeError if the component type is not allowed
     * @param AiTaskHandlerInterface $agent
     * @param TaskInterface $prompt
     * @param array<array-key,mixed> $arguments
     * @return AiToolResultInterface
     */
    public function invoke(AiTaskHandlerInterface $agent, TaskInterface $prompt, array $arguments): AiToolResultInterface
    {
        list($component, $selector) = $arguments;
        $component = trim(mb_strtolower($component));
        $this->assertComponentAllowed($component, $prompt);
        
        $registry = $this->getWorkbench()->getComponentRegistry();
        try {
            $markdown = $registry->getDocsForSelector($component, $selector);
        } catch (NotFoundExceptionInterface $error) {
            $warning = new AiToolRuntimeWarning($this, $prompt, $error->getMessage(), null, $error);
            $warning->setLogLevel(LoggerInterface::WARNING);
            throw $warning;
        }
        if ($markdown === null) {
            throw new AiToolRuntimeWarning($this, $prompt, 'No documentation found for component ' . $component . ' with selector ' . $selector);
        }
        
        return new AiToolResultString($this->getWorkbench(), $markdown, $this->getReturnDataType());
    }

    /**
     * Returns the arguments with the component enum limited to the allowed component types.
     * 
     * {@inheritDoc}
     * @see AbstractAiTool::getArguments()
     */
    public function getArguments(): array
    {
        return $this->restrictComponentArgument(parent::getArguments(), self::ARG_COMPONENT);
    }

    /**
     * Builds the default argument definitions for this tool.
     * 
     * @param WorkbenchInterface $workbench
     * @return array<array-key,mixed>
     */
    protected static function getArgumentsTemplates(WorkbenchInterface $workbench): array
    {
        $self = new self($workbench);
        return [
            (new ServiceParameter($self))
                ->setName(self::ARG_COMPONENT)
                ->setDescription('Component type (e.g. `action`) or the corresponding')
                ->setDataType(new UxonObject([
                    'alias' => ModelComponentDataType::class
                ])),
            (new ServiceParameter($self))
                ->setName(self::ARG_SELECTOR)
                ->setDescription('Component selector to describe - typically the alias of the component with an app namespace if available')
                ->setExamples([
                    'exface.Core.MESSAGE',
                    'exface.Core.ReadData'
                ])
        ];
    }

    /**
     * {@inheritDoc}
     * @see AiToolInterface::getReturnDataType()
     */
    public function getReturnDataType(): DataTypeInterface
    {
        return DataTypeFactory::createFromPrototype($this->getWorkbench(), MarkdownDataType::class);
    }
}