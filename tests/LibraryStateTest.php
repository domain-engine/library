<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests;

use DomainEngine\Library\Workflow\Process\ProcessDefinition;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionProperty;
use SplFileInfo;

/**
 * A long-running worker (RoadRunner, FrankenPHP, Swoole) keeps the library loaded between requests, so nothing of one
 * request may stay in it for the next.
 */
final class LibraryStateTest extends TestCase
{
    #[Test]
    public function theLibraryRemembersNothingBetweenRequestsButTheDefinitionsOfProcessClasses(): void
    {
        $source = dirname(__DIR__) . '/src/';
        $static = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
            $class = 'DomainEngine\\Library\\' . strtr(substr($file->getPathname(), strlen($source), -4), '/', '\\');

            if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
                self::fail(sprintf('%s does not declare %s.', $file->getPathname(), $class));
            }

            foreach ((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_STATIC) as $property) {
                if ($property->class === $class) {
                    $static[] = $class . '::$' . $property->getName();
                }
            }
        }

        self::assertSame(
            [ProcessDefinition::class . '::$definitions'],
            $static,
            'a definition never changes, so a worker may keep it; any other static state would outlive its request',
        );
    }
}
