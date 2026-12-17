# Domain

The core vocabulary of the application: enums, value objects and the interfaces (ports) that Application calls and Infrastructure implements. No logic that touches files, network or environment.

## Map

Each class says in its docblock what it is; this is where to find it.

| Directory | Class | In one sentence |
|---|---|---|
| `Enums/` | `StorageType` | the storages an image can go to |
| | `ImageFormat` | the accepted formats and their extensions |
| | `ImageAddOutcome` | what adding an image to the input directory did |
| `ValueObjects/` | `ImageInfo` | type and dimensions read from an image's content |
| | `StoredFileInfo` | a stored image: its real path and format |
| | `CleanupResult` | what a clean-up of the local directories did |
| `Interfaces/` | `ImageInspector` | reads a source image for the validation |
| | `ImageProcessor` | crops or re-encodes an image into a temporary file |
| | `ImageLibrary` | the input directory |
| | `ImageStorage` | a storage: stores a file under a free versioned name and gives its URL |
| | `StorageRegistry` | the `ImageStorage` of each `StorageType` |
| | `StoredFileReader` | the images stored with the local service, by name |
| | `StorageCleanup` | housekeeping of the local storage and input directories |

The adapters that implement the interfaces are in `src/Infrastructure/README.md`.

## Dependencies

- Holds the application's vocabulary and depends on nothing but itself and PHP. The rule is in `tests/Architecture/LayerDependencyTest.php` (phpat, run by PHPStan).
- Used by: Application (the ports, value objects and enums) and Infrastructure (the adapters).

## How to test

- Domain has no test directory of its own; its enums and value objects are exercised through the tests of Application (`tests/Unit/Application`) and Infrastructure (`tests/Functional/Infrastructure`).
- The dependency rule is checked by `docker compose exec web composer phpstan`, not by PHPUnit.
- Before a PR: `docker compose exec web composer check` (CS, PHPStan with the architecture rules, all tests).
