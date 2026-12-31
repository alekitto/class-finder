# Finder

A finder finds classes, interfaces and traits based on different criteria (namespace, location, attributes, annotations, etc.) via an intuitive fluent interface.

?> `Finder` interface is inspired by Symfony finder component.

## Available finders

The following finders are available in this library:

- `ComposerFinder` - detects a composer `ClassLoader` and uses its class-map and psr-0/4 autoloader rules to filter and find all the installed classes.
- `Psr0Finder` - finds classes into a psr-0 folder.
- `Psr4Finder` - finds classes into a psr-4 folder.
- `RecursiveFinder` - recursive search PHP files into a folder. Note: this finder includes the files with `require_once` and uses `get_declared_classes/interfaces/traits` to enumerate the symbols.
- `PhpDocumentorFinder` - analyzes a directory with `phpdocumentor/reflection` package (version 4, 5 or 6) to extract the symbols declared in the PHP files.
- `PhpParserFinder` - analyzes a directory with `nikic/php-parser` package (version 4) to parse PHP files and find the declared symbols.
- `ClassMapFinder` - uses a classmap array and finds classes contained into the map.

All the finders implement the `Kcs\ClassFinder\Finder\FinderInterface` interface.

### Finders are iterable

All the finders are iterable which yields key/value tuple:

- The key *always* contains the fully-qualified class name as string
- The value is a reflector object. This can vary upon the used finder. In particular:
  - `ComposerFinder`, `Psr0Finder`, `Psr4Finder` and `RecursiveFinder` yield PHP's `Reflector` objects (`ReflectionClass`)
  - `PhpDocumentorFinder` yield instances of `phpDocumentor\Reflection\Php\Class_`, `phpDocumentor\Reflection\Php\Interface_`, `phpDocumentor\Reflection\Php\Trait_` and `phpDocumentor\Reflection\Php\Enum_`
  - `PhpParserFinder` yield instances of `PhpParser\Node\Stmt\ClassLike`

Additionally `ComposerFinder` and `Psr*Finder` expose a `setReflectorFactory` method which can be used to customize the reflector object creation.  
The only available implementation of the reflector factory (`NativeReflectorFactory`) *always* return a `ReflectionClass` object.

## Finder criteria

Criteria can be added to the finder using the following methods:

- `implementationOf(array|string $interfaces)` - Only the classes that implements all the given interfaces will be yielded. You can pass a single interface as string.
- `subclassOf(string $superClass)` - Only the classes that are subclasses of the given class will be yielded.
- `annontatedBy(string $annotationClass)` - Finds all the classes that have the given annotation in the class docblock.
- `withAttribute(string $attributeClass)` - Finds all the classes that have the given attribute applied on the class (PHP >= 8.0) only.
- `in(array $dirs)` - Searches only in given directories.
- `inNamespace(array $namespaces)` -  Searches only in given namespaces.
- `notInNamespace(array $namespaces)` -  Searches only *outside* the given namespaces.
- `path(string $pattern)` - Adds a filter based on file pathname. If starts with '/' will be interpreted as a regex.
- `notPath(string $pattern)` - Adds a negative filter based on file pathname. If starts with '/' will be interpreted as a regex.
- `filter(callable $callback)` - Adds a custom filter callback.
- `pathFilter(callable $callback)` - Adds a custom file pathname filter callback.
- `skipNonInstantiable(bool $skip = true)` - Whether to skip or not abstract classes, traits and interfaces.
- `skipBogonFiles(bool $skip = true)` - Prevents the inclusion of files known to cause bugs and possible fatal errors.

## ComposerFinder

`ComposerFinder` takes its candidates from the composer `ClassLoader`: the entries of the class-map first, then the files under the psr-4 prefixes, the psr-0 prefixes and the fallback directories. If composer created an authoritative classmap, only the class-map is read.

The name of a candidate is the key of its class-map entry, or is built from the prefix and the path of its file. A candidate is yielded if a class, an interface or a trait exists under that name once its file has been loaded: the key is the name of the candidate, the value is its reflector.

By default, the finder asks the autoloader for the classes found under the prefixes. With `useAutoloading(false)` it includes their files itself, see [without autoloading](./finder.md?id=without-autoloading).

### Namespaces

With autoloading, `inNamespace()` is checked on the name of a candidate before anything is done with its file:

- a psr-0/4 prefix which cannot hold a class of the requested namespaces is not walked.
- a candidate whose name is outside the requested namespaces is skipped: its file is not passed to `pathFilter()` and is not loaded by the finder. The case of the name is ignored in this check, as the name could be built from a path.

Once a candidate has been loaded, it is yielded only if the class it reflects is in the requested namespaces too. The case is not ignored in this check: write the namespaces as they are declared.
So a result is yielded only when both the name the class has been found under (the key) and the name the class is declared with are in a requested namespace, or in a sub-namespace of one.

The classes outside the requested namespaces are not loaded by the finder, but PHP still autoloads the ones a requested class needs.

### Path filter

The callback passed to `pathFilter()` is called before a file is loaded. If it returns `false`, the finder does not load the file and does not yield its class.

- The path has `/` as separator and begins with the directory registered in the composer loader, with `.` and `..` removed. Symlinks are not resolved: the path could differ from `ReflectionClass::getFileName()`.
- The files of the class-map are passed first, then the files found under the prefixes. A file listed in the class-map is not passed again when a prefix leads to it.
- Under a prefix, only the `.php` files whose path gives a valid class name are passed. A file has not been read when the callback is called: one which declares no class, or a class under another name, is passed as well.
- With autoloading and `inNamespace()`, only the files of the candidates which are in the requested namespaces are passed.
- The files of the namespaces excluded by `notInNamespace()`, the files rejected by `skipBogonFiles()` and, with autoloading, the files listed in the `autoload.files` of composer are not passed, and their classes are not found.
- `in()` restricts the files which are passed only roughly: the class-map entries outside the given directories are not passed, but a prefix whose directory contains one of the given directories, or is inside one of them, is walked entirely, and the fallback directories are always walked. The classes found are filtered afterwards.
- The callback could be called more than once with the same path: when a file of the class-map declares more than one class, when two prefixes lead to the same directory, and each time the finder is iterated.

### Aliases

A class alias is a candidate like any other name. In the examples below `Old/Post.php` declares `Old\Post` as an alias of the class `Api\Post`, with autoloading:

- `inNamespace('Api')` yields `Api\Post` once, under its own name. The alias is outside the requested namespace: it is not yielded and its file is not loaded.
- `inNamespace('Api')` yields nothing if `Api\Post` can be found under its alias only (the class is declared in a file listed in `autoload.files`, for example), even if the class is already loaded.
- `inNamespace('Old')` yields nothing: the class the alias leads to is outside the requested namespace.
- `inNamespace(['Api', 'Old'])` yields two results, `Api\Post` and `Old\Post`, both with the reflector of `Api\Post`. `ReflectionClass::getName()` returns the name the class is declared with.
- `notInNamespace('Api')` checks the name of the candidate only: `Old\Post` is still yielded, with the reflector of `Api\Post`.

?> An authoritative classmap does not list a file which only calls `class_alias()`: such an alias is never found.

### Dependencies

With autoloading, a file is loaded only when the finder asks for its class, or when PHP autoloads a class which another one needs.
A class is found reliably only if the class and all it needs (its parent, its interfaces, its traits) can be autoloaded by name in a fresh process: each one is in a psr-0/4 file of its own or is listed in the class-map. What a class needs could also be already loaded, by a file listed in `autoload.files` for example.

A parent, an interface or a trait which is declared in the file of another class cannot be autoloaded by its name, unless the class-map lists it. Whether that file has been loaded before depends on the order of the prefixes and of the files, and the files outside the requested namespaces are not loaded by the finder at all.

When something a class needs cannot be loaded:

- a parent class or an interface: the class is skipped, the other classes are still yielded.
- a trait, on PHP 8.5 and later: PHP throws an `Error`, the class is skipped.
- a trait, on PHP 8.4: PHP raises a fatal error (`Trait "..." not found`) which cannot be caught, the script ends. The same happens if the trait is missing for a class which a requested class needs.

!> To avoid the fatal error, declare the trait in a file of its own under a psr-0/4 prefix, or add its file to `autoload.classmap` in `composer.json` (`composer dump-autoload -o` alone does not add it). To leave the class out, reject its file with `pathFilter()`, which is called before the file is loaded. `notPath()` is applied once the class is loaded and does not prevent the error.

### Without autoloading

With `useAutoloading(false)` the finder includes the files found under the prefixes itself, one after the other. The class-map entries are still read first: with `inNamespace()`, `notInNamespace()` or `in()` their classes are still loaded by the autoloader.
`inNamespace()` then selects the class-map entries and the prefixes which begin with the first segment of a requested namespace, and filters the classes once they are loaded. Compared to what is described above:

- the files of the other namespaces under those prefixes, and all the files of the fallback directories, are included, and are passed to `pathFilter()`.
- an alias outside the requested namespaces is yielded under its own name if its class is in a requested namespace: a class could be yielded twice, or under its alias only.
- a parent, an interface or a trait declared in the file of another class is found if that file has been included before: the result depends on the order. A class which cannot be loaded when its file is included is skipped, and is not tried again.
- the fatal error of PHP 8.4 for a missing trait is raised for every included file, also for a class outside the requested namespaces.
- the files listed in `autoload.files` are not left out: the ones under a prefix or in the class-map are passed to `pathFilter()` and their classes are found.

## Offline finders

There are two "offline" finders: `PhpDocumentorFinder` and `PhpParserFinder` which analyse the php files searching for classes/interfaces/traits/enums without including them.
These finders are slower can be useful in case you don't want to execute PHP files (untrusted sources, possibly invalid files, etc.)

Some limitations apply:

- `PhpParserFinder` uses a custom annotation reader, not fully tested, filtering by annotations could be buggy
- `PhpDocumentorFinder` will skip classes with invalid phpdoc tags
- offline finders will skip invalid files/classes if there's a syntax error
- superclass and interface implementation filtering could be incomplete: all the symbols must be known to build a full class chain.
  If a class in the chain is unknown, the finders cannot calculate interface implementations and class chain correctly.
  To correctly calculate the class chain for extensions/core subclasses, you need to install stubs file (ex: using `jetbrains/phpstorm-stubs` package).
