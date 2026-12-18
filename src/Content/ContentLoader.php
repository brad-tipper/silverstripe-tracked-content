<?php

namespace BradTipper\TrackedContent\Content;

use BradTipper\TrackedContent\ContentException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** Finds and parses .json/.yml/.yaml files. A file's path inside its folder (without extension) is its key. */
class ContentLoader
{
    /**
     * @param string $dir absolute folder to read
     * @param string $label folder as shown in messages, e.g. `work`
     * @return list<RecordFile> sorted by path; empty if the folder does not exist
     */
    public function load(string $dir, string $label): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $root = rtrim(str_replace('\\', '/', $dir), '/');
        $paths = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), ['json', 'yml', 'yaml'], true)) {
                $paths[] = str_replace('\\', '/', $file->getPathname());
            }
        }
        sort($paths);

        $files = [];
        foreach ($paths as $path) {
            $relative = ltrim(substr($path, strlen($root)), '/');
            $key = (string) preg_replace('/\.(json|ya?ml)$/i', '', $relative);
            $where = "$label/$relative";
            if (isset($files[$key])) {
                throw new ContentException("Two files use the key '$key': {$files[$key]->relativePath} and $where.");
            }
            $raw = (string) file_get_contents($path);
            $files[$key] = new RecordFile($key, $where, $this->parse($raw, $path, $where), sha1($raw));
        }
        return array_values($files);
    }

    /** The contents of one file, without the checks a sync makes. @return array<string, mixed> */
    public function read(string $path): array
    {
        if (!is_file($path)) {
            throw new ContentException("$path does not exist.");
        }
        return $this->parse((string) file_get_contents($path), $path, $path);
    }

    /** A page slug as written in `page:` links: lower-case URL segments separated by `/`. */
    public static function normaliseSlug(string $slug, string $where = ''): string
    {
        $slug = strtolower(trim($slug, '/'));
        $segment = '[a-z0-9](?:[a-z0-9_-]*[a-z0-9])?';
        if ($slug === '' || !preg_match("#^$segment(?:/$segment)*$#", $slug)) {
            throw new ContentException(($where ? "$where: " : '') . "invalid slug '$slug'.");
        }
        return $slug;
    }

    /** @return array<string, mixed> */
    private function parse(string $raw, string $path, string $where): array
    {
        try {
            $data = str_ends_with(strtolower($path), '.json')
                ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR)
                : Yaml::parse($raw);
        } catch (\JsonException | ParseException $e) {
            throw new ContentException("$where: could not parse: " . $e->getMessage(), 0, $e);
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new ContentException("$where: the file must contain a mapping at the top level.");
        }
        return $data;
    }
}
