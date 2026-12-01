<?php

namespace axenox\GenAI\Tests\PHPUnit\Unit\Concepts;

use axenox\GenAI\AI\Concepts\AppFolderConcept;
use axenox\GenAI\Interfaces\AiAgentInterface;
use axenox\GenAI\Interfaces\AiPromptInterface;
use exface\Core\CommonLogic\ComponentRegistry;
use exface\Core\CommonLogic\Workbench;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Checks prompt rendering against a component registry in an isolated installation.
 */
class AppFolderConceptTest extends TestCase
{
    private string $installationPath;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        parent::setUp();
        $this->installationPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'genai-app-folders-' . bin2hex(random_bytes(8));
    }

    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        (new Filesystem())->remove($this->installationPath);
        parent::tearDown();
    }

    /**
     * Renders only registered prototype folder paths and does not invent suffixes.
     */
    public function testRendersRegisteredPrototypeFoldersWithOptionalSuffixes() : void
    {
        $concept = $this->createConcept([
            'custom' => ['name' => 'Custom', 'prototypes' => ['app_subfolder' => 'Custom/Classes']],
            'object' => ['name' => 'Meta object'],
            'action' => ['name' => 'Action', 'prototypes' => ['app_subfolder' => 'Actions', 'class_suffix' => 'Action']],
            'custom_parent' => ['name' => 'Custom base', 'prototypes' => ['app_subfolder' => 'Custom']],
            'no_folder' => ['name' => 'No folder', 'prototypes' => ['class_suffix' => 'Ignored']],
            'blank_suffix' => [
                'name' => 'Report',
                'prototypes' => ['app_subfolder' => 'Reports', 'class_suffix' => ''],
            ],
        ]);

        self::assertSame([
            'app_folders' => "- `Actions` - contains Action prototypes. Classes have the `Action` suffix.\n"
                . "- `Custom` - contains Custom base prototypes.\n"
                . "- `Custom/Classes` - contains Custom prototypes.\n"
                . '- `Reports` - contains Report prototypes.',
        ], $concept->resolve(['app_folders']));
    }

    /**
     * Explains when no prototype folders are registered.
     */
    public function testReportsWhenNoPrototypeFoldersAreRegistered() : void
    {
        $concept = $this->createConcept(['object' => ['name' => 'Meta object']]);

        self::assertSame(
            ['app_folders' => 'No prototype folders are registered.'],
            $concept->resolve(['app_folders'])
        );
    }

    /**
     * Uses the real registry reader without reading or changing the host installation.
     *
     * @param array<string, array<string, mixed>> $components
     * @return AppFolderConcept
     */
    private function createConcept(array $components) : AppFolderConcept
    {
        (new Filesystem())->dumpFile(
            $this->installationPath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR
                . ComponentRegistry::CONFIG_FILENAME,
            json_encode([ComponentRegistry::CONFIG_COMPONENTS => $components], JSON_THROW_ON_ERROR)
        );
        // The constructor reads the host configuration before the test can set the installation path.
        $workbenchClass = new \ReflectionClass(Workbench::class);
        $workbench = $workbenchClass->newInstanceWithoutConstructor();
        $workbenchClass->getProperty('installation_path')->setValue($workbench, $this->installationPath);
        $agent = $this->createStub(AiAgentInterface::class);
        $agent->method('getWorkbench')->willReturn($workbench);

        return new AppFolderConcept($agent, $this->createStub(AiPromptInterface::class), 'app_folders');
    }
}
