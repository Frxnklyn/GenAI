<?php

namespace axenox\GenAI\Tests\PHPUnit\Unit\Concepts;

use axenox\GenAI\AI\Concepts\AppsInstalledConcept;
use axenox\GenAI\Interfaces\AiAgentInterface;
use axenox\GenAI\Interfaces\AiPromptInterface;
use exface\Core\CommonLogic\Filemanager;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the app inventory rendered in agent instructions.
 */
class AppsInstalledConceptTest extends TestCase
{
    /**
     * Includes app metadata and configured intros, but only links to existing optional files.
     */
    public function testRendersAppInventoryWithOptionalLinks() : void
    {
        $vendor = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'genai-apps-' . bin2hex(random_bytes(8));
        $app = $vendor . '/example/catalog';

        try {
            mkdir($app . '/Docs', 0700, true);
            mkdir($app . '/.github');
            touch($app . '/Docs/index.md');
            touch($app . '/.github/copilot-instructions.md');

            $concept = $this->createConcept($vendor, [
                [
                    'NAME' => 'Catalog',
                    'ALIAS' => 'example.Catalog',
                    'PACKAGE' => 'example/catalog',
                    'FOLDER' => 'example/Catalog',
                    'DESCRIPTION' => "Product inventory\nand pricing",
                    'DOCS_INTRO' => 'example/catalog/Docs/Getting started (guide+FAQ).md',
                ],
                [
                    'NAME' => 'Imports',
                    'ALIAS' => 'example.Imports',
                    'PACKAGE' => 'example/imports',
                    'FOLDER' => 'example/Imports',
                    'DESCRIPTION' => null,
                    'DOCS_INTRO' => 'https://example.com/intro?section=imports#setup',
                ],
                [
                    'NAME' => 'Reports',
                    'ALIAS' => 'example.Reports',
                    'PACKAGE' => 'example/reports',
                    'FOLDER' => 'example/Reports',
                ],
            ]);

            $expected = <<<'MARKDOWN'
                - **Catalog** (`example.Catalog`) - Vendor path: `example/catalog`
                  - Description: Product inventory and pricing
                  - Links: [Docs index](api/docs/example/catalog/Docs/index.md), [Copilot instructions](api/docs/example/catalog/.github/copilot-instructions.md), [Introduction](api/docs/example/catalog/Docs/Getting%20started%20%28guide%2BFAQ%29.md)
                - **Imports** (`example.Imports`) - Vendor path: `example/imports`
                  - Links: [Introduction](https://example.com/intro?section=imports#setup)
                - **Reports** (`example.Reports`) - Vendor path: `example/reports`
                MARKDOWN;
            self::assertSame(
                ['installed_apps' => str_replace("\r\n", "\n", $expected)],
                $concept->resolve(['installed_apps'])
            );
        } finally {
            foreach ([$app . '/Docs/index.md', $app . '/.github/copilot-instructions.md'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            foreach ([$app . '/Docs', $app . '/.github', $app, dirname($app), $vendor] as $folder) {
                if (is_dir($folder)) {
                    rmdir($folder);
                }
            }
        }
    }

    /**
     * Keeps the data read independent of the test installation while checking real file existence.
     *
     * @param string $vendor
     * @param array<array<string, string|null>> $apps
     * @return AppsInstalledConcept
     */
    private function createConcept(string $vendor, array $apps) : AppsInstalledConcept
    {
        $filemanager = $this->createMock(Filemanager::class);
        $filemanager->method('getPathToVendorFolder')->willReturn($vendor);
        $workbench = $this->createMock(WorkbenchInterface::class);
        $workbench->method('filemanager')->willReturn($filemanager);
        $agent = $this->createMock(AiAgentInterface::class);
        $agent->method('getWorkbench')->willReturn($workbench);

        $concept = $this->getMockBuilder(AppsInstalledConcept::class)
            ->setConstructorArgs([
                $agent,
                $this->createStub(AiPromptInterface::class),
                'installed_apps',
                new UxonObject(['alias' => 'axenox.GenAI.AppsInstalledConcept']),
            ])
            ->onlyMethods(['readInstalledApps'])
            ->getMock();
        $concept->method('readInstalledApps')->willReturn($apps);
        return $concept;
    }
}
