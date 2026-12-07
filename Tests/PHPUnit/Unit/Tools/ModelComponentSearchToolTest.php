<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Tools;

use axenox\GenAI\AI\Tools\ModelComponentSearchTool;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\JsonDataType;
use exface\Core\Interfaces\Tasks\TaskInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Exercises component discovery against a real, temporary installation registry.
 * 
 * @author GitHub Copilot
 */
class ModelComponentSearchToolTest extends TestCase
{
    private string $directory;
    private Workbench $workbench;
    private Filesystem $filesystem;
    private array $components;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->filesystem = new Filesystem();
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'genai-component-search-' . bin2hex(random_bytes(8));
        $this->filesystem->mkdir($this->directory);
        $this->workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        (new \ReflectionProperty(Workbench::class, 'installation_path'))->setValue($this->workbench, $this->directory);
        $this->components = [
            'object' => ['name' => 'Objects', 'description' => 'Contains ai_ in metadata, not in its key.'],
            'ai_agent' => [
                'name' => 'AI agents',
                'model' => ['objects' => ['test.App.AGENT' => 'Agent definitions']],
                'prototypes' => ['app_subfolder' => 'AI/Agents'],
                'custom_metadata' => ['enabled' => false, 'count' => 0, 'optional' => null]
            ],
            'ai_tool' => ['name' => 'AI tools', 'uxon_properties' => ['tools']],
            'empty' => (object) []
        ];
        $this->filesystem->dumpFile(
            $this->directory . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'ComponentRegistry.config.json',
            json_encode([
                'COMPONENTS' => $this->components,
                'SOURCES' => ['exface.Core' => ['object'], 'test.App' => ['ai_agent', 'ai_tool', 'empty']]
            ], JSON_THROW_ON_ERROR)
        );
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
     * Key searches ignore case and surrounding spaces, preserving all matching metadata.
     *
     * @return void
     */
    public function testSearchMatchesOnlyComponentKeys(): void
    {
        $tool = new ModelComponentSearchTool($this->workbench);
        $result = $tool->invoke(
            $this->createStub(AiTaskHandlerInterface::class),
            $this->createStub(TaskInterface::class),
            $tool->normalizeArguments(['search_query' => ' AI_ '])
        );

        self::assertInstanceOf(JsonDataType::class, $tool->getReturnDataType());
        self::assertSame(
            array_intersect_key($this->components, array_flip(['ai_agent', 'ai_tool'])),
            json_decode($result->getValue(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Empty, omitted and whitespace-only queries return all component entries, not source bookkeeping.
     *
     * @return void
     */
    public function testEmptyQueriesReturnEntireRegistry(): void
    {
        $tool = new ModelComponentSearchTool($this->workbench, new UxonObject([
            'alias' => 'axenox.GenAI.ModelComponentSearchTool'
        ]));
        foreach ([[], ['search_query' => ''], ['search_query' => " \t\n"], ['search_query' => null]] as $arguments) {
            $result = $tool->invoke(
                $this->createStub(AiTaskHandlerInterface::class),
                $this->createStub(TaskInterface::class),
                $tool->normalizeArguments($arguments)
            );
            self::assertEquals(
                json_decode(json_encode($this->components, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR),
                json_decode($result->getValue(), false, 512, JSON_THROW_ON_ERROR)
            );
        }
    }

    /**
     * Wildcards are literal and an unmatched search returns an empty JSON object.
     *
     * @return void
     */
    public function testNoMatchesReturnEmptyObject(): void
    {
        $tool = new ModelComponentSearchTool($this->workbench);
        foreach (['missing', '*', 'ai.*'] as $query) {
            $result = $tool->invoke(
                $this->createStub(AiTaskHandlerInterface::class),
                $this->createStub(TaskInterface::class),
                $tool->normalizeArguments(['search_query' => $query])
            );
            self::assertSame('{}', $result->getValue());
        }
    }

    /**
     * Structured input must fail explicitly instead of returning the whole registry.
     *
     * @return void
     */
    public function testRejectsStructuredSearchQuery(): void
    {
        $tool = new ModelComponentSearchTool($this->workbench);
        $arguments = $tool->normalizeArguments(['search_query' => ['ai_']]);
        $this->expectException(AiToolRuntimeError::class);
        $tool->invoke(
            $this->createStub(AiTaskHandlerInterface::class),
            $this->createStub(TaskInterface::class),
            $arguments
        );
    }
}
