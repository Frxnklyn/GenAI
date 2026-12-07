<?php
namespace axenox\GenAI\AI\Traits;

use axenox\GenAI\Exceptions\AiToolRuntimeError;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\RegularExpressionDataType;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\Interfaces\Tasks\TaskInterface;

/**
 * Shares object allow-list validation and matching between DataSheet tools.
 */
trait AllowedObjectsTrait
{
    private array $allowedObjects = [];

    /**
     * Restrict the main query object to exact aliases or regular expressions.
     * 
     * Use fully qualified object aliases, matched case-insensitively, or delimited
     * regular expressions such as `/^exface\.Core\./`. Regex flags control case
     * sensitivity. An omitted or empty array allows any object accessible to the
     * current user. Related attributes remain subject to normal DataSheet permissions.
     * 
     * @uxon-property allowed_objects
     * @uxon-type array
     * @uxon-default []
     * @uxon-template ["exface.Core.PAGE", "/^exface\\.Core\\./"]
     * 
     * @param UxonObject $patterns
     * @return $this
     */
    protected function setAllowedObjects(UxonObject $patterns): self
    {
        $validated = [];
        foreach ($patterns as $pattern) {
            if (! is_string($pattern) || trim($pattern) === '') {
                throw new UnexpectedValueException('allowed_objects entries must be non-empty strings.');
            }
            $pattern = trim($pattern);
            if (RegularExpressionDataType::isRegex($pattern) && @preg_match($pattern, '') === false) {
                throw new UnexpectedValueException('Invalid regular expression in allowed_objects: ' . $pattern);
            }
            $validated[] = $pattern;
        }
        $this->allowedObjects = array_values(array_unique($validated));
        return $this;
    }

    /**
     * Returns the validated object patterns.
     * 
     * @return string[]
     */
    protected function getAllowedObjects(): array
    {
        return $this->allowedObjects;
    }

    /**
     * Rejects a resolved object alias that does not match the configured allow-list.
     * 
     * @param string $objectAlias
     * @param TaskInterface $prompt
     * @return void
     */
    protected function checkObjectAllowed(string $objectAlias, TaskInterface $prompt): void
    {
        $allowedObjects = $this->getAllowedObjects();
        if ($allowedObjects === []) {
            return;
        }
        foreach ($allowedObjects as $pattern) {
            if (RegularExpressionDataType::isRegex($pattern)) {
                $match = preg_match($pattern, $objectAlias);
                if ($match === false) {
                    throw new AiToolRuntimeError($this, $prompt, 'Failed to match allowed_objects pattern: ' . preg_last_error_msg());
                }
                if ($match === 1) {
                    return;
                }
            } elseif (strcasecmp($objectAlias, $pattern) === 0) {
                return;
            }
        }
        throw new AiToolRuntimeError($this, $prompt, 'Object "' . $objectAlias . '" is not in allowed_objects.');
    }
}
