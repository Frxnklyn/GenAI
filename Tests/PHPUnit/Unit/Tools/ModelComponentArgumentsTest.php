<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Tools;

use axenox\GenAI\AI\Tools\ModelComponentImportTool;
use axenox\GenAI\AI\Tools\ModelComponentInfoTool;
use axenox\GenAI\AI\Tools\ModelPrototypeSearchTool;
use axenox\GenAI\AI\Tools\ModelSearchTool;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\ModelComponentDataType;
use exface\Core\Exceptions\DataTypes\DataTypeValidationError;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Interfaces\Tasks\TaskInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Checks registry-backed component arguments and restrictions without invoking model queries.
 */
class ModelComponentArgumentsTest extends TestCase
{
    private string $directory;
    private Workbench $workbench;
    private Filesystem $filesystem;

    /**
     * {@inheritDoc}
     * @see \PHPUnit\Framework\TestCase::setUp()
     */
    protected function setUp() : void
    {
        parent::setUp();
        $this->filesystem = new Filesystem();
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'genai-component-arguments-' . bin2hex(random_bytes(8));
        $this->filesystem->mkdir($this->directory);
        $this->workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'model-component-arguments-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        (new \ReflectionProperty(Workbench::class, 'installation_path'))->setValue($this->workbench, $this->directory);
        $this->filesystem->dumpFile(
            $this->directory . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'ComponentRegistry.config.json',
            json_encode([
                'COMPONENTS' => [
                    'object' => [
                        'search_prototype_data' => ['object_alias' => 'exface.Core.OBJECT'],
                        'save_component_data' => ['object_alias' => 'exface.Core.OBJECT', 'columns' => [['attribute_alias' => 'UID'], ['attribute_alias' => 'NAME']]]
                    ],
                    'agent' => [
                        'search_prototype_data' => ['object_alias' => 'test.App.AGENT_PROTOTYPE'],
                        'save_component_data' => [
                            'object_alias' => 'test.App.AGENT',
                            'columns' => [
                                ['attribute_alias' => 'UID'],
                                ['attribute_alias' => 'NAME'],
                                ['attribute_alias' => 'CONFIG_UXON'],
                                ['attribute_alias' => 'VERSION', 'nested_data' => ['object_alias' => 'test.App.VERSION', 'columns' => [['attribute_alias' => 'VERSION']]]]
                            ]
                        ]
                    ]
                ],
                'SOURCES' => ['exface.Core' => ['object'], 'axenox.GenAI' => ['agent']]
            ], JSON_THROW_ON_ERROR)
        );
    }

    /**
     * {@inheritDoc}
     * @see \PHPUnit\Framework\TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        $this->filesystem->remove($this->directory);
        parent::tearDown();
    }

    /**
     * Both tools advertise installed component values through the shared data type.
     *
     * @return void
     */
    public function testUsesSharedEnumAndBindsRegisteredComponents() : void
    {
        $info = new ModelComponentInfoTool($this->workbench);
        $search = new ModelSearchTool($this->workbench);
        foreach ([$info, $search] as $tool) {
            foreach ($tool->getArguments() as $parameter) {
                if ($parameter->getName() === 'component') {
                    self::assertInstanceOf(ModelComponentDataType::class, $parameter->getDataType());
                    self::assertSame(['object', 'agent'], $parameter->getDataType()->getValues());
                }
            }
        }
        self::assertSame(['agent', 'test.App.AGENT'], $info->normalizeArguments([
            'component' => 'agent',
            'selector' => 'test.App.AGENT'
        ]));
        self::assertSame(['query', 'agent', null, null], $search->normalizeArguments([
            'search_query' => 'query',
            'component' => 'agent'
        ]));
    }

    /**
     * Component arguments continue to reject values absent from the registry.
     *
     * @return void
     */
    public function testRejectsUnregisteredComponentArguments() : void
    {
        $tool = new ModelComponentInfoTool($this->workbench);
        $this->expectException(DataTypeValidationError::class);
        $tool->normalizeArguments(['component' => 'unknown', 'selector' => 'test.App.UNKNOWN']);
    }

    /**
     * Existing argument customization can still restrict component enum values.
     *
     * @return void
     */
    public function testSupportsConfiguredComponentSubset() : void
    {
        $tool = new ModelComponentInfoTool($this->workbench, new UxonObject([
            'arguments' => [
                ['data_type' => [
                    'alias' => ModelComponentDataType::class,
                    'values' => ['agent' => 'agent']
                ]]
            ]
        ]));
        self::assertSame(['agent'], $tool->getArguments()[0]->getDataType()->getValues());
        $this->expectException(DataTypeValidationError::class);
        $tool->normalizeArguments(['component' => 'object', 'selector' => 'test.App.OBJECT']);
    }

    /**
     * `allowed_apps` narrows the advertised components and is enforced again on invocation.
     *
     * @return void
     */
    public function testAllowedAppsRestrictComponentArgumentsAndInvocation() : void
    {
        $restriction = new UxonObject(['allowed_apps' => ['axenox.genai']]);
        $info = new ModelComponentInfoTool($this->workbench, $restriction);
        $search = new ModelSearchTool($this->workbench, $restriction);
        $prototypes = new ModelPrototypeSearchTool($this->workbench, $restriction);
        // The prototype search enum uses a metamodel data type alias, so only its invocation is checked here
        foreach ([$info, $search] as $tool) {
            foreach ($tool->getArguments() as $parameter) {
                if ($parameter->getName() === 'component') {
                    self::assertSame(['agent'], $parameter->getDataType()->getValues(), get_class($tool));
                }
            }
        }

        // Calls bypassing the argument schema are rejected before any lookup
        foreach ([[$info, ['object', 'exface.Core.USER']], [$prototypes, ['Read', 'object', null, null]]] as [$tool, $arguments]) {
            try {
                $tool->invoke($this->createStub(AiTaskHandlerInterface::class), $this->createStub(TaskInterface::class), $arguments);
                self::fail('Expected component "object" to be rejected by ' . get_class($tool));
            } catch (AiToolRuntimeError $e) {
                self::assertStringContainsString('not allowed', $e->getMessage());
            }
        }
    }

    /**
     * Listed components and components of allowed apps are combined, unknown component keys are reported.
     *
     * @return void
     */
    public function testAllowedComponentsCombineWithAppsAndRejectUnknownKeys() : void
    {
        $tool = new ModelComponentInfoTool($this->workbench, new UxonObject([
            'allowed_components' => ['object'],
            'allowed_apps' => ['axenox.GenAI']
        ]));
        self::assertSame(['object', 'agent'], $tool->getArguments()[0]->getDataType()->getValues());

        $tool = new ModelComponentInfoTool($this->workbench, new UxonObject([
            'name' => 'Info',
            'allowed_components' => ['agent', 'unknown_type']
        ]));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown_type');
        $tool->getArguments();
    }

    /**
     * The import tool rejects data, that does not match a save template of an allowed component, before writing.
     *
     * @param array<string,mixed> $config
     * @param array<array-key,mixed> $payload
     * @param string $expectedError
     * @return void
     */
    #[DataProvider('invalidImports')]
    public function testImportRejectsDataOutsideAllowedSaveTemplates(array $config, array $payload, string $expectedError) : void
    {
        $tool = new ModelComponentImportTool($this->workbench, new UxonObject(array_merge(['name' => 'Save'], $config)));
        $result = $tool->invoke($this->createStub(AiTaskHandlerInterface::class), $this->createStub(TaskInterface::class), [$payload]);

        self::assertCount(1, $result->getExceptions());
        self::assertStringContainsString($expectedError, (string) $result);
    }

    /**
     * @return iterable<string,array{array<string,mixed>,array<array-key,mixed>,string}>
     */
    public static function invalidImports() : iterable
    {
        $agent = ['object_alias' => 'test.App.AGENT', 'rows' => [['NAME' => 'Agent']]];
        yield 'component not allowed' => [['allowed_components' => ['agent']], ['object_alias' => 'exface.Core.OBJECT', 'rows' => [['NAME' => 'X']]], 'not an allowed component'];
        yield 'object without component' => [[], ['object_alias' => 'exface.Core.PAGE', 'rows' => [['NAME' => 'X']]], 'not an allowed component'];
        yield 'column outside template' => [[], ['object_alias' => 'test.App.AGENT', 'rows' => [['NAME' => 'A', 'CREATED_BY_USER' => '0x1']]], 'Column `CREATED_BY_USER` is not allowed'];
        yield 'additional sheet property' => [[], $agent + ['filters' => ['operator' => 'AND']], 'Property `filters` is not allowed'];
        yield 'nested data in plain column' => [[], ['object_alias' => 'test.App.AGENT', 'rows' => [['CONFIG_UXON' => ['object_alias' => 'test.App.VERSION', 'rows' => []]]]], 'does not accept nested data'];
        yield 'invalid nested column' => [[], ['object_alias' => 'test.App.AGENT', 'rows' => [['VERSION' => ['object_alias' => 'test.App.VERSION', 'rows' => [['UID' => '0x1']]]]]], 'test.App.AGENT.rows[0].VERSION'];
        yield 'any invalid sheet blocks all' => [[], [$agent, ['object_alias' => 'exface.Core.PAGE', 'rows' => []]], 'exface.Core.PAGE'];
        yield 'malformed batch item blocks all' => [[], [$agent, 'not a DataSheet'], 'Invalid DataSheet at index 1'];
        yield 'empty sheet rejected' => [[], ['object_alias' => 'test.App.AGENT', 'rows' => []], 'at least one row'];
    }

    /**
     * Template-conform data including nested data and UXON values passes the validation.
     *
     * @return void
     */
    public function testImportAcceptsDataMatchingSaveTemplate() : void
    {
        $tool = new ModelComponentImportTool($this->workbench, new UxonObject(['name' => 'Save', 'allowed_apps' => ['axenox.GenAI']]));
        $validate = new \ReflectionMethod($tool, 'validateAgainstSaveTemplates');
        $validate->invoke($tool, [
            'object_alias' => 'test.App.AGENT',
            'rows' => [[
                'UID' => null,
                'NAME' => 'Agent',
                'CONFIG_UXON' => ['tools' => ['Time' => ['alias' => 'axenox.GenAI.GetTimeTool']]],
                'VERSION' => ['object_alias' => 'test.App.VERSION', 'rows' => [['VERSION' => '1.0']]]
            ]]
        ], $this->createStub(TaskInterface::class));
        $this->addToAssertionCount(1);
    }
}
