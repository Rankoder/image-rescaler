# Infrastructure

Everything that touches the outside world: configuration, DI wiring, HTTP and CLI entry points, the filesystem, image processing, storage services and logging. It implements the Domain ports and calls the Application use cases.

## Entry points

| Script | Flow |
|---|---|
| `public/index.php` | `Kernel` → routing (`config/routes.yaml` loads the attributes of the controllers) → controller; a kernel that does not boot is answered with `JsonErrorListener::serverError()` |
| `bin/console` | `Kernel` → Symfony console → one of the commands in `Cli/` |

Configuration reaches the classes only through the DI container (`config/services.yaml`, with the `RuntimeEnvironment` processors); no class reads `.env` or `getenv()`.

## Map

Each class says in its docblock what it is; this is where to find it. The HTTP contract is `openapi.yaml`, the CLI is described in the main `README.md`.

| Directory | Class | In one sentence |
|---|---|---|
| root | `Kernel` | the Symfony kernel of both entry points |
| `Config/` | `RuntimeEnvironment` | the env var processors: `*_FILE` secrets, directories, defaults |
| `Controllers/` | `HealthController` | `GET /health` |
| | `ImageController` | `POST /upload` → `ResizeAndStoreImage` |
| | `ImagesController` | `GET /images`, `POST /images` → `InputImages` |
| | `FileController` | `GET /files/{name}` → `FindStoredFile` |
| `Cli/` | `ResizeCommand` | `app:image:resize` → `ResizeAndStoreImage` |
| | `RemovePartialsCommand` | `app:storage:remove-partials` → `StorageCleanup` |
| | `CleanStorageCommand` | `app:storage:clean` → `StorageCleanup`, not in `prod` |
| | `FailureReport` | how every command fails: one line on stderr, details in the log, exit code `2` |
| `Http/` | `JsonErrorListener` | the one error boundary: which failure gets which status |
| | `MultipartRequest` | reads a multipart form: fields, the file, unreadable requests |
| | `MultipartRequestResolver` | hands a controller its readable `MultipartRequest` |
| | `Json` | the JSON response of every endpoint |
| `Adapters/Filesystem/` | `InputDirectory` | `ImageLibrary` on the local input directory |
| | `LocalStoredFileReader` | `StoredFileReader` on the local storage directory |
| | `LocalStorageCleanup` | `StorageCleanup` of the local directories |
| `Adapters/Image/` | `LocalImageInspector` | `ImageInspector` on finfo, EXIF and GD |
| | `InterventionImageProcessor` | `ImageProcessor` on Intervention Image |
| `Adapters/Storage/` | `VersionedImageStorage` | the base of every storage: the `_v<n>` versioning of stored names |
| | `LocalImageStorage`, `S3ImageStorage`, `DropboxImageStorage` | the three storages of `StorageType` |
| | `LazyStorageRegistry` | `StorageRegistry` that builds a storage only when asked |
| `Helpers/` | `ExclusiveCopy` | copies a file to a free name without ever showing a partial file |
| | `LocalDisk` | directory and file chores of the adapters that write to the disk |

Logging is Monolog; which channel goes where is in `config/packages/monolog.yaml`.

### Adding a storage

1. A case in `StorageType` (Domain).
2. An adapter in `Adapters/Storage/` extending `VersionedImageStorage`: `createIfAbsent()` and `publicUrlFor()`, as its docblock says.
3. Its service and its entry in the `LazyStorageRegistry` locator in `config/services.yaml`; settings through `RuntimeEnvironment`.
4. The `service` value in `openapi.yaml`, `README.md` (API and CLI) and the `--service` help of `ResizeCommand`; its variables in `.env-example` and `README.md`.

## Dependencies

- May depend on Domain, Application and vendor packages. Its layout and boundaries are the rules in `tests/Architecture/LayerDependencyTest.php` (phpat, run by PHPStan).
- Classes here use Symfony (`framework-bundle`, `monolog-bundle`, `yaml`, `dependency-injection`, `http-foundation`, `http-kernel`, `routing`, `event-dispatcher`, `console`, `http-client` for the Dropbox API), the AWS SDK, Intervention Image and PSR-3/PSR-11. PSR-7 is test-only (`nyholm/psr7` and `psr/http-message`, for the OpenAPI validator).
- Adapters implementing a Domain port live under `Adapters/` (`L4`); controllers and commands live in their own directories.
- `MultipartRequest` uses Application value types to build `SourceFile` and `ValidationError` with `ErrorCode` and `Field`.
- Scripts without a class (`public/index.php`, `bin/console`) and calls to I/O functions are outside the phpat rules and stay with code review.

## How to test

| Suite | Location | Command |
|---|---|---|
| Functional | `tests/Functional/Infrastructure` mirrors this module: `Adapters/` (filesystem, image, storage with a mocked S3 client and a mocked HTTP client for Dropbox), `Helpers/` (`ExclusiveCopy`), `ContainerTest`; `tests/Functional/RoutesTest.php` (the routes through `Kernel` and `public/index.php`) | `docker compose exec web composer test:functional` |
| Integration | `tests/Integration`: parallel uploads, the image limit under a race (`InputDirectory`), the largest images in their own processes, the three commands through the kernel and `bin/console` as a process | `docker compose exec web composer test:integration` |
| Contract | `tests/Contract`: responses of `/health`, `/upload`, `/images`, `/files` against `openapi.yaml` | `docker compose exec web composer test:contract` |

- Helpers: `tests/Support`, shared by the suites: `AppTestCase`, the base that gives each test a directory of its own with the storage and the input directory pointed into it, runs commands through the kernel or as processes; `HttpTestHelpers` for requests, answers and the check against `openapi.yaml`; `TestFiles` for test files and image bytes; `SharedData` for rows used by more than one class; `child.php` for operations in a process of their own; and the fakes of the Application ports.
- S3 and Dropbox have no integration tests, since they need real accounts.
- Before a PR: `docker compose exec web composer check`.
