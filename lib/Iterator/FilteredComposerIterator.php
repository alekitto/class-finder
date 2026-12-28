<?php

declare(strict_types=1);

namespace Kcs\ClassFinder\Iterator;

use Closure;
use Composer\Autoload\ClassLoader;
use Generator;
use Kcs\ClassFinder\PathNormalizer;
use Kcs\ClassFinder\Reflection\NativeReflectorFactory;
use Kcs\ClassFinder\Reflection\ReflectorFactoryInterface;
use Kcs\ClassFinder\Util\ErrorHandler;
use ReflectionClass;
use Throwable;

use function array_any;
use function array_map;
use function array_unique;
use function explode;
use function min;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strncasecmp;

/**
 * Iterates over classes defined in a composer-generated ClassLoader
 * and do some dirty filtering.
 *
 * This class is for internal use.
 * Do not use it directly: its filters are not precise enough, and
 * would lead to bad results.
 *
 * @internal
 *
 * @extends ClassIterator<ReflectionClass<object>>
 */
final class FilteredComposerIterator extends ClassIterator
{
    use RecursiveIteratorTrait;

    private ReflectorFactoryInterface $reflectorFactory;

    /** @var string[]|null */
    private array|null $namespaces = null;

    /** @var string[]|null */
    private array|null $dirs;

    /**
     * @param string[]|null $namespaces
     * @param string[]|null $notNamespaces
     * @param string[]|null $dirs
     */
    public function __construct(
        private readonly ClassLoader $classLoader,
        ReflectorFactoryInterface|null $reflectorFactory,
        array|null $namespaces,
        array|null $notNamespaces,
        array|null $dirs,
        int $flags = 0,
        Closure|null $pathCallback = null,
    ) {
        $this->reflectorFactory = $reflectorFactory ?? new NativeReflectorFactory();
        $this->dirs = $dirs !== null ? array_map(PathNormalizer::class . '::resolvePath', $dirs) : $dirs;

        if ($namespaces !== null) {
            $namespaces = array_unique($namespaces);

            $this->namespaces = array_unique(array_map(static function ($ns) {
                return explode('\\', $ns, 2)[0];
            }, $namespaces));
        }

        if ($notNamespaces !== null) {
            $notNamespaces = array_unique($notNamespaces);
        }

        // With autoloading, a class outside the requested namespaces is skipped before it is loaded:
        // a class which needs it will autoload it. Without, all the files are still included,
        // as a class could need one which has been included before its own.
        parent::__construct($flags, $notNamespaces, $pathCallback, $flags & self::USE_AUTOLOADING ? $namespaces : null);
    }

    protected function getGenerator(): Generator
    {
        yield from $this->searchInClassMap();
        yield from $this->searchInPsrMap();
    }

    /**
     * Searches for class definitions in class map.
     */
    private function searchInClassMap(): Generator
    {
        /** @var class-string $class */
        foreach ($this->classLoader->getClassMap() as $class => $file) {
            if (! $this->validNamespace($class) || ! $this->inIncludedNamespace($class)) {
                continue;
            }

            $file = PathNormalizer::resolvePath($file);
            if (! $this->validDir($file)) {
                continue;
            }

            if ($this->pathCallback && ! ($this->pathCallback)(PathNormalizer::normalize($file))) {
                continue;
            }

            ErrorHandler::register();
            try {
                $reflectionClass = $this->reflectorFactory->reflect($class);
            } catch (Throwable) { /** @phpstan-ignore-line */
                continue;
            } finally {
                ErrorHandler::unregister();
            }

            yield $class => $reflectionClass;
        }
    }

    /**
     * Iterates over psr-* maps and yield found classes.
     *
     * NOTE: If the class loader has been generated with ClassMapAuthoritative flag,
     * this method will not yield any element.
     */
    private function searchInPsrMap(): Generator
    {
        if ($this->classLoader->isClassMapAuthoritative()) {
            // In this case, no psr-* map will be checked when autoloading classes.
            return;
        }

        foreach ($this->traversePrefixes($this->classLoader->getPrefixesPsr4()) as $ns => $dir) {
            $itr = new Psr4Iterator($ns, $dir, $this->reflectorFactory, $this->flags, $this->classLoader->getClassMap(), $this->excludeNamespaces, $this->pathCallback, $this->includeNamespaces);
            if (isset($this->fileFinder)) {
                $itr->setFileFinder($this->fileFinder);
            }

            yield from $itr;
        }

        foreach ($this->traversePrefixes($this->classLoader->getPrefixes()) as $ns => $dir) {
            $itr = new Psr0Iterator($ns, $dir, $this->reflectorFactory, $this->flags, $this->classLoader->getClassMap(), $this->excludeNamespaces, $this->pathCallback, $this->includeNamespaces);
            if (isset($this->fileFinder)) {
                $itr->setFileFinder($this->fileFinder);
            }

            yield from $itr;
        }

        $fallbackDirs = array_map(PathNormalizer::resolvePath(...), [...$this->classLoader->getFallbackDirsPsr4(), ...$this->classLoader->getFallbackDirs()]);
        foreach ($fallbackDirs as $dir) {
            $itr = new Psr4Iterator('', $dir, $this->reflectorFactory, $this->flags, $this->classLoader->getClassMap(), $this->excludeNamespaces, $this->pathCallback, $this->includeNamespaces);
            if (isset($this->fileFinder)) {
                $itr->setFileFinder($this->fileFinder);
            }

            yield from $itr;
        }
    }

    /** @param array<string, string[]|string> $prefixes */
    private function traversePrefixes(array $prefixes): Generator
    {
        foreach ($prefixes as $ns => $dirs) {
            if (! $this->validNamespace($ns) || ! $this->intersectsIncludedNamespaces($ns)) {
                continue;
            }

            $dirs = (array) $dirs;
            foreach ($dirs as $dir) {
                $dir = PathNormalizer::resolvePath($dir);
                if (! $this->validDir($dir)) {
                    continue;
                }

                yield $ns => $dir;
            }
        }
    }

    protected function validNamespace(string $class): bool
    {
        if (! parent::validNamespace($class)) {
            return false;
        }

        if ($this->namespaces === null) {
            return true;
        }

        foreach ($this->namespaces as $namespace) {
            if (str_starts_with($class, $namespace)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks whether a psr-0/4 prefix could hold a class of the requested namespaces:
     * the prefix is inside one of them, or one of them is inside the prefix.
     */
    private function intersectsIncludedNamespaces(string $prefix): bool
    {
        if ($this->includeNamespaces === null) {
            return true;
        }

        return array_any($this->includeNamespaces, static function (string $namespace) use ($prefix): bool {
            if ($namespace === '') {
                return true;
            }

            $namespace .= '\\';

            return strncasecmp($prefix, $namespace, min(strlen($prefix), strlen($namespace))) === 0;
        });
    }

    private function validDir(string $path): bool
    {
        if ($this->dirs === null) {
            return true;
        }

        foreach ($this->dirs as $dir) {
            // Check for intersection of required path and evaluated dir
            if (str_contains($path, $dir) || str_contains($dir, $path)) {
                return true;
            }
        }

        return false;
    }
}
