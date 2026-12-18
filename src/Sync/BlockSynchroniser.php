<?php

namespace BradTipper\TrackedContent\Sync;

use BradTipper\TrackedContent\ContentException;
use DNADesign\Elemental\Models\BaseElement;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;

/**
 * Builds a record's Elemental blocks from the `blocks:` list in its file. The file owns the record's whole block
 * area: blocks are matched by their `id`, updated in place, and reordered. A block that holds form submissions is
 * never removed or retyped: the record fails with an error instead, and nothing about it changes.
 */
final class BlockSynchroniser
{
    public function __construct(
        private readonly FieldMapper $mapper,
        private readonly TypeResolver $types,
    ) {
    }

    /**
     * The shape of a `blocks:` list: each block has a `type` and a unique `id` (how a re-sync finds it again).
     *
     * @throws ContentException
     */
    public static function validate(mixed $blocks, string $where): void
    {
        if (!is_array($blocks) || !array_is_list($blocks)) {
            throw new ContentException("$where: 'blocks' must be a list.");
        }
        $ids = [];
        foreach ($blocks as $i => $block) {
            if (!is_array($block) || !isset($block['type']) || !is_string($block['type'])) {
                throw new ContentException("$where: blocks[$i] needs a 'type'.");
            }
            if (!isset($block['id']) || !is_string($block['id']) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $block['id'])) {
                throw new ContentException("$where: blocks[$i] needs an 'id' (letters, digits, - and _). It is how re-syncs find the block.");
            }
            if (isset($ids[$block['id']])) {
                throw new ContentException("$where: block id '{$block['id']}' is used twice.");
            }
            $ids[$block['id']] = true;
        }
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @return list<array{0: DataObject, 1: array<string, mixed>}> the form blocks that were synced, with their file data
     */
    public function apply(DataObject $record, array $blocks, string $where): array
    {
        self::validate($blocks, $where);
        $area = $record->hasMethod('ElementalArea') ? $record->ElementalArea() : null;
        if (!$area || !$area->exists()) {
            throw new ContentException("$where: " . get_class($record) . ' has no Elemental area (add ElementalPageExtension or ElementalAreasExtension).');
        }

        /** @var list<BaseElement> $existing */
        $existing = array_values($area->Elements()->toArray());
        $byKey = [];
        $unkeyed = [];
        foreach ($existing as $element) {
            if ($element->ManagedKey) {
                $byKey[$element->ManagedKey] = $element;
            } else {
                $unkeyed[] = $element;
            }
        }

        $forms = [];
        $keep = [];
        foreach ($blocks as $i => $block) {
            $at = "$where.blocks[$i]({$block['id']})";
            $class = $this->types->block($block['type'], $at);
            $element = $byKey[$block['id']] ?? null;
            if (!$element) {
                // First sync of a record built in the CMS: adopt its existing block of the same type (in order), so
                // nothing is recreated. This is what keeps a form block, and any submissions on it, in place.
                foreach ($unkeyed as $index => $candidate) {
                    if (get_class($candidate) === $class) {
                        $element = $candidate;
                        $element->ManagedKey = $block['id'];
                        unset($unkeyed[$index]);
                        break;
                    }
                }
            }
            if ($element && get_class($element) !== $class) {
                $this->remove($element, "$at changes type");
                $element = null;
            }
            if (!$element) {
                $element = $class::create();
                $element->ManagedKey = $block['id'];
            }
            $element->ParentID = $area->ID;
            $element->Sort = $i + 1;
            $this->mapper->apply($element, $block, $at, $element, ['type', 'id']);
            $keep[$element->ID] = true;
            if (DataObject::getSchema()->hasManyComponent(get_class($element), 'Fields') !== null) {
                $forms[] = [$element, $block];
            }
        }
        foreach ($existing as $element) {
            if ($element->ID && !isset($keep[$element->ID])) {
                $this->remove($element, "$where no longer lists block " . ($element->ManagedKey ?: '#' . $element->ID));
            }
        }
        return $forms;
    }

    /**
     * UserForms adds a "First Page" step whenever a form is written and its first field is not a step, and renumbers
     * the other fields. A form configured from a file has exactly the fields it lists, so take the extra step away
     * (from both stages) and put the sort order back to the file's order.
     *
     * @param array<string, mixed> $block
     */
    public function healFormSteps(DataObject $form, array $block): void
    {
        $names = [];
        foreach (($block['fields'] ?? []) as $item) {
            if (isset($item['name'])) {
                $names[] = (string) $item['name'];
            }
        }
        $order = array_flip($names);
        $fieldClass = DataObject::getSchema()->hasManyComponent(get_class($form), 'Fields');
        $table = DataObject::getSchema()->tableName($fieldClass);
        foreach ($form->Fields() as $field) {
            if (!isset($order[$field->Name])) {
                $field->doArchive();
                continue;
            }
            foreach ([$table, $table . '_Live'] as $t) {
                DB::prepared_query("UPDATE \"$t\" SET \"Sort\" = ? WHERE \"ID\" = ?", [$order[$field->Name] + 1, $field->ID]);
            }
        }
    }

    /** Remove a block, unless that would lose the submissions made through it. */
    private function remove(DataObject $element, string $why): void
    {
        $schema = DataObject::getSchema();
        if ($schema->hasManyComponent(get_class($element), 'Submissions') !== null) {
            $count = $element->Submissions()->count();
            if ($count > 0) {
                throw new ContentException(
                    "$why, but that form block has $count submission(s) and removing it would orphan them. "
                    . 'Keep the block in the file, or export and delete the submissions in the CMS first.'
                );
            }
        }
        if ($element->hasExtension(Versioned::class)) {
            $element->doArchive();
        } else {
            $element->delete();
        }
    }
}
