<?php
namespace axenox\GenAI\Common\Rules;

use exface\Core\Behaviors\TimeStampingBehavior;
use exface\Core\Interfaces\Model\MetaAttributeInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;

/**
 * Describes DataSheet write constraints and object-specific concurrency requirements.
 */
class DataSheetWriteRules
{
    /**
     * Returns common write guidance, with concurrency instructions when updates are enabled.
     * 
     * @param bool $includeUpdateRules
     * @return string
     */
    public static function getToolRules(bool $includeUpdateRules): string
    {
        $rules = [
            '- Verify object and attribute aliases against metadata; never guess aliases. Columns MUST be direct writable attribute aliases, except the UID and required update concurrency fields.',
            '- Supply one positional value per column in every row, in column order. Null requests an empty value; omit columns that should remain unchanged. Updates cannot clear required attributes. Defaults on create, fixed values and behaviors follow normal DataSheet rules.',
            '- Use operation=create for new records and operation=update for existing records. Updates require a single, non-empty UID in every row, not a UID list, and never create missing records.',
            '- Relation-path writes, aggregated columns, nested sheets, filters and bulk updates without row UIDs are not supported.'
        ];
        if ($includeUpdateRules) {
            $rules[] = '- Before updating, read the target rows and follow the object-specific update concurrency requirements returned with non-aggregated reads in the result appendix. Read each target row with its UID and required timestamp columns; include each original timestamp unchanged in the update, even for read-only concurrency attributes. Never invent timestamps, use the current time, or fetch fresh timestamps immediately before writing to bypass conflict detection. On a conflict, reread and review the changes before retrying.';
        }
        return implode("\n", $rules);
    }

    /**
     * Returns the configured optimistic-lock attributes of enabled timestamping behaviors.
     * 
     * @param MetaObjectInterface $object
     * @return MetaAttributeInterface[]
     */
    public static function getConcurrencyAttributes(MetaObjectInterface $object): array
    {
        $attributes = [];
        foreach ($object->getBehaviors() as $behavior) {
            if ($behavior instanceof TimeStampingBehavior
                && ! $behavior->isDisabled()
                && $behavior->getCheckForConflictsOnUpdate()
                && $behavior->hasUpdatedOnAttribute()
            ) {
                $attribute = $behavior->getUpdatedOnAttribute();
                $attributes[$attribute->getAliasWithRelationPath()] = $attribute;
            }
        }
        return array_values($attributes);
    }

    /**
     * Explains the read-before-update contract using actual configured aliases.
     * 
     * @param MetaObjectInterface $object
     * @return string
     */
    public static function getRules(MetaObjectInterface $object): string
    {
        $attributes = self::getConcurrencyAttributes($object);
        if ($attributes === []) {
            return '';
        }
        $aliases = array_map(static fn (MetaAttributeInterface $attribute): string => $attribute->getAliasWithRelationPath(), $attributes);
        return "## Update concurrency requirements\n\n"
            . 'Before updating `' . $object->getAliasWithNamespace() . '`, read each target row including its UID (`'
            . $object->getUidAttributeAlias() . '`) and concurrency column(s): `' . implode('`, `', $aliases) . '`.'
            . ' Include these columns in the update and return each original timestamp unchanged, even if the timestamp attribute is read-only.'
            . ' Never invent a timestamp, use the current time, or fetch a fresh timestamp immediately before writing to bypass conflict detection.'
            . ' If a concurrent change is reported, reread the record and review the intended changes before retrying.';
    }
}