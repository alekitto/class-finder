# ComposerFinder

`ComposerFinder` reads the class-map of the composer `ClassLoader`, then the files under its psr-4 and psr-0 prefixes and its fallback directories.
Each entry and each file gives a candidate class name: the finder asks the autoloader for it, and yields it if it exists.

## Namespaces

With `inNamespace()`, a candidate whose name is outside the requested namespaces is skipped before its file is loaded, and a prefix which cannot hold a requested class is not walked.

A class is yielded only if both the name it has been found under and the name it is declared with are in a requested namespace.

## Path filter

The callback passed to `pathFilter()` receives the path of a file before the file is loaded. If it returns `false`, the class is not loaded and not yielded.

- The path has `/` as separator, and symlinks are not resolved.
- With `inNamespace()`, only the files of the candidates in the requested namespaces are passed.
- The files excluded by `notInNamespace()` or `skipBogonFiles()` and, with autoloading, the files listed in the `autoload.files` of composer are not passed.
- The callback could be called more than once with the same path.

## Aliases

An alias is yielded only if its own name and the class it leads to are both in a requested namespace. If `Old\Post` is an alias of `Api\Post`:

- `inNamespace('Api')` yields `Api\Post` only. If the class can be found under its alias only, nothing is yielded.
- `inNamespace('Old')` yields nothing.
- `inNamespace(['Api', 'Old'])` yields both names, each with the reflector of `Api\Post`.

## Dependencies

With `inNamespace()`, the finder does not load the classes outside the requested namespaces: the parent, the interfaces and the traits of a class have to be autoloadable by name, from a psr-0/4 file of their own or from the class-map.
A class whose parent or interface cannot be loaded is skipped.

!> On PHP 8.4, a trait which cannot be loaded raises a fatal error (`Trait "..." not found`) which cannot be caught. On PHP 8.5 and later the class is skipped. Declare the trait in a file of its own, or reject the file of the class with `pathFilter()`.

## Without autoloading

With `useAutoloading(false)` the finder includes the files found under the prefixes itself, and `inNamespace()` filters the classes only once they are loaded:

- the other files under the prefixes of the same root namespace are included, and are passed to `pathFilter()`.
- an alias outside the requested namespaces is yielded if its class is in a requested namespace.
- a parent, an interface or a trait declared in the file of another class is found only if that file has been included before.
