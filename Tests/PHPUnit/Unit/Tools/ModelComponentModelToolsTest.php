<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Tools;

use axenox\GenAI\AI\Tools\ModelComponentImportTool;
use axenox\GenAI\AI\Tools\ModelComponentReadWriteTool;
use axenox\GenAI\Common\DataSheetSchema;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\CommonLogic\Model\Attribute;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\StringDataType;
use exface\Core\DataTypes\SortingDirectionsDataType;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Interfaces\Tasks\TaskInterface;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Exercises registry-backed access and model import fields without persisted model data.
 */
class ModelComponentModelToolsTest extends TestCase
{
    private string $directory;
    private Workbench $workbench;
    private Filesystem $filesystem;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->filesystem = new Filesystem();
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'genai-model-tools-' . bin2hex(random_bytes(8));
        $this->filesystem->mkdir($this->directory);
        $this->workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        (new ReflectionProperty(Workbench::class, 'installation_path'))->setValue($this->workbench, $this->directory);
        $this->writeRegistry([
            'object' => ['model' => ['objects' => ['test.App.OBJECT' => 'Main object']]],
            'child' => ['model' => ['objects' => [
                'test.App.CHILD' => 'Child configurations', 'test.App.OBJECT' => 'Shared object'
            ]]]
        ]);
    }

    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown(): void
    {
        $this->filesystem->remove($this->directory);
        parent::tearDown();
    }

    /**
     * Both argument exposure and runtime checks use every installed model object.
     *
     * @return void
     */
    public function testReadWriteUsesRegistryAndRefreshesAfterReload(): void
    {
        $tool = new ModelComponentReadWriteTool($this->workbench, new UxonObject(['allowed_operations' => ['read']]));
        $getter = new ReflectionMethod($tool, 'getAllowedObjects');
        self::assertSame(['test.App.OBJECT', 'test.App.CHILD'], $getter->invoke($tool));
        self::assertStringContainsString('test.App.CHILD', $tool->getRules());
        $schema = json_decode($tool->getArguments()[0]->getCustomProperties()->getProperty('json_schema'), true);
        self::assertSame(['read'], $schema['enum']);
        $check = new ReflectionMethod($tool, 'checkObjectAllowed');
        $prompt = $this->createStub(TaskInterface::class);
        $check->invoke($tool, 'TEST.APP.CHILD', $prompt);
        $this->writeRegistry(['other' => ['model' => ['objects' => ['test.App.OTHER' => 'Replacement']]]]);
        $this->workbench->getComponentRegistry()->reload();
        self::assertSame(['test.App.OTHER'], $getter->invoke($tool));
        $this->expectException(AiToolRuntimeError::class);
        $check->invoke($tool, 'test.App.CHILD', $prompt);
    }

    /**
     * A registry tool must not allow replacing its automatic object boundaries.
     *
     * @return void
     */
    public function testRejectsObjectOverrides(): void
    {
        $this->expectException(UnexpectedValueException::class);
        new ModelComponentReadWriteTool($this->workbench, new UxonObject([
            'allowed_objects' => ['/^.*$/'], 'allowed_operations' => ['read']
        ]));
    }

    /**
     * Disabled operations are rejected before attempting to resolve any model object.
     *
     * @return void
     */
    public function testRejectsDisabledOperation(): void
    {
        $tool = new ModelComponentReadWriteTool($this->workbench, new UxonObject(['allowed_operations' => ['read']]));
        $this->expectException(AiToolRuntimeError::class);
        $tool->invoke($this->createStub(AiTaskHandlerInterface::class), $this->createStub(TaskInterface::class), ['create']);
    }

    /**
     * Missing or malformed registry objects cannot become an unrestricted tool.
     *
     * @param array $components
     * @return void
     */
    #[DataProvider('invalidRegistries')]
    public function testFailsClosedForInvalidRegistry(array $components): void
    {
        $this->writeRegistry($components);
        $tool = new ModelComponentReadWriteTool($this->workbench, new UxonObject(['allowed_operations' => ['read']]));
        $this->expectException(UnexpectedValueException::class);
        $tool->getRules();
    }

    /**
     * @return iterable<string,array{array}>
     */
    public static function invalidRegistries(): iterable
    {
        yield 'no models' => [['type' => ['name' => 'No model']]];
        yield 'empty objects' => [['type' => ['model' => ['objects' => []]]]];
        yield 'pattern is not an alias' => [['type' => ['model' => ['objects' => ['/^.*$/' => 'Not an object']]]]];
        yield 'list instead of map' => [['type' => ['model' => ['objects' => ['test.App.OBJECT']]]]];
    }

    /**
     * Hidden or non-editable writable attributes remain importable; read-only fields do not.
     *
     * @return void
     */
    public function testImportSchemaIncludesWritableFieldsWithStrictNullableRows(): void
    {
        $schema = $this->createSchema();
        self::assertSame(['UID', 'NAME', 'HIDDEN_CONFIG'], $schema->getAttributes());
        $json = $schema->generateJsonSchema();
        $validator = new Validator();
        $value = (object) ['object_alias' => 'test.App.OBJECT', 'rows' => [
            (object) ['UID' => null, 'NAME' => 'Changed', 'HIDDEN_CONFIG' => null]
        ]];
        $validator->validate(
            $value,
            json_decode(json_encode($json, JSON_THROW_ON_ERROR))
        );
        self::assertTrue($validator->isValid(), json_encode($validator->getErrors()));
        self::assertArrayHasKey('UID', $json['properties']['rows']['items']['properties']);
        self::assertArrayNotHasKey('READ_ONLY', $json['properties']['rows']['items']['properties']);
        self::assertSame(['UID', 'NAME', 'HIDDEN_CONFIG'], $json['properties']['rows']['items']['required']);
    }

    /**
     * Null must satisfy both the type and enum constraints for empty imported values.
     *
     * @return void
     */
    public function testImportSchemaAllowsNullEnumValues(): void
    {
        $schema = $this->createSchema();
        $object = $schema->getMetaObject();
        $attribute = new Attribute($object, 'Direction', 'DIRECTION');
        $attribute->setWritable(true);
        $attribute->setDataType(DataTypeFactory::createFromPrototype($this->workbench, SortingDirectionsDataType::class));
        $object->addAttribute($attribute);
        $json = json_decode(json_encode($schema->generateJsonSchema(), JSON_THROW_ON_ERROR));
        foreach ([null, 'ASC', 'not-a-direction'] as $direction) {
            $value = (object) ['object_alias' => 'test.App.OBJECT', 'rows' => [
                (object) ['UID' => null, 'NAME' => null, 'HIDDEN_CONFIG' => null, 'DIRECTION' => $direction]
            ]];
            $validator = new Validator();
            $validator->validate($value, $json);
            self::assertSame($direction !== 'not-a-direction', $validator->isValid(), json_encode($validator->getErrors()));
        }
    }

    /**
     * Import validation enforces registry membership and writable fields beyond advertised schemas.
     *
     * @param array $data
     * @param bool $valid
     * @return void
     */
    #[DataProvider('importPayloads')]
    public function testValidatesImportPayloads(array $data, bool $valid): void
    {
        $tool = $this->createImportTool();
        if (! $valid) {
            $this->expectException(InvalidArgumentException::class);
        }
        (new ReflectionMethod($tool, 'validateImportData'))->invoke($tool, $data);
        if ($valid) {
            self::assertTrue($valid);
        }
    }

    /**
     * @return iterable<string,array{array,bool}>
     */
    public static function importPayloads(): iterable
    {
        $sheet = ['object_alias' => 'test.App.OBJECT', 'rows' => [['NAME' => 'New']]];
        yield 'create' => [$sheet, true];
        yield 'partial update and hidden writable field' => [array_replace($sheet, [
            'rows' => [['UID' => '123', 'HIDDEN_CONFIG' => 'Changed']]
        ]), true];
        yield 'unregistered object' => [array_replace($sheet, ['object_alias' => 'test.App.SECRET']), false];
        yield 'read-only object' => [array_replace($sheet, ['object_alias' => 'test.App.CHILD']), false];
        yield 'read-only attribute' => [array_replace($sheet, ['rows' => [['READ_ONLY' => 'Changed']]]), false];
        yield 'relation path' => [array_replace($sheet, ['rows' => [['CHILD__NAME' => 'Changed']]]), false];
        yield 'filters forbidden' => [$sheet + ['filters' => []], false];
        yield 'column overrides forbidden' => [$sheet + ['columns' => []], false];
        yield 'positional rows forbidden' => [array_replace($sheet, ['rows' => [['New']]]), false];
        yield 'empty rows forbidden' => [array_replace($sheet, ['rows' => []]), false];
        yield 'nested sheet forbidden' => [array_replace($sheet, ['rows' => [
            ['HIDDEN_CONFIG' => ['object_alias' => 'test.App.CHILD', 'rows' => [['NAME' => 'Nested']]]]
        ]]), false];
    }

    /**
     * Both a single sheet and a batch are advertised even with only one writable object.
     *
     * @return void
     */
    public function testImportArgumentSupportsSingleAndBatch(): void
    {
        $schema = (new ReflectionMethod(ModelComponentImportTool::class, 'getDataSheetArgumentSchema'))
            ->invoke($this->createImportTool());
        foreach ([
            (object) ['object_alias' => 'test.App.OBJECT', 'rows' => [
                (object) ['UID' => null, 'NAME' => 'New', 'HIDDEN_CONFIG' => null]
            ]],
            [(object) ['object_alias' => 'test.App.OBJECT', 'rows' => [
                (object) ['UID' => '123', 'NAME' => 'Changed', 'HIDDEN_CONFIG' => null]
            ]]]
        ] as $value) {
            $validator = new Validator();
            $validator->validate($value, json_decode(json_encode($schema, JSON_THROW_ON_ERROR)));
            self::assertTrue($validator->isValid(), json_encode($validator->getErrors()));
        }
    }

    /**
     * Builds real in-memory attributes without a model loader or database.
     *
     * @return DataSheetSchema
     */
    private function createSchema(): DataSheetSchema
    {
        $object = new MetaObject(new Model($this->workbench));
        $object->setAlias('OBJECT');
        $object->setNamespace('test.App');
        foreach (['UID', 'NAME', 'HIDDEN_CONFIG', 'READ_ONLY'] as $alias) {
            $attribute = new Attribute($object, $alias, $alias);
            $attribute->setDataType(DataTypeFactory::createFromPrototype($this->workbench, StringDataType::class));
            $attribute->setWritable(! in_array($alias, ['UID', 'READ_ONLY'], true));
            $attribute->setEditable(false);
            $attribute->setHidden($alias === 'HIDDEN_CONFIG');
            $object->addAttribute($attribute);
        }
        $object->setUidAttributeAlias('UID');
        return DataSheetSchema::createFromModelObject($object);
    }

    /**
     * Supplies resolved schemas locally; persistence and authorization need application tests.
     *
     * @return ModelComponentImportTool
     */
    private function createImportTool(): ModelComponentImportTool
    {
        $tool = new ModelComponentImportTool($this->workbench);
        (new ReflectionProperty($tool, 'componentDataSchemas'))->setValue($tool, ['test.app.object' => $this->createSchema()]);
        return $tool;
    }

    /**
     * Persists only an isolated registry fixture, never the installation's real config.
     *
     * @param array $components
     * @return void
     */
    private function writeRegistry(array $components): void
    {
        $this->filesystem->dumpFile(
            $this->directory . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'ComponentRegistry.config.json',
            json_encode(['COMPONENTS' => $components, 'SOURCES' => new \stdClass()], JSON_THROW_ON_ERROR)
        );
    }
}
