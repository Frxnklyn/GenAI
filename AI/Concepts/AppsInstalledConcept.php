<?php

namespace axenox\GenAI\AI\Concepts;

use axenox\GenAI\Common\AbstractConcept;
use exface\Core\DataTypes\FilePathDataType;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\Facades\DocsFacade;
use exface\Core\Factories\DataSheetFactory;

/**
 * Lists installed apps and links to their documentation in agent instructions.
 * 
 * Use this concept to help the agent identify which app to work with. It lists
 * each app's name, alias, vendor-relative path and description, plus available
 * links to its docs index, Copilot instructions and configured introduction.
 * It does not include the contents of the linked files or add any tools.
 * 
 * ```json
 * {
 *   "instructions": "Use this inventory to identify the relevant app:\n\n[#installed_apps#]",
 *   "concepts": {
 *     "installed_apps": {"alias": "axenox.GenAI.AppsInstalledConcept"}
 *   }
 * }
 * 
 * ```
 */
class AppsInstalledConcept extends AbstractConcept
{
    /**
     * {@inheritDoc}
     * @see AbstractConcept::getOutput()
     */
    protected function getOutput() : string
    {
        $apps = $this->readInstalledApps();
        if ($apps === []) {
            return 'No installed apps found.';
        }

        $vendorPath = $this->getWorkbench()->filemanager()->getPathToVendorFolder();
        $entries = [];
        foreach ($apps as $app) {
            // Older apps may still use the original case of their alias as their folder name.
            $path = $app['PACKAGE'];
            if (! is_dir(FilePathDataType::join([$vendorPath, $path]))
                && is_dir(FilePathDataType::join([$vendorPath, $app['FOLDER']]))) {
                $path = $app['FOLDER'];
            }

            $name = MarkdownDataType::escapeString($app['NAME']);
            $alias = MarkdownDataType::escapeCodeInline($app['ALIAS']);
            $vendorRelativePath = MarkdownDataType::escapeCodeInline($path);
            $description = trim(str_replace(["\r\n", "\n", "\r"], ' ', $app['DESCRIPTION'] ?? ''));

            $links = [];
            $optionalFiles = [
                'Docs index' => 'Docs/index.md',
                'Copilot instructions' => '.github/copilot-instructions.md',
            ];
            foreach ($optionalFiles as $label => $file) {
                $filePath = $path . '/' . $file;
                if (is_file(FilePathDataType::join([$vendorPath, $filePath]))) {
                    $links[] = MarkdownDataType::buildMarkdownLink($label, $this->buildDocsUrl($filePath));
                }
            }

            $intro = trim($app['DOCS_INTRO'] ?? '');
            if ($intro !== '') {
                // DOCS_INTRO normally stores a vendor-relative path, but may already be a URL.
                if (! preg_match('~^(https?://|/?api/docs/)~i', $intro)) {
                    $intro = $this->buildDocsUrl($intro);
                }
                $links[] = MarkdownDataType::buildMarkdownLink('Introduction', $intro);
            }


            $entry = "- **{$name}** - `$alias`";
            if ($description !== '') {
                $entry .= " - " . MarkdownDataType::escapeString($description);
            }
            $entry .=       "\n   - Path in vendor folder: `$vendorRelativePath`";
            if ($links !== []) {
                $entry .=   "\n  - Links: " . implode(', ', $links);
            }
            
            $entries[] = $entry;
        }

        return implode("\n", $entries);
    }

    /**
     * Reads the Workbench app registry in alias order.
     * 
     * @return array<array<string, string|null>>
     */
    protected function readInstalledApps() : array
    {
        $sheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'exface.Core.APP');
        foreach (['NAME', 'ALIAS', 'PACKAGE', 'FOLDER'] as $attribute) {
            $sheet->getColumns()->addFromExpression($attribute);
        }
        // Older Core models do not have these optional app metadata fields.
        foreach (['DESCRIPTION', 'DOCS_INTRO'] as $attribute) {
            if ($sheet->getMetaObject()->hasAttribute($attribute)) {
                $sheet->getColumns()->addFromExpression($attribute);
            }
        }
        $sheet->getSorters()->addFromString('ALIAS');
        $sheet->dataRead();

        return $sheet->getRows();
    }

    /**
     * Builds a Docs facade URL from a raw vendor-relative path.
     * 
     * @param string $path
     * @return string
     */
    private function buildDocsUrl(string $path) : string
    {
        $segments = explode('/', FilePathDataType::normalize($path, '/'));
        return DocsFacade::buildUrlToFile(implode('/', array_map('rawurlencode', $segments)));
    }
}