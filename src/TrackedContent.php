<?php

namespace BradTipper\TrackedContent;

use BradTipper\TrackedContent\Content\Collection;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Configurable;

/** Module settings (see _config/tracked-content.yml). */
final class TrackedContent
{
    use Configurable;

    /** Bump when the sync output changes for the same files, so every record re-syncs once. */
    public const FORMAT_VERSION = '2';

    private static string $content_dir = 'app/content';

    private static string $asset_folder = 'Managed';

    /** Class for page files whose collection and file do not name one. */
    private static string $page_class = 'Page';

    private static bool $publish = true;

    /** @var array<string, class-string> */
    private static array $types = [];

    /** @var array<string, array<string, mixed>> */
    private static array $collections = [];

    public static function contentDir(): string
    {
        return rtrim(Director::baseFolder(), '/\\') . '/' . trim((string) self::config()->get('content_dir'), '/\\');
    }

    public static function assetsDir(): string
    {
        return self::contentDir() . '/assets';
    }

    public static function taxonomiesDir(): string
    {
        return self::contentDir() . '/taxonomies';
    }

    /** @return array<string, Collection> */
    public static function collections(): array
    {
        $collections = [];
        foreach ((array) self::config()->get('collections') as $name => $settings) {
            if ($settings) {
                $collections[$name] = Collection::fromConfig((string) $name, (array) $settings);
            }
        }
        return $collections;
    }
}
