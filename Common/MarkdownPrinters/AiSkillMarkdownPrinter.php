<?php
namespace axenox\GenAI\Common\MarkdownPrinters;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\DataTypes\PhpFilePathDataType;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Facades\MarkdownPrinterInterface;

/**
 * Describes a persisted AI skill based on its model data.
 * 
 * Skills cannot be instantiated without the agent, that uses them. This printer therefore works with
 * the model data loaded by `AiFactory::createSkillDataSheetFromSelector()`: it lists the configured
 * tools, nested skills and concepts, the agent versions using the skill, its instructions and its
 * redacted UXON configuration.
 */
class AiSkillMarkdownPrinter extends AbstractAiComponentMarkdownPrinter
{
    private DataSheetInterface $skillSheet;

    /**
     * @param DataSheetInterface $skillSheet Model data of exactly one `axenox.GenAI.AI_SKILL`
     * @param int $headingLevel
     */
    public function __construct(DataSheetInterface $skillSheet, int $headingLevel = 1)
    {
        if ($skillSheet->getMetaObject()->getAliasWithNamespace() !== 'axenox.GenAI.AI_SKILL' || $skillSheet->countRows() !== 1) {
            throw new InvalidArgumentException('AiSkillMarkdownPrinter requires exactly one row of axenox.GenAI.AI_SKILL');
        }
        parent::__construct($headingLevel);
        $this->skillSheet = $skillSheet;
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Facades\MarkdownInstancePrinterInterface::constructForInstance()
     */
    public static function constructForInstance(object $instance) : MarkdownPrinterInterface
    {
        if (! $instance instanceof DataSheetInterface) {
            throw new InvalidArgumentException('Cannot print ' . get_class($instance) . ' as an AI skill');
        }
        return new self($instance);
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Facades\MarkdownPrinterInterface::getMarkdown()
     */
    public function getMarkdown() : string
    {
        $row = $this->skillSheet->getRow(0);
        $configValue = $row['CONFIG_UXON'] ?? null;
        $config = $configValue === null || $configValue === '' ? new UxonObject() : UxonObject::fromAnything($configValue);

        $md = $this->buildHeading((string) ($row['NAME'] ?? $row['ALIAS_WITH_NS'])) . "\n\n";
        $md .= '- Alias: `' . ($row['ALIAS_WITH_NS'] ?? '') . '`' . "\n";
        $md .= '- UID: `' . ($row['UID'] ?? '') . '`' . "\n";
        $md .= $this->buildUpdateCheck($this->skillSheet);
        $md .= '- App: ' . (($row['APP__ALIAS'] ?? null) ? '`' . $row['APP__ALIAS'] . '`' : 'none (global skill)') . "\n";
        $md .= '- Prototype file: `' . ($row['PROTOTYPE_CLASS'] ?? '') . '`' . "\n";
        $md .= $this->buildPrototypeLine($this->findPrototypeClass((string) ($row['PROTOTYPE_CLASS'] ?? ''))) . "\n\n";
        if (($row['DESCRIPTION'] ?? null) !== null && trim($row['DESCRIPTION']) !== '') {
            $md .= $row['DESCRIPTION'] . "\n\n";
        }

        $md .= $this->buildSection('Used by agent versions', $this->buildUsageTable((string) ($row['UID'] ?? '')));
        $md .= $this->buildSection('Tools', $this->buildNamedItemsTable(
            $this->getConfigObject($config, 'tools'),
            'No tools configured directly in this skill.',
            fn(string $name, UxonObject $tool) => ['Description' => (string) $tool->getProperty('description')]
        ));
        $md .= $this->buildSection('Nested skills', $this->buildNamedItemsTable($this->getConfigObject($config, 'skills'), 'No nested skills.'));
        $md .= $this->buildSection('Concepts', $this->buildNamedItemsTable($this->getConfigObject($config, 'concepts'), 'No concepts configured.'));
        $md .= $this->buildSection('Instructions', $this->buildInstructions($row['INSTRUCTIONS'] ?? null));
        $md .= $this->buildSection('UXON configuration', $this->buildUxonConfig($config));
        return rtrim($md) . "\n";
    }

    /**
     * Lists the agent versions, that have the skill assigned.
     * 
     * @param string $skillUid
     * @return string
     */
    protected function buildUsageTable(string $skillUid) : string
    {
        $sheet = DataSheetFactory::createFromObjectIdOrAlias($this->skillSheet->getWorkbench(), 'axenox.GenAI.AI_AGENT_VERSION_SKILL');
        $sheet->getColumns()->addMultiple([
            'AI_AGENT_VERSION__AI_AGENT__ALIAS_WITH_NS',
            'AI_AGENT_VERSION__VERSION',
            'AI_AGENT_VERSION'
        ]);
        $sheet->getFilters()->addConditionFromString('AI_SKILL', $skillUid, ComparatorDataType::EQUALS);
        $sheet->dataRead();

        $rows = [];
        foreach ($sheet->getRows() as $row) {
            $rows[] = [
                'Agent' => $row['AI_AGENT_VERSION__AI_AGENT__ALIAS_WITH_NS'],
                'Version' => '[' . $row['AI_AGENT_VERSION__VERSION'] . '](' . $this->buildComponentDocsUrl('ai_agent_version', (string) $row['AI_AGENT_VERSION']) . ')',
                'Version UID' => $row['AI_AGENT_VERSION']
            ];
        }
        return $rows === [] ? 'Not assigned to any agent version.' : $this->buildTable($rows);
    }

    /**
     * @param UxonObject $config
     * @param string $property
     * @return UxonObject|null
     */
    protected function getConfigObject(UxonObject $config, string $property) : ?UxonObject
    {
        $value = $config->getProperty($property);
        return $value instanceof UxonObject ? $value : null;
    }

    /**
     * Resolves the PHP class of the prototype file or returns NULL if it cannot be found.
     * 
     * @param string $prototypePath
     * @return string|null
     */
    protected function findPrototypeClass(string $prototypePath) : ?string
    {
        if ($prototypePath === '') {
            return null;
        }
        try {
            return PhpFilePathDataType::findClassInFile(
                $this->skillSheet->getWorkbench()->filemanager()->getPathToVendorFolder() . DIRECTORY_SEPARATOR . $prototypePath
            );
        } catch (\Throwable $e) {
            return null;
        }
    }
}
