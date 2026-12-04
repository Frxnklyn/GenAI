<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Tools;

use axenox\GenAI\AI\Tools\DataReadWriteTool;
use exface\Core\CommonLogic\DataSheets\DataSheet;
use axenox\GenAI\Common\ApiAdapters\CompletionsApiRequestAdapter;
use axenox\GenAI\Common\DataQueries\AiQuery;
use axenox\GenAI\DataConnectors\OpenAiConnector;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\CommonLogic\Model\Attribute;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Selectors\DataConnectorSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\Tasks\TaskInterface;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Covers compact DataSheet conversion, fail-closed configuration and pre-write validation.
 */
class DataReadWriteToolTest extends TestCase
{
    /**
     * Positional values survive regular UXON import, including null, false and zero.
     * 
     * @return void
     */
    public function testConvertsRowsAndImportsStandardUxon(): void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $object = new MetaObject(new Model($workbench));
        $object->setAlias('PRODUCT');
        $object->setNamespace('my.App');
        foreach (['UID', 'NAME', 'PRICE', 'ACTIVE'] as $alias) {
            $object->addAttribute(new Attribute($object, $alias, $alias));
        }
        $input = new UxonObject([
            'object_alias' => 'my.App.PRODUCT',
            'columns' => [
                ['expression' => 'UID'], ['expression' => 'NAME'],
                ['expression' => 'PRICE'], ['expression' => 'ACTIVE']
            ],
            'rows' => [['123', null, 0, false], ['456', 'Example', 19.5, true]]
        ]);
        $method = new ReflectionMethod(DataReadWriteTool::class, 'normalizeDataSheetInput');
        $uxon = $method->invoke(null, $input);
        $expected = [
            ['UID' => '123', 'NAME' => null, 'PRICE' => 0, 'ACTIVE' => false],
            ['UID' => '456', 'NAME' => 'Example', 'PRICE' => 19.5, 'ACTIVE' => true]
        ];
        self::assertSame($expected, $uxon->getProperty('rows')->toArray());
        self::assertSame(['123', null, 0, false], $input->getProperty('rows')->toArray()[0]);

        // Use an in-memory fallback object instead of resolving a persisted metamodel.
        $uxon->unsetProperty('object_alias');
        $sheet = DataSheetFactory::createFromUxon($workbench, $uxon, $object);
        self::assertSame($expected, $sheet->getRows());
    }

    /**
     * Invalid compact input must be rejected rather than dropped or truncated.
     * 
     * @param array $input
     * @return void
     */
    #[DataProvider('invalidInputs')]
    public function testRejectsMalformedRows(array $input): void
    {
        $this->expectException(UnexpectedValueException::class);
        (new ReflectionMethod(DataReadWriteTool::class, 'normalizeDataSheetInput'))->invoke(null, $input);
    }

    /**
     * @return iterable<string,array{array}>
     */
    public static function invalidInputs(): iterable
    {
        $input = ['object_alias' => 'my.App.PRODUCT', 'columns' => [['expression' => 'NAME']], 'rows' => [['Example']]];
        yield 'missing cell' => [array_replace($input, ['rows' => [[]]])];
        yield 'extra cell' => [array_replace($input, ['rows' => [['Example', 'extra']]])];
        yield 'named row' => [array_replace($input, ['rows' => [['NAME' => 'Example']]])];
        yield 'nested sheet' => [array_replace($input, ['rows' => [[['object_alias' => 'other.App.OBJECT']]]])];
        yield 'empty rows' => [array_replace($input, ['rows' => []])];
        yield 'duplicate columns' => [array_replace($input, ['columns' => [['expression' => 'NAME'], ['expression' => 'NAME']]])];
        yield 'hidden column options' => [array_replace($input, ['columns' => [['expression' => 'NAME', 'writable' => true]]])];
        yield 'hidden filters' => [$input + ['filters' => ['operator' => 'AND']]];
    }

    /**
     * Omitted and invalid restrictions cannot expose a writable tool.
     * 
     * @param array $config
     * @return void
     */
    #[DataProvider('invalidConfigurations')]
    public function testRequiresAllowedObjects(array $config): void
    {
        $this->expectException(UnexpectedValueException::class);
        $tool = new DataReadWriteTool(
            new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]),
            new UxonObject($config + ['allowed_operations' => ['read', 'create', 'update']])
        );
        $tool->getArguments();
    }

    /**
     * @return iterable<string,array{array}>
     */
    public static function invalidConfigurations(): iterable
    {
        yield 'omitted' => [[]];
        yield 'empty' => [['allowed_objects' => []]];
        yield 'object instead of list' => [['allowed_objects' => ['target' => 'my.App.PRODUCT']]];
        yield 'blank entry' => [['allowed_objects' => [' ']]];
        yield 'invalid regex' => [['allowed_objects' => ['/[broken/']]];
    }

    /**
     * Direct invocation also fails closed and rejects an absent operation before model access.
     * 
     * @return void
     */
    public function testRejectsInvocationWithoutConfiguration(): void
    {
        $tool = new DataReadWriteTool(new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]));
        $this->expectException(UnexpectedValueException::class);
        $tool->invoke($this->createStub(AiTaskHandlerInterface::class), $this->createStub(TaskInterface::class), []);
    }

    /**
     * @return void
     */
    public function testRequiresExplicitOperation(): void
    {
        $tool = new DataReadWriteTool(
            new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]),
            new UxonObject(['allowed_objects' => ['my.App.PRODUCT'], 'allowed_operations' => ['read', 'create', 'update']])
        );
        $this->expectException(AiToolRuntimeError::class);
        $this->expectExceptionMessage('operation must be');
        $tool->invoke($this->createStub(AiTaskHandlerInterface::class), $this->createStub(TaskInterface::class), []);
    }

    /**
     * Resolved objects, attribute expressions and every update UID are checked before writes.
     * 
     * @param string $objectAlias
     * @param string $expression
     * @param array $rows
     * @param string $operation
     * @param string|null $error
     * @param string $uidDelimiter
     * @return void
     */
    #[DataProvider('writeSheets')]
    public function testValidatesWriteSheet(string $objectAlias, string $expression, array $rows, string $operation, ?string $error, string $uidDelimiter = ','): void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $tool = new DataReadWriteTool($workbench, new UxonObject([
            'allowed_objects' => ['/^my\.App\.PRODUCT$/i'], 'allowed_operations' => ['read', 'create', 'update']
        ]));
        $object = new MetaObject(new Model($workbench));
        $object->setAlias($objectAlias);
        $object->setNamespace('my.App');
        foreach (['UID', 'NAME'] as $alias) {
            $attribute = new Attribute($object, $alias, $alias);
            $attribute->setWritable(true);
            $attribute->setRequired($alias === 'NAME');
            $attribute->setValueListDelimiter($uidDelimiter);
            $object->addAttribute($attribute);
        }
        $object->setUidAttributeAlias('UID');
        $sheet = DataSheetFactory::createFromObject($object);
        $sheet->importUxonObject(new UxonObject(['columns' => [['expression' => $expression]], 'rows' => $rows]));
        if ($error !== null) {
            $this->expectException(AiToolRuntimeError::class);
            $this->expectExceptionMessage($error);
        }
        (new ReflectionMethod(DataReadWriteTool::class, 'validateWriteSheet'))->invoke(
            $tool, $sheet, $operation, $this->createStub(TaskInterface::class)
        );
        self::assertNull($error);
    }

    /**
     * @return iterable<string,array{string,string,array,string,?string,5?:string}>
     */
    public static function writeSheets(): iterable
    {
        yield 'create without UID' => ['PRODUCT', 'NAME', [['NAME' => 'Example']], 'create', null];
        yield 'update with UID' => ['product', 'UID', [['UID' => '123']], 'update', null];
        yield 'denied object' => ['OTHER', 'NAME', [['NAME' => 'Example']], 'create', 'is not in allowed_objects'];
        yield 'formula' => ['PRODUCT', '=1+1', [], 'create', 'direct attribute aliases'];
        yield 'missing UID' => ['PRODUCT', 'NAME', [['NAME' => 'Example']], 'update', 'require a UID column'];
        yield 'missing second UID' => ['PRODUCT', 'UID', [['UID' => '123'], ['UID' => null]], 'update', 'non-empty UID in every row'];
        yield 'UID list' => ['PRODUCT', 'UID', [['UID' => '123,456']], 'update', 'single UID per row'];
        yield 'custom UID delimiter' => ['PRODUCT', 'UID', [['UID' => '123;456']], 'update', 'single UID per row', ';'];
        yield 'aggregated attribute' => ['PRODUCT', 'NAME:COUNT', [], 'update', 'direct attribute aliases'];
        yield 'clear required attribute' => ['PRODUCT', 'NAME', [['NAME' => null, 'UID' => '123']], 'update', 'Cannot clear required attribute'];
        yield 'empty required attribute' => ['PRODUCT', 'NAME', [['NAME' => '', 'UID' => '123']], 'update', 'Cannot clear required attribute'];
    }

    /**
     * The actual strict model request retains positional cells and the operation enum.
     * 
     * @return void
     */
    public function testExposesCompactSchemaInModelRequest(): void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $tool = new DataReadWriteTool($workbench, new UxonObject([
            'name' => 'manage_products', 'allowed_objects' => ['my.App.PRODUCT'],
            'allowed_operations' => ['create', 'update']
        ]));
        $connector = new OpenAiConnector(
            new DataConnectorSelector($workbench, OpenAiConnector::class),
            new UxonObject(['model' => 'fixture'])
        );
        $request = json_decode((new CompletionsApiRequestAdapter($connector))->buildBody(
            (new AiQuery($workbench))->addTool($tool)
        ), false, 512, JSON_THROW_ON_ERROR);
        $schema = $request->tools[0]->function->parameters;
        $value = json_decode('{"data_sheet":{"object_alias":"my.App.PRODUCT","columns":[{"expression":"NAME"}],"rows":[["Example"],[null],[0],[false]]},"operation":"create"}');
        $validator = new Validator();
        $validator->validate($value, $schema);
        self::assertTrue($validator->isValid(), json_encode($validator->getErrors()));
        self::assertSame(['operation', 'data_sheet'], $schema->required);
        self::assertSame(['operation', 'data_sheet'], array_keys(get_object_vars($schema->properties)));
        self::assertSame(['create', 'update'], $schema->properties->operation->enum);
        self::assertStringContainsString('allowed_objects: my.App.PRODUCT', $request->tools[0]->function->description);
        self::assertSame(['create', json_decode(json_encode($value->data_sheet), true)], $tool->normalizeArguments([
            'operation' => 'create', 'data_sheet' => $value->data_sheet
        ]));
    }

    /**
     * Missing, empty and invalid operation restrictions never expose a usable tool.
     * 
     * @param mixed $operations
     * @return void
     */
    #[DataProvider('invalidOperations')]
    public function testRequiresValidAllowedOperations(mixed $operations): void
    {
        $config = ['allowed_objects' => ['my.App.PRODUCT']];
        if ($operations !== null) {
            $config['allowed_operations'] = $operations;
        }
        $this->expectException(UnexpectedValueException::class);
        $tool = new DataReadWriteTool(new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]), new UxonObject($config));
        $tool->getArguments();
    }

    /**
     * @return iterable<string,array{mixed}>
     */
    public static function invalidOperations(): iterable
    {
        yield 'omitted' => [null];
        yield 'empty' => [[]];
        yield 'delete unsupported' => [['delete']];
        yield 'invalid type' => [[42]];
        yield 'map' => [['operation' => 'read']];
    }

    /**
     * Disabled operations are rejected before parsing data or accessing the metamodel.
     * 
     * @return void
     */
    public function testRejectsDisabledOperation(): void
    {
        $tool = new DataReadWriteTool(new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]), new UxonObject([
            'allowed_objects' => ['my.App.PRODUCT'], 'allowed_operations' => ['read']
        ]));
        $this->expectException(AiToolRuntimeError::class);
        $this->expectExceptionMessage('allowed_operations: read');
        $tool->invoke($this->createStub(AiTaskHandlerInterface::class), $this->createStub(TaskInterface::class), ['create', null]);
    }

    /**
     * The advertised schema follows enabled operations and rejects the other payload shape.
     * 
     * @param array $operations
     * @return void
     */
    #[DataProvider('operationSets')]
    public function testAdvertisesOnlyEnabledOperations(array $operations): void
    {
        $tool = new DataReadWriteTool(new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]), new UxonObject([
            'allowed_objects' => ['my.App.PRODUCT'], 'allowed_operations' => $operations
        ]));
        $arguments = $tool->getArguments();
        $operationSchema = json_decode($arguments[0]->getCustomProperty('json_schema'));
        $sheetSchema = json_decode($arguments[1]->getCustomProperty('json_schema'));
        self::assertSame($operations, $operationSchema->enum);
        $read = [
            'object_alias' => 'my.App.PRODUCT', 'columns' => [['expression' => 'NAME']],
            'filters' => null, 'sorters' => null, 'aggregators' => null, 'rows_limit' => 25, 'rows_offset' => 0
        ];
        $write = ['object_alias' => 'my.App.PRODUCT', 'columns' => [['expression' => 'NAME']], 'rows' => [['Example']]];
        foreach ([[$read, in_array('read', $operations, true)], [$write, count(array_intersect(['create', 'update'], $operations)) > 0]] as [$input, $valid]) {
            $validator = new Validator();
            $value = json_decode(json_encode($input));
            $validator->validate($value, $sheetSchema);
            self::assertSame($valid, $validator->isValid(), json_encode($validator->getErrors()));
        }
    }

    /**
     * @return iterable<string,array{array}>
     */
    public static function operationSets(): iterable
    {
        yield 'read only' => [['read']];
        yield 'create only' => [['create']];
        yield 'update only' => [['update']];
        yield 'mixed' => [['read', 'create', 'update']];
    }

    /**
     * Argument name overrides must not restore disabled operations or write payload schemas.
     * 
     * @return void
     */
    public function testRestrictsRenamedArguments(): void
    {
        $tool = new DataReadWriteTool(new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]), new UxonObject([
            'allowed_objects' => ['my.App.PRODUCT'], 'allowed_operations' => ['read'],
            'arguments' => [['name' => 'op', 'required' => false], ['name' => 'sheet']]
        ]));
        $arguments = $tool->getArguments();
        self::assertSame(['op', 'sheet'], array_map(static fn ($argument) => $argument->getName(), $arguments));
        self::assertTrue($arguments[0]->isRequired());
        self::assertSame(['read'], json_decode($arguments[0]->getCustomProperty('json_schema'), true)['enum']);
        $sheetSchema = json_decode($arguments[1]->getCustomProperty('json_schema'), true);
        self::assertArrayHasKey('rows_limit', $sheetSchema['properties']);
        self::assertArrayNotHasKey('rows', $sheetSchema['properties']);
    }

    /**
     * Reads preserve limits and return standard DataSheet JSON without prose or formatting settings.
     * 
     * @param int|null $limit
     * @param int $expectedLimit
     * @return void
     */
    #[DataProvider('readLimits')]
    public function testReadsDataSheetJson(?int $limit, int $expectedLimit): void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $tool = new DataReadWriteTool($workbench, new UxonObject([
            'allowed_objects' => ['my.App.PRODUCT'], 'allowed_operations' => ['read']
        ]));
        $object = new MetaObject(new Model($workbench));
        $object->setAlias('PRODUCT');
        $object->setNamespace('my.App');
        $object->addAttribute(new Attribute($object, 'NAME', 'NAME'));
        $sheet = $this->getMockBuilder(DataSheet::class)->setConstructorArgs([$object])->onlyMethods(['dataRead'])->getMock();
        $sheet->importUxonObject(new UxonObject(['columns' => [['expression' => 'NAME']], 'rows' => [['NAME' => 'Example']]]));
        $sheet->setRowsLimit($limit);
        $sheet->expects(self::once())->method('dataRead')->willReturn(1);
        $result = $tool->invoke($this->createStub(AiTaskHandlerInterface::class), $this->createStub(TaskInterface::class), ['read', $sheet]);
        self::assertSame($expectedLimit, $sheet->getRowsLimit());
        $data = json_decode($result->getValue(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('my.App.PRODUCT', $data['object_alias']);
        self::assertSame([['NAME' => 'Example']], $data['rows']);
        self::assertSame($expectedLimit, $data['rows_limit']);
        self::assertSame([], $result->getAppendix());
    }

    /**
     * @return iterable<string,array{?int,int}>
     */
    public static function readLimits(): iterable
    {
        yield 'default' => [null, 100];
        yield 'explicit' => [25, 25];
        yield 'capped' => [2000, 1000];
    }

    /**
     * Even a prepared read sheet is checked against the shared required allow-list.
     * 
     * @return void
     */
    public function testRejectsReadOfDisallowedObject(): void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $tool = new DataReadWriteTool($workbench, new UxonObject([
            'allowed_objects' => ['my.App.PRODUCT'], 'allowed_operations' => ['read']
        ]));
        $object = new MetaObject(new Model($workbench));
        $object->setAlias('OTHER');
        $object->setNamespace('my.App');
        $sheet = $this->getMockBuilder(DataSheet::class)->setConstructorArgs([$object])->onlyMethods(['dataRead'])->getMock();
        $sheet->expects(self::never())->method('dataRead');
        $this->expectException(AiToolRuntimeError::class);
        $this->expectExceptionMessage('is not in allowed_objects');
        $tool->invoke($this->createStub(AiTaskHandlerInterface::class), $this->createStub(TaskInterface::class), ['read', $sheet]);
    }

    /**
     * Write rows cannot be disguised as a read query.
     * 
     * @return void
     */
    public function testRejectsWriteShapeForRead(): void
    {
        $tool = new DataReadWriteTool(new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]), new UxonObject([
            'allowed_objects' => ['my.App.PRODUCT'], 'allowed_operations' => ['read']
        ]));
        $this->expectException(AiToolRuntimeError::class);
        $this->expectExceptionMessage('not rows or write options');
        $tool->invoke($this->createStub(AiTaskHandlerInterface::class), $this->createStub(TaskInterface::class), [
            'read',
            ['object_alias' => 'my.App.PRODUCT', 'columns' => [['expression' => 'NAME']], 'rows' => [['Example']]]
        ]);
}
}
