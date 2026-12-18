<?php

namespace BradTipper\TrackedContent\Sync;

use BradTipper\TrackedContent\Assets\AssetImporter;
use BradTipper\TrackedContent\Content\Collection;
use BradTipper\TrackedContent\Content\ContentLoader;
use BradTipper\TrackedContent\Content\RecordFile;
use BradTipper\TrackedContent\ContentException;
use BradTipper\TrackedContent\TrackedContent;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Versioned\Versioned;

/**
 * Brings the database in line with the content files. Idempotent: a record whose file (and assets) are unchanged is
 * skipped. Order: taxonomies, then every record (pages first, parents before children), then references between
 * records, publishing and form clean-up, then records whose file was removed.
 */
class Synchroniser
{
    /** Hash of a page created early, only so a link could point at it; its own file is not synced yet. */
    private const STUB = 'stub';

    private readonly AssetImporter $assets;

    private readonly TypeResolver $types;

    private FieldMapper $mapper;

    private BlockSynchroniser $blocks;

    /** @var list<array<string, mixed>> records written this run, waiting for references and publishing */
    private array $pending = [];

    /** @var array<string, array{0: Collection, 1: RecordFile}> every page file, by slug */
    private array $pageFiles = [];

    public function __construct(private readonly ?PolyOutput $output = null)
    {
        $this->assets = new AssetImporter();
        $this->types = new TypeResolver();
    }

    public function syncAll(bool $dryRun = false, bool $force = false, ?string $only = null, ?string $page = null): SyncReport
    {
        $report = new SyncReport();
        Versioned::withVersionedMode(function () use ($dryRun, $force, $only, $page, $report): void {
            Versioned::set_stage(Versioned::DRAFT);
            try {
                $collections = TrackedContent::collections();
                if (!$collections) {
                    // Nothing is synced, and nothing is released: a missing config must not look like "every file was removed".
                    $this->say('<comment>Tracked content: no collections configured, nothing to sync</comment>');
                    return;
                }
                if ($only !== null && !isset($collections[$only])) {
                    throw new ContentException("There is no collection '$only'.");
                }
                $page = $page !== null ? ContentLoader::normaliseSlug($page) : null;
                (new TaxonomySynchroniser())->sync($dryRun, $report);
            } catch (\Throwable $e) {
                $this->fail($report, '(content)', $e);
                return;
            }
            $this->mapper = new FieldMapper(
                $this->assets,
                new ReferenceResolver($collections),
                $this->types,
                fn (string $slug): int => $this->pageId($slug),
            );
            $this->blocks = new BlockSynchroniser($this->mapper, $this->types);
            $this->pending = [];
            $this->pageFiles = [];

            [$jobs, $loaded] = $this->load($collections, $report);

            foreach ($jobs as [$collection, $file, $slug]) {
                if (($only !== null && $collection->name !== $only) || ($page !== null && $slug !== $page)) {
                    continue;
                }
                try {
                    $this->syncRecord($collection, $file, $slug, $dryRun, $force, $report);
                } catch (\Throwable $e) {
                    $this->fail($report, "{$collection->name}/{$file->key}", $e);
                }
            }

            $this->finish($report);
            if ($page === null) {
                foreach ($loaded as $name => [$collection, $files]) {
                    if ($only === null || $name === $only) {
                        $this->removeMissing($collection, $files, $dryRun, $report);
                    }
                }
            }
        });

        $this->say(($dryRun ? '[dry run] ' : '') . 'Tracked content: ' . $report->summary());
        return $report;
    }

    /**
     * Every file of every collection, in sync order, and the files of each collection that loaded.
     *
     * @param array<string, Collection> $collections
     * @return array{0: list<array{0: Collection, 1: RecordFile, 2: string|null}>, 1: array<string, array{0: Collection, 1: list<RecordFile>}>}
     */
    private function load(array $collections, SyncReport $report): array
    {
        $jobs = [];
        $loaded = [];
        foreach ($collections as $name => $collection) {
            $dir = TrackedContent::contentDir() . '/' . $collection->dir;
            if (!is_dir($dir)) {
                // Never treat a missing folder as "every record was removed".
                $this->say("<comment>$name: no folder {$collection->dir}, skipped</comment>");
                continue;
            }
            try {
                if (!class_exists($collection->recordClass())) {
                    throw new ContentException("Collection '$name': class {$collection->recordClass()} does not exist.");
                }
                $files = (new ContentLoader())->load($dir, $collection->dir);
            } catch (\Throwable $e) {
                $this->fail($report, $name, $e);
                continue;
            }
            $loaded[$name] = [$collection, $files];
            foreach ($files as $file) {
                $slug = null;
                try {
                    if ($collection->isPages()) {
                        $slug = $collection->slugFor($file->key, $file->data, $file->relativePath);
                        if (isset($this->pageFiles[$slug])) {
                            throw new ContentException("Two files configure the page '$slug': {$this->pageFiles[$slug][1]->relativePath} and {$file->relativePath}.");
                        }
                        $this->pageFiles[$slug] = [$collection, $file];
                    }
                } catch (\Throwable $e) {
                    $this->fail($report, "$name/{$file->key}", $e);
                    continue;
                }
                $jobs[] = [$collection, $file, $slug];
            }
        }
        // Pages first, a parent's own file before its children; then other records, which may hang off a page.
        usort($jobs, static fn (array $a, array $b) => [$a[2] === null ? 1 : 0, $a[2] === null ? 0 : substr_count($a[2], '/')]
            <=> [$b[2] === null ? 1 : 0, $b[2] === null ? 0 : substr_count($b[2], '/')]);
        return [$jobs, $loaded];
    }

    private function syncRecord(Collection $collection, RecordFile $file, ?string $slug, bool $dryRun, bool $force, SyncReport $report): void
    {
        $label = "{$collection->name}/{$file->key}";
        $this->assets->forRecord($file->relativePath);
        $holder = $slug === null ? $this->holder($collection, $dryRun) : null;
        $hash = $this->hashFor($file, $holder?->ID);
        $state = RecordState::forKey($collection->name, $file->key);
        $record = $state?->record();
        $stub = $state?->Hash === self::STUB;

        if ($record && !$force && !$stub && $state->Hash === $hash) {
            $report->unchanged[] = $label;
            return;
        }
        $record ??= $slug !== null ? $this->findPage($slug) : $this->adopt($collection, $holder, $file);
        $creating = !$record || $stub;
        if ($dryRun) {
            $this->say(($creating ? 'would create ' : 'would update ') . $label);
            if ($creating) {
                $report->created[] = $label;
            } else {
                $report->updated[] = $label;
            }
            return;
        }

        DB::get_conn()->transactionStart();
        try {
            $class = (string) ($file->data['class'] ?? $collection->recordClass());
            if (!class_exists($class) || !is_a($class, DataObject::class, true)) {
                throw new ContentException("{$file->relativePath}: '$class' is not a class.");
            }
            if ($slug !== null && !is_a($class, SiteTree::class, true)) {
                throw new ContentException("{$file->relativePath}: '$class' is not a page class.");
            }
            $record ??= $slug !== null ? $this->newPage($class, $slug, $file) : $class::create();
            $wasPublished = !$creating && $record->hasExtension(Versioned::class) && $record->isPublished();
            if (get_class($record) !== $class) {
                $record = $record->newClassInstance($class);
            }
            if ($holder) {
                $relation = (string) $collection->holderRelation;
                $record->setField($relation . 'ID', $holder->ID);
                if (DataObject::getSchema()->hasOneComponent(get_class($record), $relation) === DataObject::class) {
                    $record->setField($relation . 'Class', get_class($holder));
                }
            }
            $data = array_diff_key($file->data, array_flip(['slug', 'class', 'create', 'blocks']));
            $set = $this->mapper->apply($record, $data, $file->relativePath, null, [], $collection->taxonomies);
            $forms = [];
            if (array_key_exists('blocks', $file->data)) {
                $forms = $this->blocks->apply($record, (array) $file->data['blocks'], $file->relativePath);
                $set[] = 'ElementalArea';
            }
            if ($slug !== null) {
                $set[] = 'Title';
            }
            DB::get_conn()->transactionEnd();
        } catch (\Throwable $e) {
            DB::get_conn()->transactionRollback();
            $this->mapper->takeDeferred();
            throw $e;
        }

        $this->pending[] = [
            'collection' => $collection,
            'file' => $file,
            'record' => $record,
            'deferred' => $this->mapper->takeDeferred(),
            'set' => array_values(array_unique($set)),
            'forms' => $forms,
            'publish' => $creating || $wasPublished,
            'creating' => $creating,
            'holderId' => $holder?->ID,
        ];
    }

    /** References, publishing and bookkeeping, once every record exists. A record that fails here is retried next time. */
    private function finish(SyncReport $report): void
    {
        // Register all records first, so they can refer to each other by key.
        foreach ($this->pending as $item) {
            $this->remember($item, '');
        }
        $done = [];
        foreach ($this->pending as $item) {
            $record = $item['record'];
            $file = $item['file'];
            $label = "{$item['collection']->name}/{$file->key}";
            try {
                $this->assets->forRecord($file->relativePath);
                foreach ($item['deferred'] as $apply) {
                    $apply();
                }
                if (TrackedContent::config()->get('publish') && $item['publish'] && $record->hasExtension(Versioned::class)) {
                    $record->publishRecursive();
                }
                // Writing and publishing a form makes UserForms add a "First Page" step; remove it unless the file lists steps.
                foreach ($item['forms'] as [$form, $block]) {
                    $this->blocks->healFormSteps($form, $block);
                }
                $this->remember($item, $this->hashFor($file, $item['holderId']));
                $done[] = $item;
                if ($item['creating']) {
                    $report->created[] = $label;
                } else {
                    $report->updated[] = $label;
                }
                $this->say(($item['creating'] ? 'created ' : 'updated ') . $label);
            } catch (\Throwable $e) {
                $this->fail($report, $label, $e);
            }
        }
        $this->recheckAnchors($done, $report);
    }

    /**
     * The CMS marks a link broken if its anchor is not on the target when the link is saved, which is the case when
     * the target is synced later in the same run. Save those records once more, now that every target is in place.
     *
     * @param list<array<string, mixed>> $done
     */
    private function recheckAnchors(array $done, SyncReport $report): void
    {
        if (count($done) < 2) {
            return;
        }
        foreach ($done as $item) {
            $record = $item['record'];
            if (!$item['file']->hasAnchorLinks() || !$record instanceof SiteTree) {
                continue;
            }
            try {
                $this->assets->forRecord($item['file']->relativePath);
                $record->forceChange();
                $record->write();
                if (TrackedContent::config()->get('publish') && $item['publish']) {
                    $record->publishRecursive();
                }
            } catch (\Throwable $e) {
                $this->fail($report, "{$item['collection']->name}/{$item['file']->key}", $e);
            }
        }
    }

    /** @param array<string, mixed> $item */
    private function remember(array $item, string $hash): void
    {
        $collection = $item['collection'];
        $file = $item['file'];
        $record = $item['record'];
        $state = RecordState::forKey($collection->name, $file->key) ?? RecordState::create();
        $state->update([
            'Collection' => $collection->name,
            'RecordKey' => $file->key,
            'RecordClass' => get_class($record),
            'RecordID' => $record->ID,
            'Source' => $file->relativePath,
            'Hash' => $hash,
            'LockedFields' => implode(',', $item['set']),
        ]);
        $state->write();
    }

    /** An existing record (that is not a page) the file should take over on its first sync, so nothing is duplicated. */
    private function adopt(Collection $collection, ?DataObject $holder, RecordFile $file): ?DataObject
    {
        $field = $collection->match;
        $value = $field ? ($file->data[$field] ?? $file->data[strtolower($field)] ?? null) : null;
        if ($value === null) {
            return null;
        }
        $list = DataObject::get($collection->recordClass())->filter($field, $value);
        if ($holder) {
            $list = $list->filter($collection->holderRelation . 'ID', $holder->ID);
        }
        return $list->first();
    }

    /** The page records that are not pages hang off, if the collection has one. */
    private function holder(Collection $collection, bool $dryRun): ?DataObject
    {
        if ($collection->holder === null) {
            return null;
        }
        if (!$collection->holderRelation) {
            throw new ContentException("Collection '{$collection->name}': set 'holder_relation', the has_one on {$collection->recordClass()} that points at the holder.");
        }
        $holder = $this->findPage($collection->holder);
        if (!$holder && !$dryRun) {
            throw new ContentException("Collection '{$collection->name}': there is no holder page at '{$collection->holder}'.");
        }
        return $holder;
    }

    /** @param list<RecordFile> $files */
    private function removeMissing(Collection $collection, array $files, bool $dryRun, SyncReport $report): void
    {
        $keys = array_flip(array_map(static fn (RecordFile $f) => $f->key, $files));
        foreach (RecordState::get()->filter('Collection', $collection->name) as $state) {
            if (isset($keys[$state->RecordKey])) {
                continue;
            }
            $label = "{$collection->name}/{$state->RecordKey}";
            $report->released[] = $label;
            $delete = $collection->onMissing === 'delete';
            $this->say(($dryRun ? 'would ' : '') . ($delete ? 'delete ' : 'release ') . $label . ' (its file was removed)');
            if ($dryRun) {
                continue;
            }
            if ($delete) {
                $record = $state->record();
                if ($record) {
                    $record->hasExtension(Versioned::class) ? $record->doArchive() : $record->delete();
                }
            }
            $state->delete();
        }
    }

    private function hashFor(RecordFile $file, ?int $holderId): string
    {
        $assets = array_map(fn (string $ref) => $ref . ':' . $this->assets->hashOf($ref), $file->assetRefs());
        $parts = [TrackedContent::FORMAT_VERSION, $file->rawHash, implode(',', $assets), $holderId ?? 0];
        // A linked page's ID is part of the content, so a link is rewritten if its target is recreated.
        $links = array_map(fn (string $slug) => $slug . '=' . ($this->findPage($slug)?->ID ?? 0), $file->pageRefs());
        if ($links) {
            $parts[] = implode(',', $links);
        }
        return sha1(implode('|', $parts));
    }

    private function pageId(string $slug): int
    {
        $page = $this->findPage($slug);
        if ($page) {
            return $page->ID;
        }
        [$collection, $file] = $this->pageFiles[$slug] ?? [null, null];
        if (!$file) {
            throw new ContentException("Link to 'page:$slug': there is no such page, and no content file creates it.");
        }
        // Created now so the link can point at it; its own file fills it in later in this run.
        $class = (string) ($file->data['class'] ?? $collection->recordClass());
        $page = $this->newPage($class, $slug, $file);
        $state = RecordState::forKey($collection->name, $file->key) ?? RecordState::create();
        $state->update([
            'Collection' => $collection->name,
            'RecordKey' => $file->key,
            'RecordClass' => get_class($page),
            'RecordID' => $page->ID,
            'Source' => $file->relativePath,
            'Hash' => self::STUB,
            'LockedFields' => '',
        ]);
        $state->write();
        return $page->ID;
    }

    private function findPage(string $slug): ?SiteTree
    {
        $parentId = 0;
        $page = null;
        foreach (explode('/', $slug) as $segment) {
            $page = SiteTree::get()->filter(['URLSegment' => $segment, 'ParentID' => $parentId])->first();
            if (!$page) {
                return null;
            }
            $parentId = $page->ID;
        }
        return $page;
    }

    /** A new page at a slug, creating any missing parent pages above it. */
    private function newPage(string $class, string $slug, RecordFile $file): SiteTree
    {
        if (!is_a($class, SiteTree::class, true)) {
            throw new ContentException("{$file->relativePath}: '$class' is not a page class.");
        }
        $parentId = 0;
        $segments = explode('/', $slug);
        $last = array_pop($segments);
        $parentClass = (string) TrackedContent::config()->get('page_class');

        foreach ($segments as $segment) {
            $parent = SiteTree::get()->filter(['URLSegment' => $segment, 'ParentID' => $parentId])->first();
            if (!$parent) {
                $parent = $parentClass::create();
                $parent->Title = ucwords(str_replace(['-', '_'], ' ', $segment));
                $parent->URLSegment = $segment;
                $parent->ParentID = $parentId;
                $parent->write();
                $parent->publishRecursive();
            }
            $parentId = $parent->ID;
        }

        /** @var SiteTree $page */
        $page = $class::create();
        $page->Title = (string) ($file->data['title'] ?? ucwords(str_replace(['-', '_'], ' ', $last)));
        $page->URLSegment = $last;
        $page->ParentID = $parentId;
        $page->write();
        return $page;
    }

    private function fail(SyncReport $report, string $label, \Throwable $e): void
    {
        $report->errors[$label] = $e->getMessage();
        $this->say("<error>$label: {$e->getMessage()}</error>");
    }

    private function say(string $line): void
    {
        $this->output?->writeln($line);
    }
}
