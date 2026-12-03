<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Tools;

use axenox\GenAI\AI\Tools\DataSheetReadTool;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Tests object allow-list configuration and rejection before database reads.
 */
class DataSheetReadToolAllowedObjectsTest extends TestCase
{
    /**
     * Exercises exact aliases, regex flags, and unrestricted defaults through UXON import.
     * 
     * @param array|null $patterns
     * @param string $alias
     * @param bool $allowed
     * @return void
     */
    #[DataProvider('objectPatterns')]
    public function testMatchesConfiguredObjects(?array $patterns, string $alias, bool $allowed): void
    {
        $config = $patterns === null ? [] : ['allowed_objects' => $patterns];
        $tool = new DataSheetReadTool(
            new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]),
            new UxonObject($config)
        );
        if (! $allowed) {
            $this->expectException(AiToolRuntimeError::class);
            $this->expectExceptionMessage('is not in allowed_objects');
        }
        $method = new ReflectionMethod(DataSheetReadTool::class, 'checkObjectAllowed');
        $method->invoke($tool, $alias, $this->createStub(TaskInterface::class));
        self::assertTrue($allowed);
    }

    /**
     * @return iterable<string,array{?array,string,bool}>
     */
    public static function objectPatterns(): iterable
    {
        yield 'omitted' => [null, 'other.App.OBJECT', true];
        yield 'empty' => [[], 'other.App.OBJECT', true];
        yield 'exact alias ignores case' => [[' exface.Core.PAGE '], 'EXFACE.CORE.PAGE', true];
        yield 'exact alias is not a prefix' => [['exface.Core.PAGE'], 'exface.Core.PAGE_GROUP', false];
        yield 'regex namespace' => [['/^exface\.Core\./'], 'exface.Core.PAGE', true];
        yield 'regex excludes namespace' => [['/^exface\.Core\./'], 'other.App.PAGE', false];
        yield 'regex respects case' => [['/^EXFACE\.CORE\./'], 'exface.Core.PAGE', false];
        yield 'regex flag ignores case' => [['~^EXFACE\.CORE\.~i'], 'exface.Core.PAGE', true];
        yield 'any matching entry' => [['other.App.OBJECT', '/^exface\.Core\./'], 'exface.Core.PAGE', true];
    }

    /**
     * Invalid entries must not silently turn a restriction into unrestricted access.
     * 
     * @param array $patterns
     * @return void
     */
    #[DataProvider('invalidPatterns')]
    public function testRejectsInvalidConfiguration(array $patterns): void
    {
        $this->expectException(UnexpectedValueException::class);
        new DataSheetReadTool(
            new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]),
            new UxonObject(['allowed_objects' => $patterns])
        );
    }

    /**
     * @return iterable<string,array{array}>
     */
    public static function invalidPatterns(): iterable
    {
        yield 'invalid regex' => [['/[broken/']];
        yield 'blank string' => [[' ']];
        yield 'non-string' => [[42]];
        yield 'nested object' => [[['alias' => 'exface.Core.PAGE']]];
    }

    /**
     * Prepared sheets must be rejected using their resolved object before any data read.
     * 
     * @return void
     */
    public function testRejectsPreparedDataSheetBeforeReading(): void
    {
        $tool = new DataSheetReadTool(
            new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]),
            new UxonObject(['allowed_objects' => ['exface.Core.PAGE']])
        );
        $object = $this->createStub(MetaObjectInterface::class);
        $object->method('getAliasWithNamespace')->willReturn('other.App.OBJECT');
        $sheet = $this->createMock(DataSheetInterface::class);
        $sheet->method('getMetaObject')->willReturn($object);
        $sheet->expects(self::never())->method('dataRead');
        $sheet->expects(self::never())->method('getColumns');

        self::assertStringContainsString('allowed_objects: exface.Core.PAGE', $tool->getRules());
        $this->expectException(AiToolRuntimeError::class);
        $tool->invoke(
            $this->createStub(AiTaskHandlerInterface::class),
            $this->createStub(TaskInterface::class),
            [$sheet]
        );
    }
}
