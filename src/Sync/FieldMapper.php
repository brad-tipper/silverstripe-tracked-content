<?php

namespace BradTipper\TrackedContent\Sync;

use BradTipper\TrackedContent\Assets\AssetImporter;
use BradTipper\TrackedContent\Content\HtmlRefs;
use BradTipper\TrackedContent\ContentException;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\ORM\FieldType\DBHTMLVarchar;
use SilverStripe\Versioned\Versioned;

/**
 * Copies a file's keys onto a DataObject using its schema, so no per-class adapter is needed. Keys may be
 * snake_case, camelCase or the exact field name:
 *  - db fields take scalars (HTML fields take HTML with portable `@asset` and `page:slug` references)
 *  - has_one to a File takes an `@asset`; has_one to a form field of the same form takes its `name` (recipients);
 *    any other has_one takes a reference (see ReferenceResolver)
 *  - many_many takes a list of references (or `@asset`s); list order is stored if there is a Sort extra field
 *  - has_many takes a list of mappings. Children are matched by `name` when they have one, otherwise by position.
 *    A child class may be chosen per item with `type` (form fields: text, email, dropdown ...). Extra children go.
 * References to other records are applied after every record has been written, so records may point at each other.
 * Relations that hold user data (form submissions) can never be configured or removed from files.
 */
final class FieldMapper
{
    /** Relations a file may not touch, because they hold data users created. */
    private const PROTECTED = ['Submissions', 'Values', 'SubmittedBy'];

    private const FORM_FIELD = 'SilverStripe\\UserForms\\Model\\EditableFormField';

    /** @var list<array{0: DataObject, 1: string, 2: string, 3: mixed, 4: string, 5: DataObject}> form field references not resolvable yet */
    private array $siblings = [];

    /** @var list<\Closure(): void> */
    private array $deferred = [];

    /** @param \Closure(string): int $pageId the ID of the page at a slug, for `page:slug` links */
    public function __construct(
        private readonly AssetImporter $assets,
        private readonly ReferenceResolver $references,
        private readonly TypeResolver $types,
        private readonly \Closure $pageId,
    ) {
    }

    /** Reference writes collected since the last call. @return list<\Closure(): void> */
    public function takeDeferred(): array
    {
        $deferred = $this->deferred;
        $this->deferred = [];
        $this->siblings = [];
        return $deferred;
    }

    /**
     * @param array<string, mixed> $data
     * @param DataObject|null $root the record or block being configured; form field lookups are scoped to it
     * @param list<string> $skip keys to ignore (already handled by the caller)
     * @param array<string, string> $taxonomies relation name => taxonomy root
     * @return list<string> names of the fields and relations that were set
     */
    public function apply(DataObject $object, array $data, string $where, ?DataObject $root = null, array $skip = [], array $taxonomies = []): array
    {
        $root ??= $object;
        $schema = DataObject::getSchema();
        $class = get_class($object);
        $set = [];
        $later = [];

        foreach ($data as $key => $value) {
            if (in_array($key, $skip, true)) {
                continue;
            }
            $path = "$where.$key";
            [$kind, $name, $target] = $this->resolve($schema, $class, (string) $key, $path);
            if (in_array($name, self::PROTECTED, true)) {
                throw new ContentException("$path: '$name' holds data users created and cannot be configured from files.");
            }
            $set[] = $name;
            switch ($kind) {
                case 'field':
                    if (is_array($value)) {
                        throw new ContentException("$path: expected a single value for '$name', got a list or mapping.");
                    }
                    if (is_string($value) && str_contains($value, '<') && $this->isHtml($object, $name)) {
                        $value = $this->html($value);
                    }
                    $object->setField($name, $value);
                    break;
                case 'file':
                    $object->setField($name . 'ID', $value === null || $value === '' ? 0 : $this->file($value, $path)->ID);
                    break;
                default:
                    $later[] = [$kind, $name, $target, $value, $path];
            }
        }

        // Relations need the object to exist.
        $object->write();
        foreach ($later as [$kind, $name, $target, $value, $path]) {
            switch ($kind) {
                case 'has_many':
                    $this->applyChildren($object, $name, $target, $value, $path, $root, $taxonomies);
                    break;
                case 'sibling':
                    $this->applySibling($object, $name, $target, $value, $path, $root);
                    break;
                default:
                    $rootTerm = $taxonomies[$name] ?? null;
                    $this->deferred[] = $kind === 'many_many'
                        ? fn () => $this->applyMany($object, $name, $target, $value, $path, $rootTerm)
                        : fn () => $this->applyOne($object, $name, $target, $value, $path, $rootTerm);
            }
        }
        if ($object === $root) {
            $this->resolveSiblings();
        }
        return $set;
    }

    private function isHtml(DataObject $object, string $name): bool
    {
        $field = $object->dbObject($name);
        return $field instanceof DBHTMLText || $field instanceof DBHTMLVarchar;
    }

    private function file(mixed $value, string $path): File
    {
        if (!is_string($value) || !str_starts_with($value, '@')) {
            throw new ContentException("$path: files must be committed assets, written as '@path/to/file'.");
        }
        return $this->assets->import($value);
    }

    /** Turn portable `@asset` and `page:slug` references into the shortcodes the CMS editor would have written. */
    private function html(string $html): string
    {
        return HtmlRefs::toShortcodes(
            $html,
            function (string $ref): array {
                $file = $this->assets->import($ref);
                if (!$file instanceof Image) {
                    throw new ContentException("'$ref' is used in an <img> but is not an image.");
                }
                return [
                    'id' => $file->ID,
                    'url' => (string) $file->getURL(),
                    'width' => (int) $file->getWidth(),
                    'height' => (int) $file->getHeight(),
                ];
            },
            fn (string $ref): int => $this->assets->import($ref)->ID,
            $this->pageId,
        );
    }

    /** @return array{0: string, 1: string, 2: string|null} kind (field|file|sibling|one|many_many|has_many), name, target class */
    private function resolve($schema, string $class, string $key, string $path): array
    {
        $studly = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $key)));
        foreach (array_unique([$key, ucfirst($key), $studly]) as $name) {
            $hasOne = $schema->hasOneComponent($class, $name);
            if ($hasOne !== null) {
                if (!is_string($hasOne)) {
                    throw new ContentException("$path: '$name' is a polymorphic relation and cannot be configured.");
                }
                if (is_a($hasOne, File::class, true)) {
                    return ['file', $name, $hasOne];
                }
                return [is_a($hasOne, self::FORM_FIELD, true) ? 'sibling' : 'one', $name, $hasOne];
            }
            $hasMany = $schema->hasManyComponent($class, $name);
            if ($hasMany !== null) {
                return ['has_many', $name, $hasMany];
            }
            $manyMany = $schema->manyManyComponent($class, $name);
            if ($manyMany !== null) {
                return ['many_many', $name, $manyMany['childClass']];
            }
            if ($schema->fieldSpec($class, $name) !== null && !str_ends_with($name, 'ID')) {
                return ['field', $name, null];
            }
        }
        throw new ContentException("$path: '$key' is not a field or relation on $class.");
    }

    private function applyOne(DataObject $object, string $name, string $target, mixed $value, string $path, ?string $rootTerm): void
    {
        if (is_array($value)) {
            throw new ContentException("$path: expected a single name for '$name'.");
        }
        $id = $value === null || $value === '' ? 0 : $this->references->resolve($target, (string) $value, $rootTerm, $path)->ID;
        $object->setField($name . 'ID', $id);
        $object->write();
    }

    private function applyMany(DataObject $object, string $name, string $target, mixed $values, string $path, ?string $rootTerm): void
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new ContentException("$path: '$name' must be a list.");
        }
        $ids = [];
        foreach ($values as $i => $value) {
            $ids[] = is_a($target, File::class, true)
                ? $this->file($value, "{$path}[$i]")->ID
                : $this->references->resolve($target, (string) $value, $rootTerm, "{$path}[$i]")->ID;
        }
        $list = $object->$name();
        $extra = DataObject::getSchema()->manyManyExtraFieldsForComponent(get_class($object), $name) ?: [];
        $sortField = array_key_first(array_intersect_key($extra, ['Sort' => 1, 'SortOrder' => 1]));
        $list->removeAll();
        foreach (array_values(array_unique($ids)) as $i => $id) {
            $list->add($id, $sortField ? [$sortField => $i + 1] : []);
        }
    }

    /** A has_one to a form field of the same form, by its `name` (e.g. a recipient's address field). */
    private function applySibling(DataObject $object, string $name, string $target, mixed $value, string $path, DataObject $root): void
    {
        if ($value === null || $value === '') {
            $object->setField($name . 'ID', 0);
            $object->write();
            return;
        }
        $field = $target::get()->filter(['Name' => (string) $value, 'ParentID' => $root->ID])->first();
        if (!$field) {
            // It may be a field later in the same list; settle it once the whole block is built.
            $this->siblings[] = [$object, $name, $target, $value, $path, $root];
            return;
        }
        $object->setField($name . 'ID', $field->ID);
        $object->write();
    }

    private function resolveSiblings(): void
    {
        $pending = $this->siblings;
        $this->siblings = [];
        foreach ($pending as [$object, $name, $target, $value, $path, $root]) {
            $field = $target::get()->filter(['Name' => (string) $value, 'ParentID' => $root->ID])->first();
            if (!$field) {
                throw new ContentException("$path: no field named '$value' in this form.");
            }
            $object->setField($name . 'ID', $field->ID);
            $object->write();
        }
    }

    /**
     * @param class-string<DataObject> $childBase
     * @param array<string, string> $taxonomies
     */
    private function applyChildren(DataObject $parent, string $name, string $childBase, mixed $items, string $path, DataObject $root, array $taxonomies): void
    {
        if (!is_array($items) || !array_is_list($items)) {
            throw new ContentException("$path: '$name' must be a list.");
        }
        $schema = DataObject::getSchema();
        $join = $schema->getRemoteJoinField(get_class($parent), $name, 'has_many', $polymorphic);
        $relation = $polymorphic ? $join : (str_ends_with($join, 'ID') ? substr($join, 0, -2) : $join);

        $list = $parent->$name();
        if ($schema->fieldSpec($childBase, 'Sort') === null && $schema->fieldSpec($childBase, 'SortOrder') === null) {
            $list = $list->sort('ID');
        }
        /** @var list<DataObject> $existing */
        $existing = array_values($list->toArray());
        $byName = [];
        foreach ($existing as $child) {
            if ($child->hasField('Name') && $child->Name !== '') {
                $byName[$child->Name] ??= $child;
            }
        }
        $isFormField = is_a($childBase, self::FORM_FIELD, true);
        $keep = [];

        foreach ($items as $i => $item) {
            $where = "{$path}[$i]";
            if (!is_array($item)) {
                throw new ContentException("$where: expected a mapping.");
            }
            $childClass = isset($item['type'])
                ? $this->types->child($childBase, (string) $item['type'], $where)
                : $childBase;
            if ($isFormField && (!isset($item['name']) || !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', (string) $item['name']))) {
                throw new ContentException("$where: form fields need a 'name' (letters, digits, _). It is how submissions and re-syncs identify the field.");
            }

            $named = isset($item['name']) ? ($byName[(string) $item['name']] ?? null) : null;
            $child = $named ?? ($existing[$i] ?? null);
            if ($child && isset($keep[$child->ID])) {
                $child = null;
            }
            if ($child && get_class($child) !== $childClass) {
                // A different class is a different record: the old one goes. Submissions keep their own copy of the value.
                $this->archive($child);
                $child = null;
            }
            $child ??= $childClass::create();
            $child->setField($relation . 'ID', $parent->ID);
            if ($polymorphic) {
                $child->setField($relation . 'Class', get_class($parent));
            }
            if ($schema->fieldSpec($childClass, 'Sort') !== null) {
                $child->setField('Sort', $i + 1);
            } elseif ($schema->fieldSpec($childClass, 'SortOrder') !== null) {
                $child->setField('SortOrder', $i + 1);
            }
            $this->apply($child, $item, $where, $root, ['type'], $taxonomies);
            $keep[$child->ID] = true;
        }

        foreach ($existing as $child) {
            if ($child->ID && !isset($keep[$child->ID])) {
                $this->archive($child);
            }
        }
    }

    private function archive(DataObject $object): void
    {
        $object->hasExtension(Versioned::class) ? $object->doArchive() : $object->delete();
    }
}
