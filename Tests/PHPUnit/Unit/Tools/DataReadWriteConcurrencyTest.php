<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Tools;

use axenox\GenAI\AI\Tools\DataReadWriteTool;
use axenox\GenAI\Common\Rules\DataSheetWriteRules;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\Behaviors\TimeStampingBehavior;
use exface\Core\CommonLogic\DataSheets\DataSheet;
use exface\Core\CommonLogic\Model\Attribute;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Model\Behaviors\AbstractBehavior;
use exface\Core\CommonLogic\Selectors\BehaviorSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\Tasks\TaskInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Verifies behavior-derived update metadata and preflight checks without persistence.
 */
class DataReadWriteConcurrencyTest extends TestCase
{
    /**
     * Configured aliases are advertised before updating, not a hard-coded MODIFIED_ON.
     * 
     * @return void
     */
    public function testDescribesConfiguredConcurrencyAttribute(): void
    {
        [$object] = $this->createObject();
        $attributes = DataSheetWriteRules::getConcurrencyAttributes($object);
        self::assertSame(['VERSION_TIME'], array_map(static fn ($attribute) => $attribute->getAlias(), $attributes));
        $markdown = DataSheetWriteRules::getRules($object);
        self::assertStringContainsString('`VERSION_TIME`', $markdown);
        self::assertStringContainsString('`UID`', $markdown);
        self::assertStringContainsString('original timestamp unchanged', $markdown);
        self::assertStringNotContainsString('MODIFIED_ON', $markdown);
    }

    /**
     * Disabled conflict checks and disabled behaviors do not impose concurrency requirements.
     * 
     * @return void
     */
    public function testIgnoresInactiveConflictDetection(): void
    {
        [$object, $behavior] = $this->createObject();
        $behavior->setCheckForConflictsOnUpdate(false);
        self::assertSame([], DataSheetWriteRules::getConcurrencyAttributes($object));
        self::assertSame('', DataSheetWriteRules::getRules($object));
        $behavior->setCheckForConflictsOnUpdate(true);
        // This fixture was never registered; avoid starting event services to unregister it.
        (new ReflectionProperty(AbstractBehavior::class, 'disabled'))->setValue($behavior, true);
        self::assertSame([], DataSheetWriteRules::getConcurrencyAttributes($object));
    }

    /**
     * Missing tokens produce corrective guidance before any write is attempted.
     * 
     * @return void
     */
    public function testRejectsMissingConcurrencyColumn(): void
    {
        [$object] = $this->createObject();
        $sheet = DataSheetFactory::createFromObject($object);
        $sheet->importUxonObject(new UxonObject(['rows' => [['UID' => '123', 'NAME' => 'Changed']]]));
        $tool = $this->createTool($object);
        $this->expectException(AiToolRuntimeError::class);
        $this->expectExceptionMessage('Missing update concurrency column "VERSION_TIME"');
        (new ReflectionMethod(DataReadWriteTool::class, 'validateWriteSheet'))->invoke(
            $tool, $sheet, DataReadWriteTool::OPERATION_UPDATE, $this->createStub(TaskInterface::class)
        );
    }

    /**
     * Read-only concurrency fields are allowed and their supplied values are never refreshed.
     * 
     * @return void
     */
    public function testAcceptsReadOnlyOriginalTimestamp(): void
    {
        [$object] = $this->createObject();
        $sheet = DataSheetFactory::createFromObject($object);
        $rows = [['UID' => '123', 'NAME' => 'Changed', 'VERSION_TIME' => '2026-12-01 09:00:00']];
        $sheet->importUxonObject(new UxonObject(['rows' => $rows]));
        $tool = $this->createTool($object);
        (new ReflectionMethod(DataReadWriteTool::class, 'validateWriteSheet'))->invoke(
            $tool, $sheet, DataReadWriteTool::OPERATION_UPDATE, $this->createStub(TaskInterface::class)
        );
        self::assertSame($rows, $sheet->getRows());
        self::assertStringContainsString('original timestamp unchanged', $tool->getRules());
        self::assertStringContainsString('requirements returned with non-aggregated reads', $tool->getRules());
    }

    /**
     * Creates do not need an existing record's concurrency token.
     * 
     * @return void
     */
    public function testCreateDoesNotRequireTimestamp(): void
    {
        [$object] = $this->createObject();
        $sheet = DataSheetFactory::createFromObject($object);
        $sheet->importUxonObject(new UxonObject(['rows' => [['UID' => '123', 'NAME' => 'New']]]));
        (new ReflectionMethod(DataReadWriteTool::class, 'validateWriteSheet'))->invoke(
            $this->createTool($object), $sheet, DataReadWriteTool::OPERATION_CREATE, $this->createStub(TaskInterface::class)
        );
        self::assertFalse($sheet->getColumns()->getByExpression('VERSION_TIME'));
    }

    /**
     * Write guidance accompanies ordinary reads in the appendix, never inside DataSheet JSON.
     * 
     * @param array $operations
     * @param string $aggregation
     * @param bool $conflicts
     * @param bool $expected
     * @return void
     */
    #[DataProvider('readGuidanceModes')]
    public function testIncludesWriteRulesInReadOutput(array $operations, string $aggregation, bool $conflicts, bool $expected): void
    {
        [$object, $behavior] = $this->createObject();
        $behavior->setCheckForConflictsOnUpdate($conflicts);
        $tool = new DataReadWriteTool($object->getWorkbench(), new UxonObject([
            'allowed_objects' => ['/^my\.App\./'], 'allowed_operations' => $operations
        ]));
        $sheet = $this->getMockBuilder(DataSheet::class)->setConstructorArgs([$object])->onlyMethods(['dataRead'])->getMock();
        $sheet->getColumns()->addFromExpression($aggregation === 'all' ? 'NAME:COUNT' : 'NAME');
        if ($aggregation === 'grouped') {
            $sheet->getAggregations()->addFromString('NAME');
        }
        if ($aggregation === 'none') {
            $sheet->addRow(['NAME' => 'Example', 'UID' => '123', 'VERSION_TIME' => '2026-12-01 09:00:00']);
        }
        $sheet->expects(self::once())->method('dataRead')->willReturn(count($sheet->getRows()));
        $result = $tool->invoke(
            $this->createStub(AiTaskHandlerInterface::class),
            $this->createStub(TaskInterface::class),
            [DataReadWriteTool::OPERATION_READ, $sheet]
        );
        $data = json_decode($result->getValue(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('my.App.PRODUCT', $data['object_alias']);
        self::assertStringNotContainsString('## Update concurrency requirements', $result->getValue());
        $appendix = implode("\n", $result->getAppendix());
        self::assertSame($expected, str_contains($appendix, '## Update concurrency requirements'));
        if ($expected) {
            self::assertStringContainsString('`VERSION_TIME`', $appendix);
            self::assertStringContainsString('original timestamp unchanged', $appendix);
            self::assertSame('2026-12-01 09:00:00', $data['rows'][0]['VERSION_TIME']);
        } else {
            self::assertSame([], $result->getAppendix());
        }
        self::assertStringNotContainsString('ModelObjectInfoTool', $tool->getRules());
    }

    /**
     * @return iterable<string,array{array,string,bool,bool}>
     */
    public static function readGuidanceModes(): iterable
    {
        yield 'ordinary read with updates' => [['read', 'update'], 'none', true, true];
        yield 'read only' => [['read'], 'none', true, false];
        yield 'create only writes' => [['read', 'create'], 'none', true, false];
        yield 'grouped read' => [['read', 'update'], 'grouped', true, false];
        yield 'aggregate all' => [['read', 'update'], 'all', true, false];
        yield 'no conflict detection' => [['read', 'update'], 'none', false, false];
    }

    /**
     * Builds real in-memory metadata and an unregistered behavior, without a model database.
     * 
     * @return array{MetaObject,TimeStampingBehavior}
     */
    private function createObject(): array
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $object = new MetaObject(new Model($workbench));
        $object->setAlias('PRODUCT');
        $object->setNamespace('my.App');
        foreach (['UID', 'NAME', 'VERSION_TIME'] as $alias) {
            $attribute = new Attribute($object, $alias, $alias);
            $attribute->setWritable($alias !== 'VERSION_TIME');
            $object->addAttribute($attribute);
        }
        $object->setUidAttributeAlias('UID');
        $behavior = new TimeStampingBehavior(new BehaviorSelector($workbench, TimeStampingBehavior::class), $object);
        $behavior->setUpdatedOnAttributeAlias('VERSION_TIME');
        $object->getBehaviors()->add($behavior, null, false);
        return [$object, $behavior];
    }

    /**
     * Creates a tool with explicit operation and object restrictions.
     * 
     * @param MetaObject $object
     * @return DataReadWriteTool
     */
    private function createTool(MetaObject $object): DataReadWriteTool
    {
        return new DataReadWriteTool($object->getWorkbench(), new UxonObject([
            'allowed_objects' => ['my.App.PRODUCT'], 'allowed_operations' => ['read', 'create', 'update']
        ]));
    }
}