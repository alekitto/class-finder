<?php

declare(strict_types=1);

namespace Kcs\ClassFinder\Iterator;

use Closure;
use Generator;
use Iterator;
use ReflectionClass;

use function array_all;
use function array_any;
use function assert;
use function is_string;
use function str_starts_with;
use function strlen;
use function strncasecmp;

/**
 * Abstract class iterator.
 *
 * This could be used to implement other iterators,
 * as it does some checks for you, like class existence,
 * duplicate skipping and non-instantiable filtering.
 *
 * @template TValue
 * @implements Iterator<class-string, TValue>
 */
abstract class ClassIterator implements Iterator
{
    public const int SKIP_NON_INSTANTIABLE = 0x01;
    public const int USE_AUTOLOADING = 0x02;

    private Generator|null $generator = null;

    /** @var array<string, bool> */
    private array $foundClasses = [];

    private Closure $_apply;
    private mixed $_currentElement;
    private mixed $_current = null;

    /**
     * The included namespaces are not applied by this class: an iterator checks them with inIncludedNamespace().
     *
     * @param string[]|null $excludeNamespaces
     * @param string[]|null $includeNamespaces
     */
    public function __construct(
        protected readonly int $flags = 0,
        protected readonly array|null $excludeNamespaces = null,
        protected Closure|null $pathCallback = null,
        protected readonly array|null $includeNamespaces = null,
    ) {
        $this->apply(null);
    }

    public function current(): mixed
    {
        if (! $this->valid()) {
            return null; // @phpstan-ignore-line
        }

        if ($this->_current === null) {
            $this->_current = ($this->_apply)($this->_currentElement);
        }

        return $this->_current;
    }

    public function next(): void
    {
        $generator = $this->generator();
        $valid = false;

        while (! $valid && $generator->valid()) {
            $generator->next();

            $this->_current = null;
            $this->_currentElement = $generator->current();
            $valid = $this->filter();
        }
    }

    public function key(): int|string
    {
        return $this->generator()->key();
    }

    public function valid(): bool
    {
        return $this->generator()->valid();
    }

    public function rewind(): void
    {
        $this->foundClasses = [];
        $this->generator = null;

        $this->_currentElement = $this->generator()->current();
    }

    /**
     * Registers a callable to apply to each element of the iterator.
     *
     * @return $this
     */
    public function apply(callable|null $func = null): self
    {
        if ($func === null) {
            $func = static function ($val) {
                return $val;
            };
        }

        $this->_current = null;
        $this->_apply = $func(...);

        return $this;
    }

    /**
     * Returns a generator to iterate classes over.
     * Yielded elements must have the class name as key
     * and the reflector as its value.
     */
    abstract protected function getGenerator(): Generator;

    /**
     * Checks whether the given class is instantiable.
     */
    protected function isInstantiable(mixed $reflector): bool
    {
        return $reflector instanceof ReflectionClass && $reflector->isInstantiable();
    }

    protected function validNamespace(string $class): bool
    {
        if ($this->excludeNamespaces === null) {
            return true;
        }

        return array_all($this->excludeNamespaces, static fn (string $namespace) => ! str_starts_with($class, $namespace));
    }

    /**
     * Checks whether the given class is in one of the included namespaces, if any is set.
     * An iterator can call this before it loads a class: one outside of them is never wanted.
     */
    protected function inIncludedNamespace(string $class): bool
    {
        if ($this->includeNamespaces === null) {
            return true;
        }

        // Case is ignored: the name could be taken from a path which differs from the class name in case.
        return array_any(
            $this->includeNamespaces,
            static fn (string $namespace) => $namespace === '' || strncasecmp($class, $namespace . '\\', strlen($namespace) + 1) === 0,
        );
    }

    /**
     * Do some basic validity checks on the given class.
     * Returns FALSE if the class is not valid or already
     * returned by this iterator, TRUE otherwise.
     */
    private function filter(): bool
    {
        if ($this->_currentElement === null) {
            // End of the generator.
            return false;
        }

        $className = $this->generator()->key();
        assert(is_string($className));
        if (isset($this->foundClasses[$className])) {
            return false;
        }

        $this->foundClasses[$className] = true;
        if (! $this->validNamespace($className)) {
            return false;
        }

        return ! ($this->flags & self::SKIP_NON_INSTANTIABLE) || $this->isInstantiable($this->_currentElement);
    }

    private function generator(): Generator
    {
        if ($this->generator === null) {
            $this->generator = $this->getGenerator();
            $this->_currentElement = $this->generator->current();
            if (! $this->filter()) {
                $this->next();
            }
        }

        assert($this->generator !== null);

        return $this->generator;
    }
}
