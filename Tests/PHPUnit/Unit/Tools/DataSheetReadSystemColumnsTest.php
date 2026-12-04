<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Tools;

use axenox\GenAI\AI\Tools\DataReadWriteTool;
use axenox\GenAI\AI\Tools\DataSheetReadTool;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\CommonLogic\DataSheets\DataSheet;
use exface\Core\CommonLogic\Model\Attribute;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Interfaces\Tasks\TaskInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verifies system-column selection and output without reading persisted data.
 */
class DataSheetReadSystemColumnsTest extends TestCase
{
    /**
     * Both read entry points include system fields but preserve aggregate query selections.
     * 
     * @param bool $combined
     * @param string $aggregation
     * @return void
     */
    #[DataProvider('readModes')]
    public function testSelectsSystemColumnsOnlyForNonAggregatedReads(bool $combined, string $aggregation): void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $config = new UxonObject([
            'allowed_objects' => ['my.App.PRODUCT'], 'allowed_operations' => ['read']
        ]);
        if ($combined) {
            $tool = new DataReadWriteTool($workbench, $config);
        } else {
            $config->unsetProperty('allowed_operations');
            $config->setProperty('output_mode', 'json');
            $config->setProperty('include_object_description', false);
            $tool = new DataSheetReadTool($workbench, $config);
        }
        $object = new MetaObject(new Model($workbench));
        $object->setAlias('PRODUCT');
        $object->setNamespace('my.App');
        foreach (['UID', 'VERSION_TIME', 'NAME'] as $alias) {
            $attribute = new Attribute($object, $alias, $alias);
            $attribute->setSystem($alias !== 'NAME');
            $object->addAttribute($attribute);
        }
        $object->setUidAttributeAlias('UID');
        $sheet = $this->getMockBuilder(DataSheet::class)->setConstructorArgs([$object])->onlyMethods(['dataRead'])->getMock();
        $expression = $aggregation === 'all' ? 'NAME:COUNT' : 'NAME';
        $sheet->getColumns()->addFromExpression($expression);
        if ($aggregation === 'grouped') {
            $sheet->getAggregations()->addFromString('NAME');
        }
        $sheet->expects(self::once())->method('dataRead')->willReturnCallback(function () use ($sheet, $aggregation): int {
            self::assertSame($aggregation === 'none', (bool) $sheet->getColumns()->getByExpression('UID'));
            self::assertSame($aggregation === 'none', (bool) $sheet->getColumns()->getByExpression('VERSION_TIME'));
            $sheet->addRow($aggregation === 'none'
                ? ['NAME' => 'Example', 'UID' => '123', 'VERSION_TIME' => '2026-12-01 09:00:00']
                : []);
            return 1;
        });
        $result = $tool->invoke(
            $this->createStub(AiTaskHandlerInterface::class),
            $this->createStub(TaskInterface::class),
            $combined ? [DataReadWriteTool::OPERATION_READ, $sheet] : [$sheet]
        );
        if ($aggregation === 'none') {
            self::assertStringContainsString('VERSION_TIME', $result->getValue());
            self::assertStringContainsString('2026-12-01 09:00:00', $result->getValue());
        }
        self::assertStringContainsString('automatically include system columns', $tool->getRules());
    }

    /**
     * @return iterable<string,array{bool,string}>
     */
    public static function readModes(): iterable
    {
        foreach ([false, true] as $combined) {
            foreach (['none', 'grouped', 'all'] as $aggregation) {
                yield ($combined ? 'combined ' : 'read ') . $aggregation => [$combined, $aggregation];
            }
        }
    }
}
