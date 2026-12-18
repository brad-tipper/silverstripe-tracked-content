<?php

namespace BradTipper\TrackedContent\Sync;

use BradTipper\TrackedContent\Content\Collection;
use BradTipper\TrackedContent\ContentException;
use SilverStripe\ORM\DataObject;

/**
 * Turns a name written in a file into a record of the related class:
 *  - taxonomy terms: a name under the collection's configured root (`taxonomies:`), a `Root/Child` path, or a unique name
 *  - classes that a collection manages: the file key of the record
 *  - anything else: a unique `Name`, `Title` or `URLSegment`
 */
class ReferenceResolver
{
    private const TERM = 'SilverStripe\\Taxonomy\\TaxonomyTerm';

    /** @param array<string, Collection> $collections */
    public function __construct(private readonly array $collections = [])
    {
    }

    public function resolve(string $class, string $value, ?string $root, string $where): DataObject
    {
        if (class_exists(self::TERM) && is_a($class, self::TERM, true)) {
            return $this->term($class, $value, $root, $where);
        }
        foreach ($this->collections as $collection) {
            if (is_a($collection->class, $class, true)) {
                $record = RecordState::forKey($collection->name, $value)?->record();
                if ($record) {
                    return $record;
                }
            }
        }
        foreach (['Name', 'Title', 'URLSegment'] as $field) {
            if (DataObject::getSchema()->fieldSpec($class, $field) === null) {
                continue;
            }
            $matches = DataObject::get($class)->filter($field, $value)->limit(2)->toArray();
            if (count($matches) === 1) {
                return $matches[0];
            }
            if (count($matches) > 1) {
                throw new ContentException("$where: more than one $class has $field '$value'.");
            }
        }
        throw new ContentException("$where: no $class called '$value'.");
    }

    private function term(string $class, string $value, ?string $root, string $where): DataObject
    {
        if ($root !== null || str_contains($value, '/')) {
            $path = $root !== null ? "$root/$value" : $value;
            $parentId = 0;
            $term = null;
            foreach (explode('/', $path) as $name) {
                $term = DataObject::get($class)->filter(['Name' => $name, 'ParentID' => $parentId])->first();
                if (!$term) {
                    throw new ContentException("$where: no taxonomy term '$path'. Add it to a file in the taxonomies folder.");
                }
                $parentId = $term->ID;
            }
            return $term;
        }
        $matches = DataObject::get($class)->filter('Name', $value)->limit(2)->toArray();
        if (count($matches) !== 1) {
            throw new ContentException("$where: taxonomy term '$value' is " . ($matches ? 'ambiguous; use a Root/Child path.' : 'unknown.'));
        }
        return $matches[0];
    }
}
