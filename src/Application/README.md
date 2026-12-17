# Application

The use cases shared by HTTP and the CLI and the one validation of their input. It works on plain values and Domain ports; reading requests, image files and the environment is left to Infrastructure.

## Map

Each class says in its docblock what it is and which rules it holds; this is where to find it. Limits and error codes are those of `openapi.yaml`.

| Directory | Class | In one sentence |
|---|---|---|
| `Services/` | `ResizeAndStoreImage` | the resize use case: validate, crop, store |
| | `InputImages` | lists the input directory and adds an image to it |
| | `FindStoredFile` | a stored image of the local service by its name; holds the rule for served names |
| | `StoredImage` | the result of a resize |
| `Validation/` | `ResizeRequestValidator` | the one validation of a resize; holds the frame limits |
| | `ImageFileRules` | the rules every source image follows; holds the file limits |
| | `FileNames` | the name rules for client-chosen, input and generated names |
| | `ResizeInput` | raw input of a resize as an entry point received it |
| | `ResizeRequest` | a resize input that passed the validation |
| | `SourceFile` | the image to process and the field its errors belong to |
| | `CheckedImage` | a source image that passed `ImageFileRules` |
| | `ValidationError`, `ValidationFailed` | one error, and all errors of a request as an exception |
| | `Field`, `ErrorCode` | the fields and error codes of the contract |

## Dependencies

- Uses Domain: the ports `ImageInspector`, `ImageLibrary`, `ImageProcessor`, `StorageRegistry`, `StoredFileReader`, the value objects and the enums.
- Holds the use cases: it validates and processes, and reaches files, network and environment only through Domain ports. The rules are in `tests/Architecture/LayerDependencyTest.php` (phpat, run by PHPStan).
- Uses `symfony/validator` for the rules of single fields (client-chosen names, the frame sides); never its file or image constraints.
- Calls to I/O functions are outside the rules' reach and stay with code review.
- Used by: Infrastructure (controllers, `ResizeCommand`, `Kernel`, `JsonErrorListener`, `InputDirectory`, and `MultipartRequest`, which builds `SourceFile` and `ValidationError`).

## How to test

- Unit tests; where a class needs a port, the test passes an anonymous class or a fake from `tests/Support` (`FakeImageInspector`, `InMemoryImageLibrary`, `RecordingStoredFileReader`): `tests/Unit/Application/Services` (`InputImagesTest`, `ResizeAndStoreImageTest`, `FindStoredFileTest`) and `tests/Unit/Application/Validation` (`FileNamesTest`, `ResizeRequestValidatorTest`, which also covers `ImageFileRules`).
- `docker compose exec web composer test:unit` runs them; the dependency rules are checked by `docker compose exec web composer phpstan`.
- Before a PR: `docker compose exec web composer check`.
