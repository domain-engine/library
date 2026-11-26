<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Documentation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every PHP snippet of the tutorial is code the test suite runs, so the tutorial cannot drift from the library.
 *
 * Lines are compared without indentation, blank lines and comments. A line "// ..." in a snippet marks
 * omitted code: the parts around it must appear in the same file, in that order.
 */
final class TutorialSnippetsTest extends TestCase
{
    private const TUTORIAL = __DIR__ . '/../../docs/process-managers/tutorial.md';

    private const OMISSION = '// ...';

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function snippets(): iterable
    {
        preg_match_all('/```php\n(.*?)```/s', (string) file_get_contents(self::TUTORIAL), $blocks);

        foreach ($blocks[1] as $number => $block) {
            yield sprintf('snippet %d', $number + 1) => [explode("\n", $block)];
        }
    }

    /**
     * @param list<string> $snippet
     */
    #[Test]
    #[DataProvider('snippets')]
    public function aTutorialSnippetIsCodeOfTheTestSuite(array $snippet): void
    {
        foreach (self::testSuiteSources() as $source) {
            if (self::containsInOrder($source, self::parts($snippet))) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        self::fail("This tutorial snippet is not code of the test suite:\n" . implode("\n", $snippet));
    }

    /**
     * @param list<string> $snippet
     * @return list<list<string>>
     */
    private static function parts(array $snippet): array
    {
        $parts = [[]];

        foreach ($snippet as $line) {
            if (self::OMISSION === trim($line)) {
                $parts[] = [];
                continue;
            }

            $parts[array_key_last($parts)][] = $line;
        }

        return array_map(self::significant(...), $parts);
    }

    /**
     * @param list<list<string>> $parts
     * @param list<string> $source
     */
    private static function containsInOrder(array $source, array $parts): bool
    {
        $offset = 0;

        foreach ($parts as $part) {
            $position = self::find($source, $part, $offset);

            if (null === $position) {
                return false;
            }

            $offset = $position + count($part);
        }

        return true;
    }

    /**
     * @param list<string> $source
     * @param list<string> $part
     */
    private static function find(array $source, array $part, int $offset): ?int
    {
        for ($position = $offset; $position + count($part) <= count($source); ++$position) {
            if (array_slice($source, $position, count($part)) === $part) {
                return $position;
            }
        }

        return null;
    }

    /**
     * @return iterable<list<string>>
     */
    private static function testSuiteSources(): iterable
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/..'));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            yield self::significant(explode("\n", (string) file_get_contents($file->getPathname())));
        }
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private static function significant(array $lines): array
    {
        return array_values(array_filter(
            array_map(trim(...), $lines),
            static fn (string $line): bool => '' !== $line && !self::isComment($line),
        ));
    }

    private static function isComment(string $line): bool
    {
        return str_starts_with($line, '//')
            || str_starts_with($line, '/*')
            || str_starts_with($line, '*');
    }
}
