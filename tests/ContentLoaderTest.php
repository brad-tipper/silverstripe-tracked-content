<?php

namespace BradTipper\TrackedContent\Tests;

use BradTipper\TrackedContent\Content\Collection;
use BradTipper\TrackedContent\Content\ContentLoader;
use BradTipper\TrackedContent\ContentException;
use PHPUnit\Framework\TestCase;

/** Pure file parsing and validation: no database or framework boot needed. */
class ContentLoaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tc-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/nested', 0777, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    public function testKeysComeFromPathsAndFormatsMix(): void
    {
        file_put_contents($this->dir . '/b.json', '{"title": "B", "cover": "@b.jpg"}');
        file_put_contents($this->dir . '/nested/a.yml', "title: A\ncontent: '<img src=\"@a.png\">'\n");
        $files = (new ContentLoader())->load($this->dir, 'work');

        $this->assertSame(['b', 'nested/a'], array_column($files, 'key'));
        $this->assertSame('work/nested/a.yml', $files[1]->relativePath);
        $this->assertSame(['@b.jpg'], $files[0]->assetRefs());
        $this->assertSame(['@a.png'], $files[1]->assetRefs());
    }

    public function testAssetRefsAreCollectedFromNestedValues(): void
    {
        file_put_contents($this->dir . '/a.yml', "blocks:\n  - id: h\n    media: '@a.png'\n    buttons:\n      - {text: x, icon: '@b.svg'}\n");
        $file = (new ContentLoader())->load($this->dir, 'pages')[0];

        $this->assertSame(['@a.png', '@b.svg'], $file->assetRefs());
    }

    public function testDuplicateKeysAreErrors(): void
    {
        file_put_contents($this->dir . '/a.json', '{"title": "A"}');
        file_put_contents($this->dir . '/a.yml', 'title: A');
        $this->expectException(ContentException::class);
        (new ContentLoader())->load($this->dir, 'work');
    }

    public function testListAtTopLevelIsAnError(): void
    {
        file_put_contents($this->dir . '/a.yml', "- one\n- two\n");
        $this->expectException(ContentException::class);
        $this->expectExceptionMessageMatches('/a\.yml.*mapping/');
        (new ContentLoader())->load($this->dir, 'work');
    }

    public function testMissingFolderIsEmpty(): void
    {
        $this->assertSame([], (new ContentLoader())->load($this->dir . '/nope', 'nope'));
    }

    public function testSlugsComeFromPathsBelowTheHolder(): void
    {
        $root = Collection::fromConfig('pages', []);
        $this->assertSame('home', $root->slugFor('index', [], 'f'));
        $this->assertSame('about', $root->slugFor('about', [], 'f'));
        $this->assertSame('help/billing', $root->slugFor('help/billing', [], 'f'));
        $this->assertSame('help', $root->slugFor('help/index', [], 'f'));

        $work = Collection::fromConfig('work', ['holder' => '/Work/']);
        $this->assertSame('work', $work->slugFor('index', [], 'f'));
        $this->assertSame('work/venture-build', $work->slugFor('venture-build', [], 'f'));
    }

    public function testExplicitSlugOverridesThePath(): void
    {
        $this->assertSame('about/team', Collection::fromConfig('pages', [])->slugFor('whatever', ['slug' => '/About/Team/'], 'f'));
    }

    public function testBadSlugsAreRejected(): void
    {
        $this->expectException(ContentException::class);
        Collection::fromConfig('pages', [])->slugFor('x', ['slug' => '../etc'], 'x.yml');
    }

    public function testCollectionSettingsAreValidated(): void
    {
        $collection = Collection::fromConfig('work', ['class' => 'App\\Work', 'holder' => 'work']);
        $this->assertSame('work', $collection->dir);
        $this->assertSame('release', $collection->onMissing);

        foreach ([['typo' => 1], ['on_missing' => 'maybe'], ['dir' => 'assets'], ['dir' => '../x']] as $bad) {
            try {
                Collection::fromConfig('work', $bad);
                $this->fail('expected ' . json_encode($bad) . ' to be refused');
            } catch (ContentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
