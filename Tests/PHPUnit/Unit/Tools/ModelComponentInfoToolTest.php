<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Tools;

use axenox\GenAI\AI\Tools\ModelComponentInfoTool;
use axenox\GenAI\Exceptions\AiToolRuntimeWarning;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\CommonLogic\Selectors\MetaObjectSelector;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\Model\MetaObjectNotFoundError;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Exceptions\UiPage\UiPageNotFoundError;
use exface\Core\Facades\DocsFacade\MarkdownPrinters\ObjectMarkdownPrinter;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Exercises recoverable component lookup failures through a real component registry.
 */
class ModelComponentInfoToolTest extends TestCase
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
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'genai-component-info-' . bin2hex(random_bytes(8));
        $this->filesystem->mkdir($this->directory);
        $this->workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        (new \ReflectionProperty(Workbench::class, 'installation_path'))->setValue($this->workbench, $this->directory);
        $this->filesystem->dumpFile(
            $this->directory . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'ComponentRegistry.config.json',
            json_encode([
                'COMPONENTS' => [
                    'object' => [
                        'selector' => [
                            'class' => MetaObjectSelector::class,
                            'factory' => self::class . '::loadComponent'
                        ],
                        'documentation' => ['markdown_printer_class' => ObjectMarkdownPrinter::class]
                    ],
                    'undocumented' => (object) []
                ]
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
     * Supplies typed factory failures without loading a persisted metamodel.
     *
     * @param MetaObjectSelector $selector
     * @return object
     */
    public static function loadComponent(MetaObjectSelector $selector): object
    {
        switch ((string) $selector) {
            case 'test.App.MissingObject':
                throw new MetaObjectNotFoundError('Requested object not found');
            case 'test.App.MissingPage':
                throw new UiPageNotFoundError('Requested page not found');
            default:
                throw new RuntimeException('Component storage unavailable');
        }
    }

    /**
     * Missing components become warnings with their original diagnostics preserved.
     *
     * @return void
     */
    public function testMissingComponentsAreRecoverableWarnings(): void
    {
        $tool = new ModelComponentInfoTool($this->workbench);
        $task = $this->createStub(TaskInterface::class);
        foreach ([
            'test.App.MissingObject' => MetaObjectNotFoundError::class,
            'test.App.MissingPage' => UiPageNotFoundError::class
        ] as $selector => $exceptionClass) {
            try {
                $tool->invoke($this->createStub(AiTaskHandlerInterface::class), $task, ['object', $selector]);
                self::fail('Expected a recoverable warning for the missing component');
            } catch (AiToolRuntimeWarning $warning) {
                self::assertSame(LoggerInterface::WARNING, $warning->getLogLevel());
                self::assertInstanceOf($exceptionClass, $warning->getPrevious());
                self::assertSame($warning->getPrevious()->getMessage(), $warning->getMessage());
                self::assertSame($tool, $warning->getTool());
                self::assertSame($task, $warning->getPrompt());
            }
        }
    }

    /**
     * Components without a documentation provider remain recoverable.
     *
     * @return void
     */
    public function testUnavailableDocumentationRemainsAWarning(): void
    {
        $tool = new ModelComponentInfoTool($this->workbench);
        $this->expectException(AiToolRuntimeWarning::class);
        $this->expectExceptionMessage('No documentation found for component undocumented with selector test.App.Object');
        $tool->invoke(
            $this->createStub(AiTaskHandlerInterface::class),
            $this->createStub(TaskInterface::class),
            ['undocumented', 'test.App.Object']
        );
    }

    /**
     * Operational failures must not be downgraded to missing-component warnings.
     *
     * @return void
     */
    public function testUnexpectedFailuresAreNotDowngraded(): void
    {
        $tool = new ModelComponentInfoTool($this->workbench);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Component storage unavailable');
        $tool->invoke(
            $this->createStub(AiTaskHandlerInterface::class),
            $this->createStub(TaskInterface::class),
            ['object', 'test.App.Unavailable']
        );
    }
}
