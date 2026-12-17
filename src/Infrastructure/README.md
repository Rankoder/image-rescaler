# Infrastructure

Everything that touches the outside world: configuration, DI wiring, HTTP and CLI entry points, the filesystem, image processing, storage services and logging. It implements the Domain ports and calls the Application use cases.

## Entry points

| Script | Flow |
|---|---|
| `public/index.php` | → `Kernel::handle()` → routing (`config/routes.yaml`, attributes on the controllers) → controller. If the kernel does not boot, the error is written to `error_log` and the client gets the `500` error envelope with `JsonErrorListener::serverError()`, without a stack trace |
| `bin/console` | → `Kernel::fromEnvironment()` → Symfony console `Application` → the command of the name: `ResizeCommand` (`app:image:resize`), `RemovePartialsCommand` (`app:storage:remove-partials`) or `CleanStorageCommand` (`app:storage:clean`, not in `prod`) |

Configuration and secrets come from `RuntimeEnvironment` via Symfony `%env(...)%` processors in `config/services.yaml`; no class reads `.env` or `getenv()` directly.

## Public API

| Area | Class | Role |
|---|---|---|
| root | `Kernel` | Symfony `MicroKernelTrait` kernel loading `config/bundles.php`, `config/packages/*.yaml` and `config/services.yaml` |
| `Config/` | `RuntimeEnvironment` | Symfony `EnvVarProcessorInterface` resolving `*_FILE` secrets, `INPUT_DIR`, `STORAGE_DIR`, `DROPBOX_DIRECTORY`, `DEFAULT_URI`/`APP_PORT` and optional AWS settings |
| `Controllers/` | `HealthController` | `GET /health` (`#[Route]`) |
| | `ImageController` | `POST /upload` → `ResizeAndStoreImage` |
| | `ImagesController` | `GET /images`, `POST /images` → `InputImages` |
| | `FileController` | `GET /files/{name}` → `FindStoredFile`: serves the stored image as a `BinaryFileResponse` with its format as `Content-Type`; no stored image is a `NotFoundHttpException` |
| `Cli/` | `ResizeCommand` | Symfony command `app:image:resize`: `-f`/`--file`, `--mw`, `--mh`, `-s`/`--service`, `-o`/`--output`; exit codes `0` (stored), `1` (invalid options) and `2` (processing or storage failure, logged to `cli.log`) |
| | `RemovePartialsCommand` | `app:storage:remove-partials`: calls `StorageCleanup::removePartials()`, silent on success; the containers run it on start |
| | `CleanStorageCommand` | `app:storage:clean` (`#[WhenNot('prod')]`): calls `StorageCleanup::clean()` and prints how many files it removed |
| | `FailureReport` | how a command fails: one `Error:` line on stderr, the details in `cli.log`, exit code `2`; the same for all three commands |
| `Http/` | `JsonErrorListener` | the one error boundary. Before routing it answers `405` to any method other than `GET`, `POST` or `HEAD` (with `Allow`), and `404` to a path with a trailing slash or a front-controller name in it (`/index.php/health`). It maps `ValidationFailed` (`422`), `BadRequestHttpException` (`400`), not-found and wrong-method-on-a-route (`404`) and any other failure (`500`, logged, not shown) to the error envelope of `openapi.yaml` |
| | `MultipartRequest` | reads a multipart form from the Symfony `Request`: fields, the file as a `SourceFile`, unreadable requests as exceptions |
| | `MultipartRequestResolver` | hands a controller argument typed `MultipartRequest` the form, once it is readable |
| | `Json` | the JSON response of every endpoint, with unescaped slashes |
| `Adapters/Filesystem/` | `InputDirectory` | `ImageLibrary` adapter: the plain images (`FileNames::isInputImage()`) directly in the input directory |
| | `LocalStorageCleanup` | `StorageCleanup` adapter: partial files, and the reset of the storage and input directories with the samples from `resources/images/`; never follows a symlink |
| | `LocalStoredFileReader` | `StoredFileReader` adapter: an image file directly in the storage directory, by its real path (a symlink pointing elsewhere is not one); a file that exists but cannot be read is an exception |
| `Adapters/Image/` | `LocalImageInspector` | `ImageInspector` adapter: size, MIME type and dimensions from content (after EXIF orientation for JPEG); `decodes()` decodes the image with GD |
| | `InterventionImageProcessor` | `ImageProcessor` adapter (Intervention Image, GD driver); writes results to random temporary files, `reencode()` drops embedded metadata |
| `Adapters/Storage/` | `VersionedImageStorage` | `ImageStorage` base: stores under the first free `_v<n>` name |
| | `LazyStorageRegistry` | `StorageRegistry` adapter backed by a Symfony `ServiceLocator`; builds a storage only when asked, so missing or invalid S3/Dropbox settings fail only that storage |
| | `LocalImageStorage`, `S3ImageStorage`, `DropboxImageStorage` | the three storages of `StorageType` |
| `Helpers/` | `ExclusiveCopy` | copies a file to a name only if it is free, never exposing a partial file; `isPartial()` recognises the partial files |
| | `LocalDisk` | creates a missing directory and removes a temporary file for the adapters that write to the disk |

Logging is provided by `symfony/monolog-bundle` configured in `config/packages/monolog.yaml`: `php://stderr` in `dev` and `prod` (without the `cli`, `console`, `event` and `deprecation` channels and, in `prod`, `request` as well), and the `cli` channel, which the CLI logs to, and Symfony's `console` channel go to `var/log/cli.log`; `null` in `test`.

The HTTP contract (paths, fields, limits, error codes) is `openapi.yaml`.

## Dependencies

- May depend on Domain, Application and vendor packages. Its layout and boundaries are the rules in `tests/Architecture/LayerDependencyTest.php` (phpat, run by PHPStan).
- Classes here use Symfony (`framework-bundle`, `monolog-bundle`, `yaml`, `dependency-injection`, `http-foundation`, `http-kernel`, `routing`, `event-dispatcher`, `console`), the AWS SDK, the Dropbox client, Intervention Image and PSR-3/PSR-11. PSR-7 is test-only (`nyholm/psr7` and `psr/http-message`, for the OpenAPI validator).
- Adapters implementing a Domain port live under `Adapters/` (`L4`); controllers and commands live in their own directories.
- `MultipartRequest` uses Application value types to build `SourceFile` and `ValidationError` with `ErrorCode` and `Field`.
- Scripts without a class (`public/index.php`, `bin/console`) and calls to I/O functions are outside the phpat rules and stay with code review.

## How to test

| Suite | Location | Command |
|---|---|---|
| Functional | `tests/Functional/Infrastructure` mirrors this module: `Adapters/` (filesystem, image, storage with mocked S3 and Dropbox clients), `Helpers/` (`ExclusiveCopy`), `ContainerTest`; `tests/Functional/RoutesTest.php` (the routes through `Kernel` and `public/index.php`) | `docker compose exec web composer test:functional` |
| Integration | `tests/Integration`: parallel uploads, the image limit under a race (`InputDirectory`), the largest images in their own processes, the three commands through the kernel and `bin/console` as a process | `docker compose exec web composer test:integration` |
| Contract | `tests/Contract`: responses of `/health`, `/upload`, `/images`, `/files` against `openapi.yaml` | `docker compose exec web composer test:contract` |

- Helpers: `tests/Support`, shared by the suites (`TestFiles`, `UndecodableImageData` with images whose header reads but whose content does not decode, `UsesTemporaryDirectories` for kernel tests that need their own storage, `HttpKernelTestCase`, the base of the HTTP tests, which gives each a storage and an input directory of its own, `StorageLayout` for the layout of those directories, and `AsUnprivilegedUser`, which runs an action as www-data when the tests run as root).
- S3 and Dropbox have no integration tests, since they need real accounts.
- Before a PR: `docker compose exec web composer check`.
