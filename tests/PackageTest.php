<?php

declare(strict_types=1);

namespace OctaVideo\Tests;

use OctaVideo\Internal\Text;
use OctaVideo\OctaVideo;
use PHPUnit\Framework\TestCase;

final class PackageTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function composer(): array
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        /** @var array<string, mixed> $composer */
        return $composer;
    }

    public function testVersionIsSemverAndComposerJsonHasNoneOfItsOwnPackagistReadsTheTag(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/D', OctaVideo::VERSION);
        self::assertArrayNotHasKey('version', self::composer());
    }

    public function testShipsTheReposLicenseUnchanged(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertFileEquals("{$root}/LICENSE", dirname(__DIR__) . '/LICENSE');
        self::assertSame('proprietary', self::composer()['license']);
    }

    public function testNeedsNoExtensionComposerDoesntName(): void
    {
        $require = self::composer()['require'];
        self::assertIsArray($require);
        self::assertSame(['php', 'ext-curl', 'ext-json'], array_keys($require));
        self::assertSame('>=8.1', $require['php']);
        // No mbstring, intl or ctype: the code itself.
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__) . '/src')) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $code = (string) file_get_contents($file->getPathname());
                self::assertDoesNotMatchRegularExpression('/\b(mb_|iconv|grapheme_|ctype_|normalizer_)\w*\(/', $code, $file->getPathname());
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function characters(): iterable
    {
        yield 'ASCII' => ['a'];
        yield 'two bytes' => ['é'];
        yield 'three bytes' => ['€'];
        yield 'four bytes' => ['🎬'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('characters')]
    public function testAnAnswersStartForAnExceptionIsAtMost1000BytesNeverHalfACharacter(string $character): void
    {
        foreach (['', 'x', 'xx', 'xxx'] as $shift) {
            $text = $shift . str_repeat($character, 1200);
            $start = Text::start($text);
            self::assertLessThanOrEqual(1000, strlen($start));
            self::assertGreaterThan(996, strlen($start));
            self::assertStringStartsWith($start, $text);
            self::assertSame(1, preg_match('//u', $start), 'valid UTF-8');
        }
        self::assertSame('short', Text::start('short'));
    }
}
