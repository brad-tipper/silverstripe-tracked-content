<?php

namespace BradTipper\TrackedContent\Assets;

use BradTipper\TrackedContent\ContentException;
use BradTipper\TrackedContent\TrackedContent;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\Core\Injector\Injector;

/**
 * Imports committed files into the media library, in a read-only managed folder. `@hero.png` is looked up in the
 * folder named after the record file (`about.yml` => `about/`), then under `<content_dir>/assets`.
 * Re-running is idempotent: a file is matched by its path, replaced only when its content hash changed.
 */
class AssetImporter
{
    /** @var array<string, File> */
    private array $imported = [];

    /** @var string|null folder beside the record file being synced, relative to the content directory */
    private ?string $recordFolder = null;

    /** `@refs` now resolve against this record file's own folder first: `work/a.yml` looks in `work/a/`. */
    public function forRecord(string $relativePath): void
    {
        $this->recordFolder = (string) preg_replace('/\.(json|ya?ml)$/i', '', $relativePath);
    }

    /** sha1 of the committed file; throws if it does not exist. Does not touch the media library. */
    public function hashOf(string $ref): string
    {
        [$absolute] = $this->resolve($ref);
        return (string) sha1_file($absolute);
    }

    public function import(string $ref): File
    {
        [$absolute, $relative] = $this->resolve($ref);
        if (isset($this->imported[$relative])) {
            return $this->imported[$relative];
        }
        $hash = (string) sha1_file($absolute);

        /** @var File|null $file */
        $file = File::get()->filter('ManagedPath', $relative)->first();
        if ($file && $file->ManagedHash === $hash && $file->exists()) {
            return $this->imported[$relative] = $file;
        }

        $directory = dirname($relative);
        $folderPath = trim((string) TrackedContent::config()->get('asset_folder'), '/')
            . ($directory !== '.' ? '/' . $directory : '');
        $folder = Folder::find_or_make($folderPath);
        $this->markFolders($folder);

        $basename = basename($relative);
        if (!$file) {
            $class = File::get_class_for_file_extension(strtolower(pathinfo($basename, PATHINFO_EXTENSION)));
            /** @var File $file */
            $file = Injector::inst()->create($class);
            $file->ParentID = $folder->ID;
        }
        $file->setFromLocalFile($absolute, $folder->getFilename() . $basename, null, null, [
            'conflict' => AssetStore::CONFLICT_OVERWRITE,
        ]);
        $file->ManagedPath = $relative;
        $file->ManagedHash = $hash;
        $file->write();
        $file->publishSingle();

        return $this->imported[$relative] = $file;
    }

    /**
     * A ref is looked up beside the record file first, then in the shared assets folder.
     *
     * @return array{0: string, 1: string} absolute path, and the path that identifies it in the media library
     */
    private function resolve(string $ref): array
    {
        $name = ltrim(substr($ref, 1), '/');
        $content = TrackedContent::config()->get('content_dir');
        $local = $this->recordFolder === null ? null : $this->within(TrackedContent::contentDir() . '/' . $this->recordFolder, $name);
        $relative = $local ? $this->recordFolder . '/' . $name : $name;
        $shared = $this->within(TrackedContent::assetsDir(), $relative);
        if ($local && $shared) {
            throw new ContentException("Asset '$ref' is ambiguous: it is in both $content/{$this->recordFolder} and $content/assets.");
        }
        $absolute = $local ?: $shared;
        if (!$ref || $ref[0] !== '@' || !$absolute) {
            $beside = $this->recordFolder === null ? '' : "$content/{$this->recordFolder}/ or ";
            throw new ContentException("Asset '$ref' not found. Commit it under $beside$content/assets/ and reference it as @path/to/file.");
        }
        return [$absolute, str_replace('\\', '/', $relative)];
    }

    /** The real path of a file inside a folder, or null if there is none (or it points outside the folder). */
    private function within(string $folder, string $name): ?string
    {
        $root = realpath($folder);
        $absolute = $root ? realpath($root . '/' . $name) : false;
        $inside = $absolute && str_starts_with(str_replace('\\', '/', $absolute), rtrim(str_replace('\\', '/', $root), '/') . '/');
        return $inside && is_file($absolute) ? $absolute : null;
    }

    /** Mark every folder in the chain as managed, so the CMS leaves them read-only. */
    private function markFolders(Folder $folder): void
    {
        for ($f = $folder; $f && $f->exists(); $f = $f->ParentID ? Folder::get()->byID($f->ParentID) : null) {
            if (!$f->ManagedPath) {
                $f->ManagedPath = '(folder)';
                $f->write();
            }
        }
    }
}
