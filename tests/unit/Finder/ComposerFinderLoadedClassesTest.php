<?php

declare(strict_types=1);

namespace Kcs\ClassFinder\Tests\unit\Finder;

use Closure;
use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use Kcs\ClassFinder\Finder\ComposerFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

use function array_filter;
use function array_map;
use function array_values;
use function assert;
use function bin2hex;
use function class_exists;
use function dirname;
use function file_put_contents;
use function in_array;
use function is_dir;
use function iterator_to_array;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sort;
use function sprintf;
use function str_ends_with;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function unlink;

/**
 * The finder should not load the classes which are outside the requested namespaces.
 */
class ComposerFinderLoadedClassesTest extends TestCase
{
    private string $dir;
    private string $vendor;
    private ClassLoader $loader;

    protected function setUp(): void
    {
        $this->loader = new ClassLoader();
        $this->loader->register();

        // A loaded class stays loaded: each test declares its classes under a vendor of its own.
        $this->vendor = 'Vendor' . bin2hex(random_bytes(8));
        $this->dir = sys_get_temp_dir() . '/class-finder-' . $this->vendor;
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->loader->unregister();

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            assert($file instanceof SplFileInfo);
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->dir);
    }

    /**
     * @param Closure(ClassLoader, string, string): void $configure Receives the loader, the vendor and its directory
     * @param array<string, string> $classes Class name after the vendor, by file. A "%s" in the file is the vendor
     * @param string[] $namespaces
     * @param string[] $found
     * @param string[] $notLoaded
     */
    #[DataProvider('provideLayouts')]
    public function testFinderShouldLoadOnlyTheClassesOfTheRequestedNamespaces(
        Closure $configure,
        array $classes,
        array $namespaces,
        array $found,
        array $notLoaded,
    ): void {
        $configure($this->loader, $this->vendor, $this->dir);
        foreach ($classes as $file => $class) {
            $this->declareClass(sprintf($file, $this->vendor), $class);
        }

        $finder = (new ComposerFinder($this->loader))->inNamespace($this->inVendor($namespaces));

        self::assertSame($this->inVendor($found), $this->classNames($finder));
        foreach ($this->inVendor($notLoaded) as $class) {
            self::assertFalse(class_exists($class, false), $class . ' has been loaded');
        }
    }

    /**
     * @param Closure(ClassLoader, string, string): void $configure Receives the loader, the vendor and its directory
     * @param array<string, string> $classes Class name after the vendor, by file. A "%s" in the file is the vendor
     * @param string[] $namespaces
     * @param string[] $found
     * @param string[] $notLoaded
     */
    #[DataProvider('provideLayouts')]
    public function testFinderShouldNotPassTheFilesOfOtherNamespacesToThePathFilter(
        Closure $configure,
        array $classes,
        array $namespaces,
        array $found,
        array $notLoaded,
    ): void {
        $configure($this->loader, $this->vendor, $this->dir);
        foreach ($classes as $file => $class) {
            $this->declareClass(sprintf($file, $this->vendor), $class);
        }

        $paths = [];
        $finder = (new ComposerFinder($this->loader))
            ->inNamespace($this->inVendor($namespaces))
            ->pathFilter(static function (string $path) use (&$paths): bool {
                $paths[] = $path;

                return true;
            });

        self::assertSame($this->inVendor($found), $this->classNames($finder));
        foreach ($classes as $file => $class) {
            if (! in_array($class, $notLoaded, true)) {
                continue;
            }

            $file = sprintf($file, $this->vendor);
            $passed = array_filter($paths, static fn (string $path) => str_ends_with($path, '/' . $file));
            self::assertSame([], $passed, $file . ' has been passed');
        }
    }

    /** @return iterable<string, array{Closure(ClassLoader, string, string): void, array<string, string>, string[], string[], string[]}> */
    public static function provideLayouts(): iterable
    {
        $psr4 = static function (ClassLoader $loader, string $vendor, string $dir): void {
            $loader->addPsr4($vendor . '\\', $dir . '/src');
        };

        $inPsr4 = [
            'src/GraphQL/Query.php' => 'GraphQL\Query',
            'src/GraphQL/Type/Lease.php' => 'GraphQL\Type\Lease',
            'src/GraphQLite/Schema.php' => 'GraphQLite\Schema',
            'src/Entity/Lease.php' => 'Entity\Lease',
            'src/Kernel.php' => 'Kernel',
        ];

        yield 'a namespace inside a psr-4 prefix' => [
            $psr4,
            $inPsr4,
            ['GraphQL'],
            ['GraphQL\Query', 'GraphQL\Type\Lease'],
            ['GraphQLite\Schema', 'Entity\Lease', 'Kernel'],
        ];

        yield 'two namespaces inside a psr-4 prefix' => [
            $psr4,
            $inPsr4,
            ['GraphQL\Type', 'Entity'],
            ['Entity\Lease', 'GraphQL\Type\Lease'],
            ['GraphQL\Query', 'GraphQLite\Schema', 'Kernel'],
        ];

        yield 'a psr-4 prefix inside the namespace, beside another prefix of the vendor' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->addPsr4($vendor . '\\GraphQL\\Type\\', $dir . '/types');
                $loader->addPsr4($vendor . '\\Entity\\', $dir . '/entities');
            },
            ['types/Lease.php' => 'GraphQL\Type\Lease', 'entities/Lease.php' => 'Entity\Lease'],
            ['GraphQL'],
            ['GraphQL\Type\Lease'],
            ['Entity\Lease'],
        ];

        yield 'a directory which differs from the namespace in case' => [
            $psr4,
            ['src/graphql/Query.php' => 'GraphQL\Query', 'src/entity/Lease.php' => 'Entity\Lease'],
            ['GraphQL'],
            ['GraphQL\Query'],
            ['Entity\Lease'],
        ];

        $inFullPath = ['lib/%s/GraphQL/Query.php' => 'GraphQL\Query', 'lib/%s/Entity/Lease.php' => 'Entity\Lease'];

        yield 'a psr-0 prefix' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->add($vendor . '\\', $dir . '/lib');
            },
            $inFullPath,
            ['GraphQL'],
            ['GraphQL\Query'],
            ['Entity\Lease'],
        ];

        yield 'a psr-4 fallback directory' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->addPsr4('', $dir . '/lib');
            },
            $inFullPath,
            ['GraphQL'],
            ['GraphQL\Query'],
            ['Entity\Lease'],
        ];

        yield 'a psr-0 fallback directory' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->add('', $dir . '/lib');
            },
            $inFullPath,
            ['GraphQL'],
            ['GraphQL\Query'],
            ['Entity\Lease'],
        ];

        yield 'a class map' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->addClassMap([
                    $vendor . '\GraphQL\Query' => $dir . '/classes/Query.php',
                    $vendor . '\Entity\Lease' => $dir . '/classes/Lease.php',
                ]);
            },
            ['classes/Query.php' => 'GraphQL\Query', 'classes/Lease.php' => 'Entity\Lease'],
            ['GraphQL'],
            ['GraphQL\Query'],
            ['Entity\Lease'],
        ];
    }

    /** @param Closure(ClassLoader, string, string): void $configure Receives the loader, the vendor and its directory */
    #[DataProvider('provideLayoutsWithoutAutoloading')]
    public function testFinderShouldStillLoadEveryClassWithoutAutoloading(Closure $configure): void
    {
        $configure($this->loader, $this->vendor, $this->dir);
        $this->declareClass('src/GraphQL/Query.php', 'GraphQL\Query');
        $this->declareClass('src/Entity/Lease.php', 'Entity\Lease');

        $finder = (new ComposerFinder($this->loader))
            ->useAutoloading(false)
            ->inNamespace($this->inVendor(['GraphQL']));

        self::assertSame($this->inVendor(['GraphQL\Query']), $this->classNames($finder));
        self::assertTrue(class_exists($this->vendor . '\Entity\Lease', false));
    }

    /** @return iterable<string, array{Closure(ClassLoader, string, string): void}> */
    public static function provideLayoutsWithoutAutoloading(): iterable
    {
        yield 'a psr-4 prefix' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->addPsr4($vendor . '\\', $dir . '/src');
            },
        ];

        yield 'a class map' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->addClassMap([
                    $vendor . '\GraphQL\Query' => $dir . '/src/GraphQL/Query.php',
                    $vendor . '\Entity\Lease' => $dir . '/src/Entity/Lease.php',
                ]);
            },
        ];
    }

    private function declareClass(string $file, string $class): void
    {
        $file = $this->dir . '/' . $file;
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }

        $class = $this->vendor . '\\' . $class;
        $separator = (int) strrpos($class, '\\');

        file_put_contents($file, sprintf(
            "<?php\n\nnamespace %s;\n\nclass %s\n{\n}\n",
            substr($class, 0, $separator),
            substr($class, $separator + 1),
        ));
    }

    /**
     * @param string[] $names
     *
     * @return string[]
     */
    private function inVendor(array $names): array
    {
        return array_map(fn (string $name): string => $this->vendor . '\\' . $name, $names);
    }

    /**
     * The names the found classes are declared with, sorted.
     *
     * @return string[]
     */
    private function classNames(ComposerFinder $finder): array
    {
        $names = array_map(
            static fn (ReflectionClass $class): string => $class->getName(),
            array_values(iterator_to_array($finder)),
        );
        sort($names);

        return $names;
    }
}
