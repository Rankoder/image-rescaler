# Application

The use cases shared by HTTP and the CLI and the one validation of their input. It works on plain values and Domain ports; reading requests, image files and the environment is left to Infrastructure.

## Public API

### Services (`Services/`)

| Class | Role | Entry |
|---|---|---|
| `ResizeAndStoreImage` | the resize use case: validate, crop, store | `handle(ResizeInput): StoredImage`, throws `ValidationFailed` |
| `InputImages` | lists the input directory and adds an image to it under the upload rules | `list()`, `add(?SourceFile, ?string $name)`, throws `ValidationFailed` |
| `FindStoredFile` | a stored image by its name. A name passes only if it is 1–200 characters of letters, digits, `-` and `_`, followed by the canonical extension of its format: `.jpg`, `.png` or `.webp` (not `.jpeg`). Any other name is refused before the reader is asked | `handle(string $name): ?StoredFileInfo` |
| `StoredImage` | result of a resize | `storedName`, `url` |

### Validation (`Validation/`)

| Class | Role |
|---|---|
| `ResizeInput` | raw input as an entry point received it; `null` means the field was not given |
| `SourceFile` | the image to process: `at()` a readable path, or `rejected()` with an `ErrorCode` |
| `ResizeRequestValidator` | `validate(ResizeInput): ResizeRequest`; reports all invalid fields at once; an input image name goes to `ImageLibrary::path()`, which decides whether it is one |
| `ResizeRequest` | validated input: source path and name, `ImageFormat`, frame size, `StorageType`, output name |
| `ImageFileRules` | rules every source image follows: type from content matching the extension, size, dimensions, frame, and last that the image decodes (`unsupported_type` when not, e.g. an animated WebP or a truncated JPEG) |
| `FileNames` | file names: a client-chosen name without extension (`check()`), a plain input image name (`isInputImage()`: letters, digits, `-`, `_` and spaces, not starting with a space or a dot, and an image extension in any case), the stored name of a resized image (`outputFilenameFor(ResizeRequest)`); `safeVersionOf()` for names the client controls only loosely: per character, Polish letters to ASCII, any other character outside letters, digits, `-` and `_` to one `_` |
| `ValidationError` | one error: `Field` (or `null` for the whole request), `ErrorCode`, message |
| `ValidationFailed` | exception carrying the list of `ValidationError` |
| `Field`, `ErrorCode` | enums whose values are the field names and error codes of the HTTP contract |

The limits these classes check and the error codes they return are part of the HTTP contract in `openapi.yaml`.

## Dependencies

- Uses Domain: the ports `ImageInspector`, `ImageLibrary`, `ImageProcessor`, `StorageRegistry`, `StoredFileReader`, the value objects and the enums.
- Holds the use cases: it validates and processes, and reaches files, network and environment only through Domain ports. The rules are in `tests/Architecture/LayerDependencyTest.php` (phpat, run by PHPStan).
- Uses `symfony/validator` for the rules of single fields (`FileNames::check()`, the frame sides), each constraint carrying its `ErrorCode` as the payload; never its file or image constraints.
- Calls to I/O functions are outside the rules' reach and stay with code review.
- Used by: Infrastructure (controllers, `ResizeCommand`, `Kernel`, `JsonErrorListener`, `InputDirectory`, and `MultipartRequest`, which builds `SourceFile` and `ValidationError`).

## How to test

- Unit tests; where a class needs a port, the test passes an anonymous class or a fake from `tests/Support` (`FakeImageInspector`, `InMemoryImageLibrary`, `RecordingStoredFileReader`): `tests/Unit/Application/Services` (`InputImagesTest`, `ResizeAndStoreImageTest`, `FindStoredFileTest`) and `tests/Unit/Application/Validation` (`FileNamesTest`, `ResizeRequestValidatorTest`, which also covers `ImageFileRules`).
- `docker compose exec web composer test:unit` runs them; the dependency rules are checked by `docker compose exec web composer phpstan`.
- Before a PR: `docker compose exec web composer check`.
