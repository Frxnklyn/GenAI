<?php
namespace axenox\GenAI\Common\MarkdownPrinters;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Facades\MarkdownPrinterInterface;

class AiAgentVersionMarkdownPrinter extends AbstractAiComponentMarkdownPrinter
{
    private DataSheetInterface $versionSheet;

    public function __construct(DataSheetInterface $versionSheet, int $headingLevel = 1)
    {
        if ($versionSheet->getMetaObject()->getAliasWithNamespace() !== 'axenox.GenAI.AI_AGENT_VERSION' || $versionSheet->countRows() !== 1) {
            throw new InvalidArgumentException('AiAgentVersionMarkdownPrinter requires exactly one row of axenox.GenAI.AI_AGENT_VERSION');
        }
        parent::__construct($headingLevel);
        $this->versionSheet = $versionSheet;
    }

    public static function constructForInstance(object $instance) : MarkdownPrinterInterface
    {
        if (! $instance instanceof DataSheetInterface) {
            throw new InvalidArgumentException('Cannot print ' . get_class($instance) . ' as an AI agent version');
        }
        return new self($instance);
    }

    public function getMarkdown() : string
    {
        $row = $this->versionSheet->getRow(0);
        $alias = (string) $row['AI_AGENT__ALIAS_WITH_NS'];
        $configValue = $row['CONFIG_UXON'] ?? null;
        $config = $configValue === null || $configValue === '' ? new UxonObject() : UxonObject::fromAnything($configValue);
        $md = $this->buildHeading($row['AI_AGENT__NAME'] . ' ' . $row['VERSION']) . "\n\n";
        $md .= '- Agent: [' . $alias . '](' . $this->buildComponentDocsUrl('ai_agent', $alias) . ")\n";
        $md .= '- Version: `' . $row['VERSION'] . "`\n";
        $md .= '- UID: `' . $row['UID'] . "`\n";
        $md .= $this->buildUpdateCheck($this->versionSheet);
        $md .= '- Enabled: ' . ((bool) $row['ENABLED_FLAG'] ? 'yes' : 'no') . "\n";
        $md .= '- Prototype file: `' . ($row['PROTOTYPE_CLASS'] ?? '') . "`\n";
        $md .= '- Default connection UID: `' . ($row['DATA_CONNECTION_DEFAULT'] ?? '') . "`\n\n";
        if (trim((string) ($row['DESCRIPTION'] ?? '')) !== '') {
            $md .= $row['DESCRIPTION'] . "\n\n";
        }
        $md .= $this->buildSection('Assigned skills', $this->buildSkillsTable((string) $row['UID']));
        $md .= $this->buildSection('Instructions', $this->buildInstructions($row['INSTRUCTIONS'] ?? null));
        $md .= $this->buildSection('UXON configuration', $this->buildUxonConfig($config));
        return rtrim($md) . "\n";
    }

    private function buildSkillsTable(string $versionUid) : string
    {
        $sheet = DataSheetFactory::createFromObjectIdOrAlias($this->versionSheet->getWorkbench(), 'axenox.GenAI.AI_AGENT_VERSION_SKILL');
        $sheet->getColumns()->addMultiple(['UID', 'AI_SKILL', 'AI_SKILL__ALIAS_WITH_NS', 'AI_SKILL__NAME']);
        $sheet->getFilters()->addConditionFromString('AI_AGENT_VERSION', $versionUid, ComparatorDataType::EQUALS);
        $sheet->dataRead();
        $rows = [];
        foreach ($sheet->getRows() as $row) {
            $alias = (string) $row['AI_SKILL__ALIAS_WITH_NS'];
            $rows[] = [
                'Skill' => '[' . $row['AI_SKILL__NAME'] . '](' . $this->buildComponentDocsUrl('ai_skill', $alias) . ')',
                'Skill UID' => $row['AI_SKILL'],
                'Assignment UID' => $row['UID']
            ];
        }
        return $rows === [] ? 'No skills assigned.' : $this->buildTable($rows);
    }
}
