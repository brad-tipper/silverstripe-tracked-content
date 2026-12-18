<?php

namespace BradTipper\TrackedContent\Content;

use BradTipper\TrackedContent\ContentException;
use BradTipper\TrackedContent\TrackedContent;

/** One configured folder of files: which class they become and what they hang off. */
final class Collection
{
    private const KEYS = ['dir', 'class', 'holder', 'holder_relation', 'match', 'taxonomies', 'on_missing'];

    /**
     * @param string $dir folder under <content_dir>
     * @param class-string|null $class class of the records; pages default to `page_class`
     * @param string|null $holder slug of the page the records hang off; null for the top of the site (or no holder)
     * @param string|null $holderRelation has_one on the records that points at the holder (classes that are not pages)
     * @param string|null $match db field used to adopt an existing record on the first sync (classes that are not pages)
     * @param array<string, string> $taxonomies relation name => root taxonomy term its values live under
     * @param string $onMissing what happens to a record whose file is removed: `release` or `delete`
     */
    public function __construct(
        public readonly string $name,
        public readonly string $dir,
        public readonly ?string $class = null,
        public readonly ?string $holder = null,
        public readonly ?string $holderRelation = null,
        public readonly ?string $match = null,
        public readonly array $taxonomies = [],
        public readonly string $onMissing = 'release',
    ) {
    }

    /** @param array<string, mixed> $settings */
    public static function fromConfig(string $name, array $settings): self
    {
        $unknown = array_diff(array_keys($settings), self::KEYS);
        if ($unknown) {
            throw new ContentException("Collection '$name': unknown setting(s) " . implode(', ', $unknown) . '. Allowed: ' . implode(', ', self::KEYS) . '.');
        }
        $dir = trim((string) ($settings['dir'] ?? $name), '/');
        if ($dir === '' || $dir === 'assets' || $dir === 'taxonomies' || str_contains($dir, '..')) {
            throw new ContentException("Collection '$name': '$dir' cannot be used as a folder.");
        }
        $onMissing = (string) ($settings['on_missing'] ?? 'release');
        if (!in_array($onMissing, ['release', 'delete'], true)) {
            throw new ContentException("Collection '$name': on_missing must be 'release' or 'delete'.");
        }
        $holder = trim((string) ($settings['holder'] ?? ''), '/');
        return new self(
            $name,
            $dir,
            isset($settings['class']) ? (string) $settings['class'] : null,
            $holder === '' ? null : ContentLoader::normaliseSlug($holder, "Collection '$name'"),
            isset($settings['holder_relation']) ? (string) $settings['holder_relation'] : null,
            isset($settings['match']) ? (string) $settings['match'] : null,
            (array) ($settings['taxonomies'] ?? []),
            $onMissing,
        );
    }

    /** The class this collection's files become, unless a file names its own. */
    public function recordClass(): string
    {
        return $this->class ?? (string) TrackedContent::config()->get('page_class');
    }

    /** Whether this collection's records are pages (so their place in the site tree is their slug). */
    public function isPages(): bool
    {
        $class = $this->recordClass();
        return class_exists('SilverStripe\\CMS\\Model\\SiteTree') && is_a($class, 'SilverStripe\\CMS\\Model\\SiteTree', true);
    }

    /**
     * The full slug of a page file: `slug:` if the file sets one, otherwise its path below the holder.
     * `index` means the folder itself, and a root `index` is `home`.
     *
     * @param array<string, mixed> $data
     */
    public function slugFor(string $key, array $data, string $where): string
    {
        if (isset($data['slug'])) {
            return ContentLoader::normaliseSlug((string) $data['slug'], $where);
        }
        $path = (string) preg_replace('#(^|/)index$#', '', $key);
        $slug = trim($this->holder . '/' . $path, '/');
        return ContentLoader::normaliseSlug($slug === '' ? 'home' : $slug, $where);
    }
}
