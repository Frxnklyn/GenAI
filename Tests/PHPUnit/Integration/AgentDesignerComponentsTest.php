<?php
namespace axenox\GenAI\Tests\PHPUnit\Integration;

use axenox\GenAI\AI\Tools\CallActionTool;
use axenox\GenAI\AI\Tools\ModelComponentInfoTool;
use axenox\GenAI\AI\Tools\ModelComponentImportTool;
use axenox\GenAI\Common\Mcp\McpWorkbenchScope;
use axenox\GenAI\Common\Selectors\AiAgentSelector;
use axenox\GenAI\Factories\AiFactory;
use axenox\GenAI\Exceptions\AiAgentNotFoundError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\CommonLogic\ComponentRegistry;
use exface\Core\CommonLogic\Tasks\GenericTask;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Behaviors\TimeStampingBehavior;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\Exceptions\DataTypes\DataTypeValidationError;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Facades\DocsFacade;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\FacadeFactory;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;
use JsonSchema\Validator;

class AgentDesignerComponentsTest extends TestCase
{
    public function testVersionNavigationAndExactSkillDisconnect() : void
    {
        if (getenv('GENAI_TEST_DESIGNER_COMPONENTS') !== '1') {
            self::markTestSkipped('Set GENAI_TEST_DESIGNER_COMPONENTS=1 for isolated database fixtures.');
        }
        $errorHandler = set_error_handler(static fn() => false);
        restore_error_handler();
        $exceptionHandler = set_exception_handler(static function (\Throwable $error) : void {});
        restore_exception_handler();
        $workbench = McpWorkbenchScope::start();
        $agentUid = null;
        $versionUid = null;
        $skillUids = [];
        $assignmentUids = [];
        try {
            $registry = $workbench->getComponentRegistry();
            $property = new \ReflectionProperty(ComponentRegistry::class, 'config');
            $config = $property->getValue($registry);
            $fragment = json_decode(file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'Config' . DIRECTORY_SEPARATOR . 'ComponentRegistry.config.json'), true, 512, JSON_THROW_ON_ERROR);
            foreach (['ai_agent', 'ai_agent_version', 'ai_skill'] as $component) {
                $config[$component] = $fragment[$component];
            }
            $property->setValue($registry, $config);

            $suffix = bin2hex(random_bytes(6));
            $alias = 'designer_test_' . $suffix;
            $appUid = $workbench->getApp('axenox.GenAI')->getUid();
            $import = new ModelComponentImportTool($workbench, new UxonObject([
                'name' => 'SaveComponents', 'allowed_components' => ['ai_agent', 'ai_agent_version', 'ai_skill']
            ]));
            $handler = $this->createStub(AiTaskHandlerInterface::class);
            $prompt = new GenericTask($workbench);
            $result = $import->invoke($handler, $prompt, [[
                'object_alias' => 'axenox.GenAI.AI_AGENT',
                'rows' => [['UID' => null, 'NAME' => 'Designer test ' . $suffix, 'ALIAS' => $alias, 'APP' => $appUid,
                    '_write_columns' => null, '_expected_update' => []]]
            ]]);
            $agents = $this->readRows($workbench, 'axenox.GenAI.AI_AGENT', 'ALIAS', $alias, ['UID']);
            if ($agents !== []) {
                $agentUid = $agents[0]['UID'];
            }
            self::assertFalse($result->isFailed(), $result->getValue());
            self::assertCount(1, $agents);
            $versions = $this->readRows($workbench, 'axenox.GenAI.AI_AGENT_VERSION', 'AI_AGENT', $agentUid, ['UID', 'VERSION', 'MODIFIED_ON']);
            self::assertCount(1, $versions);
            $versionUid = $versions[0]['UID'];
            $version = $versions[0]['VERSION'];
            $result = $import->invoke($handler, $prompt, [[
                'object_alias' => 'axenox.GenAI.AI_AGENT_VERSION',
                'rows' => [[
                    'UID' => $versionUid,
                    '_write_columns' => ['PROTOTYPE_CLASS', 'INSTRUCTIONS', 'CONFIG_UXON'],
                    '_expected_update' => [['attribute' => 'MODIFIED_ON', 'value' => $versions[0]['MODIFIED_ON']]],
                    'PROTOTYPE_CLASS' => 'axenox/genai/AI/Agents/GenericAssistant.php',
                    'INSTRUCTIONS' => 'Designer test instructions',
                    'CONFIG_UXON' => '{}'
                ]]
            ]]);
            self::assertFalse($result->isFailed(), $result->getValue());
            for ($i = 0; $i < 2; $i++) {
                $skillUids[] = $this->createRow($workbench, 'axenox.GenAI.AI_SKILL', [
                    'NAME' => 'Designer skill ' . $suffix . $i,
                    'ALIAS' => 'designer_skill_' . $suffix . $i,
                    'APP' => $appUid,
                    'PROTOTYPE_CLASS' => 'axenox/genai/AI/Skills/GenericSkill.php',
                    'CONFIG_UXON' => '{}'
                ]);
            }

            $designer = json_decode(file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'AI' . DIRECTORY_SEPARATOR . 'agent_designer' . DIRECTORY_SEPARATOR . '02_AI_AGENT_VERSION.json'), true, 512, JSON_THROW_ON_ERROR);
            $rows = array_filter($designer['rows'], static fn($row) => ($row['_EXPORT_SUMMARY'] ?? '') === 'Agent Designer v0.5');
            $tools = reset($rows)['CONFIG_UXON']['tools'];
            self::assertArrayNotHasKey('allowed_components', $tools['ReadComponent']);
            $connect = new CallActionTool($workbench, new UxonObject($tools['ConnectAgentAndSkill']));
            $disconnect = new CallActionTool($workbench, new UxonObject($tools['DisconnectAgentAndSkill']));
            $handler = $this->createStub(AiTaskHandlerInterface::class);
            $prompt = new GenericTask($workbench);
            foreach ($skillUids as $skillUid) {
                $connect->invoke($handler, $prompt, $connect->normalizeArguments([
                    'agent_version_uid' => $versionUid, 'skill_uid' => $skillUid
                ]));
            }
            $assignments = $this->readRows($workbench, 'axenox.GenAI.AI_AGENT_VERSION_SKILL', 'AI_AGENT_VERSION', $versionUid, ['UID', 'AI_SKILL']);
            self::assertCount(2, $assignments);
            $assignmentUids = array_column($assignments, 'UID');

            $agentSelector = 'axenox.GenAI.' . $alias;
            $read = new ModelComponentInfoTool($workbench, new UxonObject($tools['ReadComponent']));
            $agentMarkdown = $read->invoke($handler, $prompt, $read->normalizeArguments([
                'component' => 'ai_agent', 'selector' => $agentSelector
            ]))->getValue();
            $url = 'api/docs/exface/Core/Docs/Metamodel/Model_components.md?component=ai_agent_version&selector=' . urlencode($versionUid);
            self::assertStringContainsString($url, $agentMarkdown);

            $currentVersion = $this->readRows($workbench, 'axenox.GenAI.AI_AGENT_VERSION', 'UID', $versionUid, ['MODIFIED_ON'])[0];
            $versionUpdate = DataSheetFactory::createFromUxon($workbench, new UxonObject([
                'object_alias' => 'axenox.GenAI.AI_AGENT_VERSION',
                'rows' => [['UID' => $versionUid, 'MODIFIED_ON' => $currentVersion['MODIFIED_ON'], 'CONFIG_UXON' => '{"nested":{"api_key":"test-secret"}}']]
            ]));
            $versionUpdate->dataSave();
            $facade = FacadeFactory::createFromString(DocsFacade::class, $workbench);
            $markdown = $facade->getDocsMarkdown($url);
            self::assertStringContainsString($versionUid, $markdown);
            self::assertStringContainsString($assignmentUids[0], $markdown);
            self::assertStringContainsString($assignmentUids[1], $markdown);
            self::assertStringContainsString('Enabled: no', $markdown);
            self::assertStringContainsString('Designer test instructions', $markdown);
            self::assertStringNotContainsString('test-secret', $markdown);
            self::assertStringContainsString('***', $markdown);
            self::assertSame($markdown, $read->invoke($handler, $prompt, $read->normalizeArguments([
                'component' => 'ai_agent_version', 'selector' => $versionUid
            ]))->getValue());
            $skillMarkdown = $read->invoke($handler, $prompt, $read->normalizeArguments([
                'component' => 'ai_skill', 'selector' => 'axenox.GenAI.designer_skill_' . $suffix . '0'
            ]))->getValue();
            self::assertStringContainsString($url, $skillMarkdown);
            self::assertSame($versionUid, AiFactory::createAgentVersionDataSheetFromSelector(
                new AiAgentSelector($workbench, $agentSelector . ':' . $version)
            )->getRow(0)['UID']);
            try {
                AiFactory::createAgentVersionDataSheetFromSelector(new AiAgentSelector($workbench, $agentSelector . ':*'));
                self::fail('A version constraint must not select an arbitrary version.');
            } catch (InvalidArgumentException $expected) {
                self::assertStringContainsString('exact', $expected->getMessage());
            }
            try {
                AiFactory::createAgentVersionDataSheetFromSelector(new AiAgentSelector($workbench, '0x00000000000000000000000000000000'));
                self::fail('Unknown versions must not return documentation.');
            } catch (AiAgentNotFoundError $expected) {
                self::assertStringContainsString('not found', $expected->getMessage());
            }
            try {
                $disconnect->normalizeArguments(['assignment_uid' => $assignmentUids[0] . '"}']);
                self::fail('Manipulated UIDs must be rejected.');
            } catch (DataTypeValidationError $expected) {
                self::assertNotSame('', $expected->getMessage());
            }
            $disconnect->invoke($handler, $prompt, $disconnect->normalizeArguments(['assignment_uid' => $assignmentUids[0]]));
            $remaining = $this->readRows($workbench, 'axenox.GenAI.AI_AGENT_VERSION_SKILL', 'AI_AGENT_VERSION', $versionUid, ['UID']);
            self::assertSame([$assignmentUids[1]], array_column($remaining, 'UID'));
            self::assertCount(1, $this->readRows($workbench, 'axenox.GenAI.AI_SKILL', 'UID', $skillUids[0], ['UID']));
            self::assertCount(1, $this->readRows($workbench, 'axenox.GenAI.AI_AGENT', 'UID', $agentUid, ['UID']));
            self::assertStringNotContainsString($assignmentUids[0], $facade->getDocsMarkdown($url));
            $this->checkImport($workbench, $tools, $handler, $prompt, $skillUids);
        } finally {
            try {
                if ($agentUid !== null) {
                    $versions = $this->readRows($workbench, 'axenox.GenAI.AI_AGENT_VERSION', 'AI_AGENT', $agentUid, ['UID']);
                    foreach ($versions as $versionRow) {
                        $assignments = $this->readRows($workbench, 'axenox.GenAI.AI_AGENT_VERSION_SKILL', 'AI_AGENT_VERSION', $versionRow['UID'], ['UID']);
                        foreach ($assignments as $assignment) {
                            $this->deleteRow($workbench, 'axenox.GenAI.AI_AGENT_VERSION_SKILL', $assignment['UID']);
                        }
                        $this->deleteRow($workbench, 'axenox.GenAI.AI_AGENT_VERSION', $versionRow['UID']);
                    }
                    $this->deleteRow($workbench, 'axenox.GenAI.AI_AGENT', $agentUid);
                }
                foreach ($skillUids as $uid) {
                    $this->deleteRow($workbench, 'axenox.GenAI.AI_SKILL', $uid);
                }
            } finally {
                McpWorkbenchScope::stop($workbench);
                for ($i = 0; $i < 16; $i++) {
                    $current = set_error_handler(static fn() => false);
                    restore_error_handler();
                    if ($current === $errorHandler) {
                        break;
                    }
                    restore_error_handler();
                }
                for ($i = 0; $i < 16; $i++) {
                    $current = set_exception_handler(static function (\Throwable $error) : void {});
                    restore_exception_handler();
                    if ($current === $exceptionHandler) {
                        break;
                    }
                    restore_exception_handler();
                }
            }
        }
    }

    /**
     * Exercises strict-schema placeholders, explicit clearing, stale snapshots and atomic batches.
     *
     * @param WorkbenchInterface $workbench
     * @param array $tools
     * @param AiTaskHandlerInterface $handler
     * @param GenericTask $prompt
     * @param string[] $skillUids
     * @return void
     */
    private function checkImport(WorkbenchInterface $workbench, array $tools, AiTaskHandlerInterface $handler, GenericTask $prompt, array &$skillUids) : void
    {
        $save = new ModelComponentImportTool($workbench, new UxonObject($tools['SaveComponents']));
        $read = new ModelComponentInfoTool($workbench, new UxonObject($tools['ReadComponent']));
        self::assertContains('object', $read->getArguments()[0]->getDataType()->getValues());
        self::assertSame(['ai_agent', 'ai_agent_version', 'ai_skill'], $tools['SaveComponents']['allowed_components']);

        $schemas = (new \ReflectionMethod($save, 'getDataSheetArgumentSchema'))->invoke($save);
        $agentSchema = $schemas['items']['anyOf'][0]['properties']['rows']['items'];
        self::assertContains('_write_columns', $agentSchema['required']);
        self::assertContains('_expected_update', $agentSchema['required']);
        self::assertSame(['type' => 'null'], $agentSchema['properties']['NAME']['anyOf'][1]);

        $alias = 'import_skill_' . bin2hex(random_bytes(6));
        $result = $save->invoke($handler, $prompt, [[
            'object_alias' => 'axenox.GenAI.AI_SKILL',
            'rows' => [[
                'UID' => null, 'NAME' => 'Imported skill', 'ALIAS' => $alias,
                'APP' => $workbench->getApp('axenox.GenAI')->getUid(),
                'DESCRIPTION' => 'Preserve me', 'PROTOTYPE_CLASS' => 'axenox/genai/AI/Skills/GenericSkill.php',
                'INSTRUCTIONS' => 'Original instructions', 'CONFIG_UXON' => '{}',
                '_write_columns' => null, '_expected_update' => []
            ]]
        ]]);
        self::assertFalse($result->isFailed(), $result->getValue());
        $created = $this->readRows($workbench, 'axenox.GenAI.AI_SKILL', 'ALIAS', $alias, ['UID', 'MODIFIED_ON', 'DESCRIPTION', 'APP'])[0];
        $uid = $created['UID'];
        $skillUids[] = $uid;
        self::assertStringContainsString($uid, $result->getValue());
        $markdown = $read->invoke($handler, $prompt, ['ai_skill', 'axenox.GenAI.' . $alias])->getValue();
        self::assertSame(1, preg_match('/Update check \(`_expected_update`\): `([^`]+)`/', $markdown, $matches));
        $check = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        $update = [
            'UID' => $uid, 'NAME' => null, 'ALIAS' => null, 'APP' => null, 'DESCRIPTION' => null,
            'PROTOTYPE_CLASS' => null, 'CONFIG_UXON' => null, 'INSTRUCTIONS' => 'Updated instructions',
            '_write_columns' => ['INSTRUCTIONS'], '_expected_update' => $check
        ];
        $payload = [['object_alias' => 'axenox.GenAI.AI_SKILL', 'rows' => [$update]]];
        $validator = new Validator();
        $value = json_decode(json_encode($payload, JSON_THROW_ON_ERROR));
        $validator->validate($value, json_decode(json_encode($schemas, JSON_THROW_ON_ERROR)));
        self::assertTrue($validator->isValid(), json_encode($validator->getErrors()));
        $result = $save->invoke($handler, $prompt, $save->normalizeArguments(['data_sheet' => $payload]));
        self::assertFalse($result->isFailed(), $result->getValue());
        $current = $this->readRows($workbench, 'axenox.GenAI.AI_SKILL', 'UID', $uid, ['NAME', 'DESCRIPTION', 'APP', 'MODIFIED_ON', 'INSTRUCTIONS'])[0];
        self::assertSame('Imported skill', $current['NAME']);
        self::assertSame('Preserve me', $current['DESCRIPTION']);
        self::assertSame($created['APP'], $current['APP']);
        self::assertSame('Updated instructions', $current['INSTRUCTIONS']);

        $update['_write_columns'] = ['DESCRIPTION'];
        $update['_expected_update'] = [['attribute' => 'MODIFIED_ON', 'value' => $current['MODIFIED_ON']]];
        $result = $save->invoke($handler, $prompt, [['object_alias' => 'axenox.GenAI.AI_SKILL', 'rows' => [$update]]]);
        self::assertFalse($result->isFailed(), $result->getValue());
        self::assertNull($this->readRows($workbench, 'axenox.GenAI.AI_SKILL', 'UID', $uid, ['DESCRIPTION'])[0]['DESCRIPTION']);

        $update['_expected_update'] = [['attribute' => 'MODIFIED_ON', 'value' => '2000-01-01 00:00:00']];
        $update['DESCRIPTION'] = 'Must not overwrite';
        $result = $save->invoke($handler, $prompt, [['object_alias' => 'axenox.GenAI.AI_SKILL', 'rows' => [$update]]]);
        self::assertTrue($result->isFailed());
        self::assertStringContainsString('Update conflict', $result->getValue());
        self::assertNull($this->readRows($workbench, 'axenox.GenAI.AI_SKILL', 'UID', $uid, ['DESCRIPTION'])[0]['DESCRIPTION']);
        $update['_expected_update'] = [];
        $result = $save->invoke($handler, $prompt, [['object_alias' => 'axenox.GenAI.AI_SKILL', 'rows' => [$update]]]);
        self::assertTrue($result->isFailed());
        self::assertStringContainsString('Missing update timestamp', $result->getValue());
        $update['_write_columns'] = null;
        $result = $save->invoke($handler, $prompt, [['object_alias' => 'axenox.GenAI.AI_SKILL', 'rows' => [$update]]]);
        self::assertTrue($result->isFailed());
        self::assertStringContainsString('_write_columns', $result->getValue());
        $update['_write_columns'] = ['DESCRIPTION'];
        $update['UID'] = '0x00000000000000000000000000000000';
        $update['_expected_update'] = $check;
        $result = $save->invoke($handler, $prompt, [['object_alias' => 'axenox.GenAI.AI_SKILL', 'rows' => [$update]]]);
        self::assertTrue($result->isFailed());
        self::assertStringContainsString('UID(s) not found', $result->getValue());
        $update['UID'] = $uid;

        $current = $this->readRows($workbench, 'axenox.GenAI.AI_SKILL', 'UID', $uid, ['MODIFIED_ON'])[0];
        $update['_expected_update'] = [['attribute' => 'MODIFIED_ON', 'value' => $current['MODIFIED_ON']]];
        $result = $save->invoke($handler, $prompt, [[
            ['object_alias' => 'axenox.GenAI.AI_SKILL', 'rows' => [$update]], 'invalid batch item'
        ]]);
        self::assertTrue($result->isFailed());
        self::assertNull($this->readRows($workbench, 'axenox.GenAI.AI_SKILL', 'UID', $uid, ['DESCRIPTION'])[0]['DESCRIPTION']);
        $result = $save->invoke($handler, $prompt, [[
            ['object_alias' => 'axenox.GenAI.AI_SKILL', 'rows' => [$update]],
            ['object_alias' => 'axenox.GenAI.AI_SKILL', 'rows' => [['NAME' => 'Missing alias']]]
        ]]);
        self::assertTrue($result->isFailed());
        self::assertNull($this->readRows($workbench, 'axenox.GenAI.AI_SKILL', 'UID', $uid, ['DESCRIPTION'])[0]['DESCRIPTION']);

        $other = $this->readRows($workbench, 'axenox.GenAI.AI_SKILL', 'UID', $skillUids[0], ['MODIFIED_ON', 'NAME'])[0];
        $result = $save->invoke($handler, $prompt, [[
            'object_alias' => 'axenox.GenAI.AI_SKILL',
            'rows' => [
                $update,
                ['UID' => $skillUids[0], 'INSTRUCTIONS' => 'Second sparse update',
                    '_write_columns' => ['INSTRUCTIONS'], '_expected_update' => [['attribute' => 'MODIFIED_ON', 'value' => $other['MODIFIED_ON']]]]
            ]
        ]]);
        self::assertFalse($result->isFailed(), $result->getValue());
        self::assertSame($other['NAME'], $this->readRows($workbench, 'axenox.GenAI.AI_SKILL', 'UID', $skillUids[0], ['NAME'])[0]['NAME']);
        self::assertSame('Must not overwrite', $this->readRows($workbench, 'axenox.GenAI.AI_SKILL', 'UID', $uid, ['DESCRIPTION'])[0]['DESCRIPTION']);

        $behaviors = $workbench->model()->getObject('axenox.GenAI.AI_SKILL')->getBehaviors()->getByPrototypeClass(TimeStampingBehavior::class);
        $originalChecks = [];
        try {
            foreach ($behaviors as $behavior) {
                $originalChecks[] = [$behavior, $behavior->getCheckForConflictsOnUpdate()];
                $behavior->setCheckForConflictsOnUpdate(false);
            }
            $update['UID'] = '0x00000000000000000000000000000000';
            $update['_expected_update'] = [];
            $result = $save->invoke($handler, $prompt, [['object_alias' => 'axenox.GenAI.AI_SKILL', 'rows' => [$update]]]);
            self::assertTrue($result->isFailed());
            self::assertStringContainsString('UID(s) not found', $result->getValue());
        } finally {
            foreach ($originalChecks as [$behavior, $enabled]) {
                $behavior->setCheckForConflictsOnUpdate($enabled);
            }
        }
    }

    private function createRow(WorkbenchInterface $workbench, string $object, array $row) : string
    {
        $sheet = DataSheetFactory::createFromUxon($workbench, new UxonObject(['object_alias' => $object, 'rows' => [$row]]));
        $sheet->dataSave();
        return $sheet->getRow(0)['UID'];
    }

    private function readRows(WorkbenchInterface $workbench, string $object, string $attribute, string $value, array $columns) : array
    {
        $sheet = DataSheetFactory::createFromObjectIdOrAlias($workbench, $object);
        $sheet->getColumns()->addMultiple($columns);
        $sheet->getFilters()->addConditionFromString($attribute, $value, ComparatorDataType::EQUALS);
        $sheet->dataRead();
        return $sheet->getRows();
    }

    private function deleteRow(WorkbenchInterface $workbench, string $object, string $uid) : void
    {
        $sheet = DataSheetFactory::createFromUxon($workbench, new UxonObject(['object_alias' => $object, 'rows' => [['UID' => $uid]]]));
        $sheet->dataDelete();
    }
}
