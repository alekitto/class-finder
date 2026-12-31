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

use function array_map;
use function array_values;
use function assert;
use function bin2hex;
use function class_exists;
use function dirname;
use function file_put_contents;
use function is_dir;
use function iterator_to_array;
use function ksort;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sort;
use function sprintf;
use function str_replace;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function unlink;

use const DIRECTORY_SEPARATOR;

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
     * @param string[] $filtered The files which are passed to the path filter
     */
    #[DataProvider('provideLayouts')]
    public function testFinderShouldLoadOnlyTheClassesOfTheRequestedNamespaces(
        Closure $configure,
        array $classes,
        array $namespaces,
        array $found,
        array $notLoaded,
        array $filtered,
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
     * @param string[] $filtered The files which are passed to the path filter
     */
    #[DataProvider('provideLayouts')]
    public function testFinderShouldPassOnlyTheFilesOfTheRequestedNamespacesToThePathFilter(
        Closure $configure,
        array $classes,
        array $namespaces,
        array $found,
        array $notLoaded,
        array $filtered,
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

        sort($paths);
        self::assertSame($this->paths($filtered), $paths);
    }

    /** @return iterable<string, array{Closure(ClassLoader, string, string): void, array<string, string>, string[], string[], string[], string[]}> */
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
            ['src/GraphQL/Query.php', 'src/GraphQL/Type/Lease.php'],
        ];

        yield 'two namespaces inside a psr-4 prefix' => [
            $psr4,
            $inPsr4,
            ['GraphQL\Type', 'Entity'],
            ['Entity\Lease', 'GraphQL\Type\Lease'],
            ['GraphQL\Query', 'GraphQLite\Schema', 'Kernel'],
            ['src/Entity/Lease.php', 'src/GraphQL/Type/Lease.php'],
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
            ['types/Lease.php'],
        ];

        yield 'a directory which differs from the namespace in case' => [
            $psr4,
            ['src/graphql/Query.php' => 'GraphQL\Query', 'src/entity/Lease.php' => 'Entity\Lease'],
            ['GraphQL'],
            ['GraphQL\Query'],
            ['Entity\Lease'],
            ['src/graphql/Query.php'],
        ];

        // The path filter is called before a file is read: it receives a file which does not declare its class.
        yield 'a file which declares a class under another name' => [
            $psr4,
            [
                'src/GraphQL/Query.php' => 'GraphQL\Query',
                'src/GraphQL/Mutation.php' => 'GraphQL\Subscription',
                'src/Entity/Lease.php' => 'Entity\Lease',
            ],
            ['GraphQL'],
            ['GraphQL\Query'],
            ['Entity\Lease'],
            ['src/GraphQL/Mutation.php', 'src/GraphQL/Query.php'],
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
            ['lib/%s/GraphQL/Query.php'],
        ];

        yield 'a psr-4 fallback directory' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->addPsr4('', $dir . '/lib');
            },
            $inFullPath,
            ['GraphQL'],
            ['GraphQL\Query'],
            ['Entity\Lease'],
            ['lib/%s/GraphQL/Query.php'],
        ];

        yield 'a psr-0 fallback directory' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->add('', $dir . '/lib');
            },
            $inFullPath,
            ['GraphQL'],
            ['GraphQL\Query'],
            ['Entity\Lease'],
            ['lib/%s/GraphQL/Query.php'],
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
            ['classes/Query.php'],
        ];
    }

    /** @param Closure(ClassLoader, string, string): void $configure Receives the loader, the vendor and its directory */
    #[DataProvider('provideLayoutsWithoutAutoloading')]
    public function testFinderShouldStillLoadEveryClassWithoutAutoloading(Closure $configure): void
    {
        $configure($this->loader, $this->vendor, $this->dir);
        $this->declareClass('src/GraphQL/Query.php', 'GraphQL\Query');
        $this->declareClass('src/Entity/Lease.php', 'Entity\Lease');

        $paths = [];
        $finder = (new ComposerFinder($this->loader))
            ->useAutoloading(false)
            ->inNamespace($this->inVendor(['GraphQL']))
            ->pathFilter(static function (string $path) use (&$paths): bool {
                $paths[] = $path;

                return true;
            });

        self::assertSame($this->inVendor(['GraphQL\Query']), $this->classNames($finder));
        self::assertTrue(class_exists($this->vendor . '\Entity\Lease', false));

        sort($paths);
        self::assertSame($this->paths(['src/Entity/Lease.php', 'src/GraphQL/Query.php']), $paths);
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

    /** @param Closure(ClassLoader, string, string): void $configure Receives the loader, the vendor and its directory */
    #[DataProvider('provideLayoutsWithAnAlias')]
    public function testFinderShouldNotYieldAnAliasOutsideTheRequestedNamespaces(
        Closure $configure,
        string $classFile,
        string $aliasFile,
    ): void {
        $configure($this->loader, $this->vendor, $this->dir);
        $this->declareClass(sprintf($classFile, $this->vendor), 'Api\Post');
        $this->declareAlias(sprintf($aliasFile, $this->vendor), 'Old\Post', 'Api\Post');

        $finder = (new ComposerFinder($this->loader))->inNamespace($this->inVendor(['Api']));

        self::assertSame(
            [$this->vendor . '\Api\Post' => $this->vendor . '\Api\Post'],
            $this->classNamesByKey($finder),
        );
        self::assertFalse(class_exists($this->vendor . '\Old\Post', false), 'The alias has been loaded');
        $this->assertAliasLeadsToClass('Old\Post', 'Api\Post');
    }

    /** @param Closure(ClassLoader, string, string): void $configure Receives the loader, the vendor and its directory */
    #[DataProvider('provideLayoutsWithAnAlias')]
    public function testFinderShouldNotYieldAnAliasOfAClassOutsideTheRequestedNamespaces(
        Closure $configure,
        string $classFile,
        string $aliasFile,
    ): void {
        $configure($this->loader, $this->vendor, $this->dir);
        $this->declareClass(sprintf($classFile, $this->vendor), 'Api\Post');
        $this->declareAlias(sprintf($aliasFile, $this->vendor), 'Old\Post', 'Api\Post');

        $finder = (new ComposerFinder($this->loader))->inNamespace($this->inVendor(['Old']));

        self::assertSame([], $this->classNamesByKey($finder));
        self::assertTrue(class_exists($this->vendor . '\Old\Post', false), 'The alias has not been loaded');
        $this->assertAliasLeadsToClass('Old\Post', 'Api\Post');
    }

    /** @return iterable<string, array{Closure(ClassLoader, string, string): void, string, string}> */
    public static function provideLayoutsWithAnAlias(): iterable
    {
        yield 'a psr-4 prefix' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->addPsr4($vendor . '\\', $dir . '/src');
            },
            'src/Api/Post.php',
            'src/Old/Post.php',
        ];

        yield 'a psr-4 prefix of the alias, before the one of the class' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->addPsr4($vendor . '\\Old\\', $dir . '/old');
                $loader->addPsr4($vendor . '\\Api\\', $dir . '/api');
            },
            'api/Post.php',
            'old/Post.php',
        ];

        yield 'a psr-0 prefix' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->add($vendor . '\\', $dir . '/lib');
            },
            'lib/%s/Api/Post.php',
            'lib/%s/Old/Post.php',
        ];

        yield 'a class map' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->addClassMap([
                    $vendor . '\Old\Post' => $dir . '/classes/OldPost.php',
                    $vendor . '\Api\Post' => $dir . '/classes/Post.php',
                ]);
            },
            'classes/Post.php',
            'classes/OldPost.php',
        ];
    }

    /**
     * Before a class outside the requested namespaces was skipped without being loaded, the alias was yielded
     * with the reflector of the class: one result, which is none now.
     *
     * @param Closure(ClassLoader, string, string): void $configure Receives the loader, the vendor and its directory
     */
    #[DataProvider('provideLayoutsWithAnAliasAlone')]
    public function testFinderShouldNotYieldAClassWhichIsOnlyFoundUnderAnAliasOutsideTheRequestedNamespaces(
        Closure $configure,
        string $aliasFile,
    ): void {
        $configure($this->loader, $this->vendor, $this->dir);
        $this->loadClassOutsideTheLoader('Api\Post');
        $this->declareAlias(sprintf($aliasFile, $this->vendor), 'Old\Post', 'Api\Post');

        $finder = (new ComposerFinder($this->loader))->inNamespace($this->inVendor(['Api']));

        self::assertSame([], $this->classNamesByKey($finder));
        self::assertFalse(class_exists($this->vendor . '\Old\Post', false), 'The alias has been loaded');
        $this->assertAliasLeadsToClass('Old\Post', 'Api\Post');
    }

    /** @param Closure(ClassLoader, string, string): void $configure Receives the loader, the vendor and its directory */
    #[DataProvider('provideLayoutsWithAnAliasAlone')]
    public function testFinderShouldStillYieldAnAliasOutsideTheRequestedNamespacesWithoutAutoloading(
        Closure $configure,
        string $aliasFile,
    ): void {
        $configure($this->loader, $this->vendor, $this->dir);
        $this->loadClassOutsideTheLoader('Api\Post');
        $this->declareAlias(sprintf($aliasFile, $this->vendor), 'Old\Post', 'Api\Post');

        $finder = (new ComposerFinder($this->loader))
            ->useAutoloading(false)
            ->inNamespace($this->inVendor(['Api']));

        self::assertSame(
            [$this->vendor . '\Old\Post' => $this->vendor . '\Api\Post'],
            $this->classNamesByKey($finder),
        );
    }

    /** @return iterable<string, array{Closure(ClassLoader, string, string): void, string}> */
    public static function provideLayoutsWithAnAliasAlone(): iterable
    {
        yield 'a psr-4 prefix' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->addPsr4($vendor . '\\', $dir . '/src');
            },
            'src/Old/Post.php',
        ];

        yield 'a psr-0 prefix' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->add($vendor . '\\', $dir . '/lib');
            },
            'lib/%s/Old/Post.php',
        ];

        yield 'a class map' => [
            static function (ClassLoader $loader, string $vendor, string $dir): void {
                $loader->addClassMap([$vendor . '\Old\Post' => $dir . '/classes/OldPost.php']);
            },
            'classes/OldPost.php',
        ];
    }

    private function declareClass(string $file, string $class): void
    {
        $class = $this->vendor . '\\' . $class;
        $separator = (int) strrpos($class, '\\');

        $this->write($file, sprintf(
            "<?php\n\nnamespace %s;\n\nclass %s\n{\n}\n",
            substr($class, 0, $separator),
            substr($class, $separator + 1),
        ));
    }

    private function declareAlias(string $file, string $alias, string $class): void
    {
        $this->write($file, sprintf(
            "<?php\n\nclass_alias(\\%1\$s\\%3\$s::class, \\%1\$s\\%2\$s::class);\n",
            $this->vendor,
            $alias,
            $class,
        ));
    }

    /**
     * Declares a class which no prefix and no class map of the loader leads to, and loads it,
     * as a file of the "autoload.files" of composer would.
     */
    private function loadClassOutsideTheLoader(string $class): void
    {
        $this->declareClass('files/class.php', $class);

        require $this->dir . '/files/class.php';

        self::assertTrue(class_exists($this->vendor . '\\' . $class, false));
    }

    /**
     * The fixture is sound: an empty result, or an alias which is not yielded, is not the one of a file
     * which declares no alias.
     */
    private function assertAliasLeadsToClass(string $alias, string $class): void
    {
        self::assertSame(
            $this->vendor . '\\' . $class,
            (new ReflectionClass($this->vendor . '\\' . $alias))->getName(),
        );
    }

    private function write(string $file, string $code): void
    {
        $file = $this->dir . '/' . $file;
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }

        file_put_contents($file, $code);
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
     * The paths the path filter receives for the given files, sorted.
     *
     * @param string[] $files A "%s" in a file is the vendor
     *
     * @return string[]
     */
    private function paths(array $files): array
    {
        $dir = str_replace(DIRECTORY_SEPARATOR, '/', $this->dir);
        $paths = array_map(fn (string $file): string => $dir . '/' . sprintf($file, $this->vendor), $files);
        sort($paths);

        return $paths;
    }

    /**
     * The name each found class is declared with, by the name it has been found under, sorted.
     *
     * @return array<string, string>
     */
    private function classNamesByKey(ComposerFinder $finder): array
    {
        $names = array_map(
            static fn (ReflectionClass $class): string => $class->getName(),
            iterator_to_array($finder),
        );
        ksort($names);

        return $names;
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
