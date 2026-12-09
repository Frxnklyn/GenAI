<?php
namespace axenox\GenAI\AI\Traits;

use axenox\GenAI\Exceptions\AiToolRuntimeError;
use exface\Core\CommonLogic\Actions\ServiceParameter;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Interfaces\DataTypes\EnumDataTypeInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;

/**
 * Restricts the model component types (keys of the component registry) a tool may work with.
 * 
 * Without `allowed_apps` and `allowed_components` every registered component type remains available.
 * As soon as one of them is set, a component type is allowed if it is listed in `allowed_components`
 * OR registered by one of the `allowed_apps`. The restriction narrows the component enum advertised
 * to the LLM and is enforced again at invocation time, so it does not depend on the argument schema.
 * 
 * The restriction only limits what the tool offers. Regular permissions of the current user still apply.
 */
trait ComponentRestrictionToolTrait
{
    private ?array $allowedApps = null;

    private ?array $allowedComponents = null;

    /**
     * Only allow component types registered by these apps - e.g. `axenox.GenAI` for agents, skills, tools, etc.
     * 
     * Combined with `allowed_components`, a component type is allowed if it matches either list.
     * 
     * @uxon-property allowed_apps
     * @uxon-type metamodel:exface.Core.APP:ALIAS[]
     * @uxon-template [""]
     * 
     * @param UxonObject|string[] $appAliases
     * @return static
     */
    protected function setAllowedApps(UxonObject|array $appAliases) : static
    {
        $this->allowedApps = $this->normalizeRestrictionList($appAliases);
        return $this;
    }

    /**
     * Only allow these component types - keys of the component registry like `ai_agent` or `ai_skill`.
     * 
     * Combined with `allowed_apps`, a component type is allowed if it matches either list.
     * 
     * @uxon-property allowed_components
     * @uxon-type string[]
     * @uxon-template [""]
     * 
     * @param UxonObject|string[] $componentKeys
     * @return static
     */
    protected function setAllowedComponents(UxonObject|array $componentKeys) : static
    {
        $this->allowedComponents = $this->normalizeRestrictionList($componentKeys);
        return $this;
    }

    /**
     * Returns TRUE if `allowed_apps` or `allowed_components` is configured.
     * 
     * @return bool
     */
    protected function isComponentRestricted() : bool
    {
        return $this->allowedApps !== null || $this->allowedComponents !== null;
    }

    /**
     * Returns the allowed component keys, optionally limited to the given candidates, in registry order.
     * 
     * @param string[]|null $candidates
     * @return string[]
     * 
     * @throws InvalidArgumentException if `allowed_components` contains unknown component types
     */
    protected function getAllowedComponentKeys(?array $candidates = null) : array
    {
        $registry = $this->getWorkbench()->getComponentRegistry();
        $allKeys = $registry->getComponentKeys();
        if ($this->allowedComponents !== null) {
            $unknown = array_diff($this->allowedComponents, $allKeys);
            if ($unknown !== []) {
                throw new InvalidArgumentException(
                    'Unknown component type(s) in `allowed_components` of tool "' . $this->getName() . '": ' . implode(', ', $unknown)
                );
            }
        }
        $keys = $candidates === null ? $allKeys : array_values(array_intersect($allKeys, array_map('mb_strtolower', $candidates)));
        if (! $this->isComponentRestricted()) {
            return $keys;
        }

        $allowedApps = array_map('mb_strtolower', $this->allowedApps ?? []);
        return array_values(array_filter($keys, function (string $key) use ($registry, $allowedApps) {
            if (in_array($key, $this->allowedComponents ?? [], true)) {
                return true;
            }
            $appAlias = $registry->getComponentAppAlias($key);
            return $appAlias !== null && in_array(mb_strtolower($appAlias), $allowedApps, true);
        }));
    }

    /**
     * Returns TRUE if the tool may work with the given component type.
     * 
     * @param string $componentKey
     * @return bool
     */
    protected function isComponentAllowed(string $componentKey) : bool
    {
        return in_array(mb_strtolower(trim($componentKey)), $this->getAllowedComponentKeys(), true);
    }

    /**
     * Throws a tool error if the component type is not allowed for this tool.
     * 
     * @param string $componentKey
     * @param TaskInterface $task
     * @return void
     * 
     * @throws AiToolRuntimeError
     */
    protected function assertComponentAllowed(string $componentKey, TaskInterface $task) : void
    {
        if (! $this->isComponentAllowed($componentKey)) {
            throw new AiToolRuntimeError(
                $this,
                $task,
                'Component type "' . $componentKey . '" is not allowed for this tool. Allowed: ' . implode(', ', $this->getAllowedComponentKeys()) . '.'
            );
        }
    }

    /**
     * Narrows the enum values of the given component argument to the allowed component types.
     * 
     * Values already removed by an explicit argument configuration stay removed.
     * 
     * @param ServiceParameter[] $parameters
     * @param string $argumentName
     * @return ServiceParameter[]
     */
    protected function restrictComponentArgument(array $parameters, string $argumentName) : array
    {
        if (! $this->isComponentRestricted()) {
            return $parameters;
        }
        foreach ($parameters as $parameter) {
            if ($parameter->getName() !== $argumentName) {
                continue;
            }
            $dataType = $parameter->getDataType();
            if (! $dataType instanceof EnumDataTypeInterface) {
                continue;
            }
            $values = $dataType->getValues();
            $allowedKeys = $this->getAllowedComponentKeys($values);
            if (count($allowedKeys) !== count($values)) {
                $dataType->setValues(array_intersect_key($dataType->getLabels(), array_flip($allowedKeys)));
            }
        }
        return $parameters;
    }

    /**
     * @param UxonObject|array $list
     * @return string[]
     */
    private function normalizeRestrictionList(UxonObject|array $list) : array
    {
        $values = $list instanceof UxonObject ? $list->toArray() : $list;
        $normalized = [];
        foreach ($values as $value) {
            $value = mb_strtolower(trim((string) $value));
            if ($value !== '') {
                $normalized[] = $value;
            }
        }
        return array_values(array_unique($normalized));
    }
}
