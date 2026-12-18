<?php

namespace BradTipper\TrackedContent\Tests;

use BradTipper\TrackedContent\ContentException;
use BradTipper\TrackedContent\Sync\BlockSynchroniser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BlockValidationTest extends TestCase
{
    public function testValidBlocksPass(): void
    {
        BlockSynchroniser::validate([['id' => 'hero', 'type' => 'hero'], ['id' => 'faq-2', 'type' => 'faq']], 'a.yml');
        BlockSynchroniser::validate([], 'a.yml');
        $this->addToAssertionCount(1);
    }

    #[DataProvider('badBlocks')]
    public function testInvalidBlocksNameTheFile(mixed $blocks, string $expected): void
    {
        $this->expectException(ContentException::class);
        $this->expectExceptionMessageMatches($expected);
        BlockSynchroniser::validate($blocks, 'pages/bad.yml');
    }

    public static function badBlocks(): array
    {
        return [
            'not a list' => [['id' => 'a'], '/bad\.yml.*must be a list/'],
            'without id' => [[['type' => 'hero']], '/needs an .id./'],
            'without type' => [[['id' => 'a']], '/needs a .type./'],
            'bad id' => [[['id' => 'a b', 'type' => 'x']], '/needs an .id./'],
            'duplicate id' => [[['id' => 'a', 'type' => 'x'], ['id' => 'a', 'type' => 'y']], '/used twice/'],
        ];
    }
}
