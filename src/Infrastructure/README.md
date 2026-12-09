# Infrastructure

Everything that touches the outside world: configuration, wiring, HTTP and CLI entry points, the filesystem, image processing, storage services and logging. It implements the Domain ports and calls the Application use cases.

## Entry points

| Script | Flow |
|---|---|
| `public/index.php` | → `routes.php` → `Container::httpKernel()` → `HttpKernel` → controller |
| `bin/resize` | → `Container::resizeCommand()` → `ResizeCommand::run()` |

Both read `getenv()` once and pass it to `AppConfig::fromEnvironment()`; no class reads the environment itself.

## Public API

| Area | Class | Role |
|---|---|---|
| root | `Container` | builds every service from `AppConfig`; controllers create only the per-request `MultipartRequest` |
| | `LazyStorageRegistry` | `StorageRegistry` adapter; builds a storage only when it is asked for, so a missing S3 or Dropbox setting fails only the uploads that use it |
| `Config/` | `AppConfig`, `AwsConfig` | all settings, read once at startup (`APP_HOST`, `APP_PORT`, `INPUT_DIR`, `AWS_*`, `DROPBOX_ACCESS_TOKEN`, `DROPBOX_DIRECTORY`) |
| `Controllers/` | `HealthController` | `GET /health` |
| | `ImageController` | `POST /upload` → `ResizeAndStoreImage` |
| | `ImagesController` | `GET /images`, `POST /images` → `InputImages` |
| | `FileController` | `GET /files/{name}`: serves images stored with the local service |
| `Cli/` | `ResizeCommand` | `bin/resize -f <file in the input directory> -w <max_width> -h <max_height> [-s <service>] [-o <output_filename>]`; exit codes `0` (stored), `1` (invalid options) and `2` (processing or storage failure) |
| `Http/` | `HttpKernel` | PSR-7 dispatcher: method whitelist (`GET`, `POST`, `HEAD`), `HEAD` body stripping, 5 routes and the central `ValidationFailed` / `Throwable` boundary |
| | `MultipartRequest` | reads a multipart form: fields, the file as a `SourceFile`, unreadable requests |
| | `JsonResponses` | JSON responses in the shapes `openapi.yaml` defines (validation, malformed request, not found, method not allowed, server error) |
| `Adapters/Filesystem/` | `InputDirectory` | `ImageLibrary` adapter; accepts only plain image names (`NameRule::isInputImage()`) inside the input directory and removes the temporary file in `addWithinLimit()` |
| `Adapters/Image/` | `LocalImageInspector` | `ImageInspector` adapter: size, MIME type and dimensions from content (after EXIF orientation for JPEG) |
| | `InterventionImageProcessor` | `ImageProcessor` adapter (Intervention Image, GD driver); writes results to random temporary files, `reencode()` drops embedded metadata |
| `Adapters/Storage/` | `AbstractStorageService` | `StorageServiceInterface` base: stores under the first free `_v<n>` name |
| | `LocalStorageService`, `S3StorageService`, `DropboxStorageService` | the three storages of `StorageType` |
| `Adapters/Logging/` | `ErrorLogLogger` | PSR-3 logger writing to PHP's error log (`docker compose logs web`) |
| `Helpers/` | `ExclusiveCopy` | copies a file to a name only if it is free, never exposing a partial file; partial files left by a killed process are invisible to the API and removed on container start (`docker/remove-partials.sh`) |

The HTTP contract (paths, fields, limits, error codes) is `openapi.yaml`.

## Dependencies

- May depend on Domain, Application and vendor packages. Its layout and boundaries are the rules in `tests/Architecture/LayerDependencyTest.php` (phpat, run by PHPStan).
- Classes here use the AWS SDK, the Dropbox client, Intervention Image, `Psr17Factory` (nyholm/psr7) and PSR-3; `ServerRequestCreator` (nyholm/psr7-server) is used only in `routes.php`.
- Adapters implementing a Domain port live under `Adapters/`, except `LazyStorageRegistry`, which sits at the root next to `Container`; controllers and commands live in their own directories.
- `MultipartRequest` uses Application value types to build `SourceFile` and `ValidationError` with `ErrorCode` and `Field`.
- Scripts without a class (`routes.php`, `bin/resize`) and calls to I/O functions are outside the phpat rules and stay with code review.

## How to test

| Suite | Location | Command |
|---|---|---|
| Unit | `tests/Unit/Infrastructure` (`Config`) | `docker compose exec web composer test:unit` |
| Functional | `tests/Functional/Infrastructure` mirrors this module: `Adapters/` (filesystem, image, storage with mocked S3 and Dropbox clients), `Helpers/` (`ExclusiveCopy`), `ContainerTest`; `tests/Functional/RoutesTest.php` (`HttpKernel` and `routes.php` smoke test) | `docker compose exec web composer test:functional` |
| Integration | `tests/Integration`: parallel uploads, the image limit under a race (`InputDirectory`), the largest images in their own processes, `ResizeCommand`, `bin/resize` with invalid options, `RemovePartialsScriptTest` | `docker compose exec web composer test:integration` |
| Contract | `tests/Contract`: responses of `/health`, `/upload`, `/images`, `/files` against `openapi.yaml` | `docker compose exec web composer test:contract` |

- Helpers: `tests/Support`, shared by the suites (`TestFiles`, `Wiring`, and `AsUnprivilegedUser`, which runs an action as www-data when the tests run as root).
- S3 and Dropbox have no integration tests, since they need real accounts.
- Before a PR: `docker compose exec web composer check`.
