<?php

namespace axenox\GenAI\AI\Concepts;

use axenox\GenAI\Common\AbstractConcept;
use exface\Core\DataTypes\MarkdownDataType;

/**
 * Lists registered prototype folders so an agent knows where to find or place PHP classes.
 * 
 * Place this concept in the instructions of an agent that works with app code.
 * It lists folders relative to an app's root, with the type of prototype and
 * the class name suffix when one is registered. It does not list individual files.
 * 
 * ```json
 * {
 *   "instructions": "Use these folders to find or place prototype classes:\n\n[#app_folders#]",
 *   "concepts": {
 *     "app_folders": {"alias": "axenox.GenAI.AppFolderConcept"}
 *   }
 * }
 * 
 * ```
 */
class AppFolderConcept extends AbstractConcept
{
    /**
     * {@inheritDoc}
     * @see AbstractConcept::getOutput()
     */
    protected function getOutput() : string
    {
        $registry = $this->getWorkbench()->getComponentRegistry();
        $names = $registry->getComponentNames();
        $folders = [];
        $entries = [];

        foreach ($registry->getComponentKeys('prototypes') as $key) {
            $prototype = $registry->getComponentProperty($key, 'prototypes');
            $folder = $prototype['app_subfolder'] ?? null;
            if (! is_string($folder) || trim($folder) === '') {
                continue;
            }

            $path = MarkdownDataType::escapeCodeInline($folder);
            $name = MarkdownDataType::escapeString($names[$key]);
            $entry = "- {$path} - contains {$name} prototypes.";
            $suffix = $prototype['class_suffix'] ?? null;
            if (is_string($suffix) && trim($suffix) !== '') {
                $entry .= ' Classes have the ' . MarkdownDataType::escapeCodeInline($suffix) . ' suffix.';
            }
            $folders[] = $folder;
            $entries[] = $entry;
        }

        array_multisort($folders, SORT_STRING, $entries, SORT_STRING);
        return $entries === [] ? 'No prototype folders are registered.' : implode("\n", $entries);
    }
}
