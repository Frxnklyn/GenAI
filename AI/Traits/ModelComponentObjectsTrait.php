<?php
namespace axenox\GenAI\AI\Traits;

use exface\Core\Exceptions\UnexpectedValueException;

/**
 * Resolves the shared object catalogue from the installed component registry.
 */
trait ModelComponentObjectsTrait
{
    /**
     * Returns exact object aliases and guidance, never patterns or unrestricted access.
     *
     * @return array<string,string>
     */
    protected function getModelObjects(): array
    {
        $objects = [];
        $registry = $this->getWorkbench()->getComponentRegistry();
        foreach ($registry->getComponentKeys('model') as $component) {
            foreach ($registry->getComponentObjects($component) as $alias => $description) {
                if (! is_string($alias) || ! preg_match('/^[a-z0-9_]+\.[a-z0-9_]+\.[a-z0-9_]+$/iD', $alias)
                    || ! is_string($description)
                ) {
                    throw new UnexpectedValueException('Invalid model.objects entry for component "' . $component . '".');
                }
                $objects[$alias] = $description;
            }
        }
        if ($objects === []) {
            throw new UnexpectedValueException('No model objects are configured in the component registry.');
        }
        return $objects;
    }
}
