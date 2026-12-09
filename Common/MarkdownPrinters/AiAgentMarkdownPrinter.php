<?php
namespace axenox\GenAI\Common\MarkdownPrinters;

use axenox\GenAI\Interfaces\AiAgentInterface;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\DataTypes\SortingDirectionsDataType;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\Facades\MarkdownPrinterInterface;

/**
 * Describes an AI agent (or another AI task handler) in the version selected by its selector.
 * 
 * Prints all versions of the agent with their UIDs, the skills, tools and concepts of the selected version,
 * its instructions and its redacted UXON configuration. Tools are listed as available at runtime, including
 * those contributed by skills - the `Source` column tells, if a tool is configured directly in the agent.
 * Tools contributed by concepts are only known while handling a prompt and are not listed.
 */
class AiAgentMarkdownPrinter extends AbstractAiComponentMarkdownPrinter
{
    private AiTaskHandlerInterface $handler;

    /**
     * @param AiTaskHandlerInterface $handler
     * @param int $headingLevel
     */
    public function __construct(AiTaskHandlerInterface $handler, int $headingLevel = 1)
    {
        parent::__construct($headingLevel);
        $this->handler = $handler;
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Facades\MarkdownInstancePrinterInterface::constructForInstance()
     */
    public static function constructForInstance(object $instance) : MarkdownPrinterInterface
    {
        if (! $instance instanceof AiTaskHandlerInterface) {
            throw new InvalidArgumentException('Cannot print ' . get_class($instance) . ' as an AI agent');
        }
        return new self($instance);
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Facades\MarkdownPrinterInterface::getMarkdown()
     */
    public function getMarkdown() : string
    {
        $handler = $this->handler;
        $config = ($handler->exportUxonObject() ?? new UxonObject())->copy();
        $instructions = $config->getProperty('instructions');
        $skills = $config->getProperty('skills');
        // Name, alias, instructions and skills come from the model and are printed separately
        foreach (['name', 'alias', 'instructions', 'skills'] as $property) {
            $config->unsetProperty($property);
        }
        $aliasWithNs = $handler->getSelector()->getAliasWithNamespace();
        $version = $handler->getVersion();

        $agentSheet = DataSheetFactory::createFromObjectIdOrAlias($handler->getWorkbench(), 'axenox.GenAI.AI_AGENT');
        $agentSheet->getColumns()->addFromSystemAttributes();
        $agentSheet->getColumns()->addMultiple(['NAME']);
        $agentSheet->getFilters()->addConditionFromString('UID', $handler->getUid(), ComparatorDataType::EQUALS);
        $agentSheet->dataRead();
        if ($agentSheet->countRows() !== 1) {
            throw new InvalidArgumentException('Cannot read the agent snapshot for documentation.');
        }
        $md = $this->buildHeading($agentSheet->getCellValue('NAME', 0)) . "\n\n";
        $md .= '- Alias: `' . $aliasWithNs . '`' . "\n";
        $md .= '- UID: `' . $handler->getUid() . '`' . "\n";
        $md .= $this->buildUpdateCheck($agentSheet);
        $md .= '- Selected version: `' . $version . '`' . "\n";
        $md .= $this->buildPrototypeLine(get_class($handler)) . "\n\n";

        $md .= $this->buildSection('Versions', $this->buildVersionsTable($aliasWithNs, $version));
        $md .= $this->buildSection(
            'Skills of version ' . $version,
            $this->buildNamedItemsTable($skills instanceof UxonObject ? $skills : null, 'No skills assigned.')
        );
        $md .= $this->buildSection('Tools of version ' . $version, $this->buildToolsTable($config));
        if ($handler instanceof AiAgentInterface) {
            $md .= $this->buildSection(
                'Concepts of version ' . $version,
                $this->buildNamedItemsTable($handler->getRawConcepts(), 'No concepts configured.')
            );
        }
        $md .= $this->buildSection('Instructions of version ' . $version, $this->buildInstructions($instructions));
        $md .= $this->buildSection('UXON configuration of version ' . $version, $this->buildUxonConfig($config));
        return rtrim($md) . "\n";
    }

    /**
     * Lists all versions of the agent, so subsequent operations can reference them by UID.
     * 
     * @param string $aliasWithNs
     * @param string $selectedVersion
     * @return string
     */
    protected function buildVersionsTable(string $aliasWithNs, string $selectedVersion) : string
    {
        $sheet = DataSheetFactory::createFromObjectIdOrAlias($this->handler->getWorkbench(), 'axenox.GenAI.AI_AGENT_VERSION');
        $sheet->getColumns()->addMultiple(['UID', 'VERSION', 'ENABLED_FLAG', 'PROTOTYPE_CLASS', 'DESCRIPTION']);
        $sheet->getFilters()->addConditionFromString('AI_AGENT__ALIAS_WITH_NS', $aliasWithNs, ComparatorDataType::EQUALS);
        $sheet->getSorters()->addFromString('VERSION', SortingDirectionsDataType::DESC);
        $sheet->dataRead();

        $rows = [];
        foreach ($sheet->getRows() as $row) {
            $rows[] = [
                'Version' => '[' . $row['VERSION'] . '](' . $this->buildComponentDocsUrl('ai_agent_version', (string) $row['UID']) . ')' . ((string) $row['VERSION'] === $selectedVersion ? ' (selected)' : ''),
                'UID' => $row['UID'],
                'Enabled' => (bool) $row['ENABLED_FLAG'],
                'Prototype' => $row['PROTOTYPE_CLASS'],
                'Description' => $row['DESCRIPTION']
            ];
        }
        return $rows === [] ? 'No versions found.' : $this->buildTable($rows);
    }

    /**
     * Lists the tools available at runtime and tells, whether they are configured in the agent or come from a skill.
     * 
     * @param UxonObject $config
     * @return string
     */
    protected function buildToolsTable(UxonObject $config) : string
    {
        $ownTools = $config->getProperty('tools');
        $ownToolNames = $ownTools instanceof UxonObject ? $ownTools->getPropertyNames() : [];
        try {
            $tools = $this->handler->getTools();
        } catch (\Throwable $e) {
            return 'Tools could not be loaded: ' . $e->getMessage();
        }
        if ($tools === []) {
            return 'No tools available.';
        }
        $rows = [];
        foreach ($tools as $tool) {
            $rows[] = [
                'Name' => $tool->getName(),
                'Prototype' => $tool->getAliasWithNamespace(),
                'Source' => in_array($tool->getName(), $ownToolNames, true) ? 'agent' : 'skill',
                'Description' => $tool->getDescription()
            ];
        }
        return $this->buildTable($rows);
    }
}
