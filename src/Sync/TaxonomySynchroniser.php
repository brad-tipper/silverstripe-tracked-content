<?php

namespace BradTipper\TrackedContent\Sync;

use BradTipper\TrackedContent\Content\ContentLoader;
use BradTipper\TrackedContent\ContentException;
use BradTipper\TrackedContent\TrackedContent;

/**
 * Builds taxonomy trees from <content_dir>/taxonomies/*.yml:
 *
 *     name: Category
 *     terms:
 *       - Branding
 *       - {name: Print, children: [Posters, Packaging]}
 *
 * Terms are matched by name under their parent, so existing terms (and what is tagged with them) are kept.
 * Terms the sync created and that are later removed from the files are deleted; CMS terms are left alone.
 */
class TaxonomySynchroniser
{
    private const TERM = 'SilverStripe\\Taxonomy\\TaxonomyTerm';

    private const COLLECTION = '_taxonomy';

    /** @var array<string, true> */
    private array $seen = [];

    public function sync(bool $dryRun, SyncReport $report): void
    {
        if (!is_dir(TrackedContent::taxonomiesDir())) {
            return;
        }
        $files = (new ContentLoader())->load(TrackedContent::taxonomiesDir(), 'taxonomies');
        if (!class_exists(self::TERM)) {
            throw new ContentException('Taxonomy files need silverstripe/taxonomy: composer require silverstripe/taxonomy');
        }
        $this->seen = [];
        foreach ($files as $file) {
            $name = (string) ($file->data['name'] ?? '');
            if ($name === '' || array_diff(array_keys($file->data), ['name', 'terms'])) {
                throw new ContentException("{$file->relativePath}: a taxonomy file has a 'name' and a list of 'terms'.");
            }
            $this->terms([['name' => $name, 'children' => $file->data['terms'] ?? []]], 0, '', $file->relativePath, $dryRun, $report);
        }

        foreach (RecordState::get()->filter('Collection', self::COLLECTION)->sort('ID DESC') as $state) {
            if (isset($this->seen[$state->RecordKey])) {
                continue;
            }
            $report->released[] = "taxonomy {$state->RecordKey}";
            if (!$dryRun) {
                $state->record()?->delete();
                $state->delete();
            }
        }
    }

    /** @param int|null $parentId null while a dry run is below a term that does not exist yet */
    private function terms(mixed $items, ?int $parentId, string $prefix, string $where, bool $dryRun, SyncReport $report): void
    {
        if (!is_array($items) || !array_is_list($items)) {
            throw new ContentException("$where: 'terms' and 'children' must be lists.");
        }
        foreach ($items as $i => $item) {
            $item = is_string($item) ? ['name' => $item] : $item;
            $name = is_array($item) ? (string) ($item['name'] ?? '') : '';
            if ($name === '' || str_contains($name, '/') || array_diff(array_keys($item), ['name', 'children'])) {
                throw new ContentException("$where: each term is a name, or {name, children}. Names cannot contain '/'.");
            }
            $path = $prefix . $name;
            $this->seen[$path] = true;
            $class = self::TERM;
            $term = $parentId === null ? null : $class::get()->filter(['Name' => $name, 'ParentID' => $parentId])->first();
            if (!$term) {
                $report->created[] = "taxonomy $path";
                if (!$dryRun) {
                    $term = $class::create();
                    $term->Name = $name;
                    $term->ParentID = $parentId;
                    if ($term->hasDatabaseField('Sort')) {
                        $term->Sort = $i + 1;
                    }
                    $term->write();
                    $state = RecordState::forKey(self::COLLECTION, $path) ?? RecordState::create();
                    $state->update([
                        'Collection' => self::COLLECTION,
                        'RecordKey' => $path,
                        'RecordClass' => $class,
                        'RecordID' => $term->ID,
                        'Source' => $where,
                    ]);
                    $state->write();
                }
            }
            $this->terms($item['children'] ?? [], $term?->ID, "$path/", $where, $dryRun, $report);
        }
    }
}
