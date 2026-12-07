<?php
namespace axenox\GenAI\AI\Tools;

use axenox\GenAI\AI\Traits\ModelComponentObjectsTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\UnexpectedValueException;

/**
 * Read, create or update the model objects described in the installed component registry.
 *
 * Configure `allowed_operations` with `read`, `create` and/or `update`. Objects
 * come automatically from every component's `model.objects` description in the
 * global registry; do not configure `allowed_objects`. Normal permissions and
 * object writability still apply, including for read-only prototype catalogues.
 *
 * ```json
 * {
 *     "alias": "axenox.GenAI.ModelComponentReadWriteTool",
 *     "allowed_operations": ["read", "create", "update"]
 * }
 *
 * ```
 *
 * Arguments are `operation`, then `data_sheet`. Reads use DataSheet queries.
 * Creates and updates use columns with direct attribute expressions and positional
 * scalar/null rows, just like DataReadWriteTool. Write related objects separately;
 * nested sheets, relation-path writes, delete and upsert are not supported.
 * Reads default to 100 rows and cap explicit limits at 1000. Results are standard
 * DataSheet JSON, with warnings and update guidance attached separately.
 *
 * Read existing rows before updating and preserve their UID and original
 * concurrency timestamps. Updates require those timestamps, never create missing
 * records and cannot clear required values. Creates never update existing rows.
 * Inspect object metadata before writing; registry descriptions guide model
 * navigation, not field permissions.
 */
class ModelComponentReadWriteTool extends DataReadWriteTool
{
    use ModelComponentObjectsTrait;

    /**
     * {@inheritDoc}
     * @see \axenox\GenAI\AI\Traits\AllowedObjectsTrait::getAllowedObjects()
     */
    protected function getAllowedObjects(): array
    {
        return array_keys($this->getModelObjects());
    }

    /**
     * Object access is derived from the registry and cannot be replaced by configuration.
     *
     * {@inheritDoc}
     * @see DataReadWriteTool::setAllowedObjects()
     *
     * @param UxonObject $patterns
     * @return $this
     */
    protected function setAllowedObjects(UxonObject $patterns): self
    {
        throw new UnexpectedValueException('ModelComponentReadWriteTool derives allowed_objects from the component registry; configure only allowed_operations.');
    }

    /**
     * {@inheritDoc}
     * @see DataReadWriteTool::getRules()
     */
    public function getRules(): ?string
    {
        $rules = parent::getRules() . "\nModel object locations:";
        foreach ($this->getModelObjects() as $alias => $description) {
            $rules .= "\n- " . $alias . ': ' . $description;
        }
        return $rules;
    }
}
