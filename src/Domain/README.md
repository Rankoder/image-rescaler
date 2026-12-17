# Domain

The core vocabulary of the application: enums, value objects and the interfaces (ports) that Application calls and Infrastructure implements. No logic that touches files, network or environment.

## Public API

### Enums (`Enums/`)

| Enum | Cases | Notes |
|---|---|---|
| `StorageType` | `Local` (`local`), `S3` (`s3`), `Dropbox` (`dropbox`) | values are the accepted `service` field |
| `ImageFormat` | `Jpeg`, `Png`, `Webp`, backed by the MIME type | `extension()`, `extensions()`, `allExtensions()`, `label()` |
| `ImageAddOutcome` | `Added`, `AlreadyExists`, `LimitReached` | result of adding an image to the input directory |

### Value objects (`ValueObjects/`)

| Class | Holds |
|---|---|
| `ImageInfo` | `mimeType`, `width`, `height` read from the file's content |
| `CleanupResult` | `removed` and `inputSkipped`: what `StorageCleanup::clean()` did |
| `StoredFileInfo` | `path` (the real path of a stored image) and `format` (`ImageFormat`) |

### Interfaces (`Interfaces/`)

| Interface | Methods |
|---|---|
| `ImageInspector` | `sizeInBytes()`, `inspect()` (null when not an image), `decodes()` (whether the whole image decodes; asked last, of an image within the limits) |
| `ImageLibrary` | `names()`, `path()` (null also for a name that is not a plain image of the directory), `addWithinLimit()` |
| `ImageProcessor` | `cover()`, `reencode()`: each writes a new temporary file |
| `StorageCleanup` | `removePartials()`, `clean()`: housekeeping of the local storage and input directories |
| `StorageRegistry` | `get(StorageType)` |
| `StoredFileReader` | `find(name)`: the `StoredFileInfo` of a stored image, null when there is none; an unreadable file throws |
| `ImageStorage` | `upload()` (removes the source file), `publicUrlFor()` |

The adapters that implement these ports are listed in `src/Infrastructure/README.md`.

## Dependencies

- Holds the application's vocabulary and depends on nothing but itself and PHP. The rule is in `tests/Architecture/LayerDependencyTest.php` (phpat, run by PHPStan).
- Used by: Application (the ports, value objects and enums) and Infrastructure (the adapters).

## How to test

- Domain has no test directory of its own; its enums and value objects are exercised through the tests of Application (`tests/Unit/Application`) and Infrastructure (`tests/Functional/Infrastructure`).
- The dependency rule is checked by `docker compose exec web composer phpstan`, not by PHPUnit.
- Before a PR: `docker compose exec web composer check` (CS, PHPStan with the architecture rules, all tests).
