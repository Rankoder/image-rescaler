# Image Rescaler

A Symfony REST API and CLI tool that crops an image to a thumbnail of exactly the requested size and stores it in the chosen storage: local filesystem, Amazon S3 or Dropbox.

## How this was built

I wrote the first version myself in two days in June 2024, as a recruitment task.

In November 2026 the whole rebuild was done by AI agents from two vendors (Claude Code and
Antigravity), running side by side. My part was to hand out tasks, refine them with the agents
before work started, and accept the results. Everything in between was agents only: a
coordinator handing out the work, a coding agent writing it, a QA reviewer and an architecture
reviewer checking it, and the coding agent merging after approval. What began as one agent
writing and one reviewing grew into this team within days. In five days they produced
33 pull requests and about 130 commits.

Afterwards I skimmed all the reviews to see what actually paid off:

- The real findings, including security ones (path traversal, secrets in logs, GPS data kept in
  uploaded images), came from trying to break the running application, not from reading the code.
- Reviews that checked the code against the contract found less and less, and some of them added
  complexity instead of removing it.
- None of the agents asked whether something was needed or could be simpler. That judgement
  stayed with me.

What I keep from it: agents are fast at doing the task; deciding what the task should be, and
when the result is too much, is still the human's job.

## Requirements

- Docker with Compose v2 (`docker compose`)
- A filesystem supporting hard links (`link()`) for `storage/` (and `INPUT_DIR` when overridden) when using the `local` storage or `POST /images`

PHP 8.5, Composer and all extensions run inside the container; nothing else is needed on the host.

## Quick start

```sh
cp .env-example .env          # then fill in the values, see Configuration
docker compose up --build -d
```

This is the development setup: the project directory is mounted into the container, which on start installs Composer dependencies and creates the `storage/` directory. The API is available at `http://localhost:8080`.

Check that it responds:

```sh
curl -X POST http://localhost:8080/upload
# {"status":"error","errors":[{"field":null,"code":"malformed_request","message":"The request must be multipart/form-data."}]}
```

PHP errors and warnings are never shown in responses; they go to the container log:

```sh
docker compose logs -f web
```

## A second copy next to this one

Several copies of the project, e.g. clones or worktrees, can run on one machine at the same time. In each copy's `.env` set its own host port and its own Compose project name:

```sh
APP_PORT=8090
COMPOSE_PROJECT_NAME=image-rescaler-copy2
```

Without a project name in `.env` (the default in `.env-example`, where `COMPOSE_PROJECT_NAME` is commented out), the development setup uses the directory name as its Compose project and `compose.prod.yaml` uses `image-rescaler-prod`. In each additional copy, uncomment `COMPOSE_PROJECT_NAME` and set a separate `APP_PORT` so its containers never collide with other copies (within a copy that sets `COMPOSE_PROJECT_NAME`, both `compose.yaml` and `compose.prod.yaml` share that project name). With those two lines in `.env`, `docker compose up --build -d` serves `http://localhost:8090`, and `docker compose exec web …` runs in that copy's container.

The `curl` examples in this README assume the default port `8080`; with another `APP_PORT`, replace the port in the URL.

## Production image

The Dockerfile has two targets. `dev` is what Quick start runs. `prod` holds only the application code and production dependencies (no Composer, Xdebug or dev packages of its own), runs Apache as `www-data` and reports its health through `GET /health`:

```sh
docker compose -f compose.prod.yaml up --build -d
docker compose -f compose.prod.yaml ps      # STATUS shows (healthy)
```

Both `compose.yaml` and `compose.prod.yaml` read the same `.env`: when `.env` keeps the same `APP_PORT`, stop the development container first (`docker compose stop`). With `# COMPOSE_PROJECT_NAME` commented out in `.env`, you can also run `prod` (`image-rescaler-prod`) alongside `dev` by changing `APP_PORT` in `.env` before running `docker compose -f compose.prod.yaml up --build -d` — Compose passes that port into the container; with an empty `DEFAULT_URI`, the CLI builds `local` URLs on `localhost` with that port, so they match the published port. HTTP responses take the host and port from the `Host` header of each request; a request without one (HTTP/1.0) gets `localhost` with port `8080`, whatever `APP_PORT` is. Files stored with the `local` service and the input directory live in the `storage` volume, which starts with the sample images when it is created.

## Configuration

All settings come from `.env`: Compose passes them to the container as environment variables, and the DI container resolves them at runtime (reading optional `*_FILE` secrets via `RuntimeEnvironment`). Tests take theirs from `phpunit.xml`.

Behind a reverse proxy, the proxy must pass the original `Host` header through. `X-Forwarded-*` headers are ignored, so the scheme of a file `url` is the one the app receives: behind a proxy that terminates TLS, the `url` keeps `http`.

| Variable | Description |
|----------|-------------|
| `APP_PORT` | host port of the container, `8080` by default |
| `DEFAULT_URI` | base URI with its scheme, used for `local` file URLs outside an HTTP request, e.g. `https://images.example.com`; empty means `http://localhost:<APP_PORT>`. The CLI builds the URL internally but prints only the stored path. An HTTP request takes its host and port from its `Host` header |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | S3 credentials (or point `AWS_ACCESS_KEY_ID_FILE`, `AWS_SECRET_ACCESS_KEY_FILE` at non-empty secret files) |
| `AWS_REGION` | S3 region, e.g. `eu-central-1` |
| `AWS_BUCKET_NAME` | target bucket |
| `DROPBOX_ACCESS_TOKEN` | Dropbox API token (or `DROPBOX_ACCESS_TOKEN_FILE`); the app needs the `files.content.write`, `files.metadata.read`, `sharing.write` and `sharing.read` scopes, the last two for the returned link (`sharing.read` to reuse a link the file already has) |
| `DROPBOX_DIRECTORY` | Dropbox folder the images go to, `/Apps/image-rescaler` by default; must start with `/` |
| `INPUT_DIR` | input directory inside the container (used by `GET /images`, `POST /images` and the CLI); relative paths are resolved from the project root, `storage/input` when empty |

For each secret (`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `DROPBOX_ACCESS_TOKEN`), a non-empty `<NAME>_FILE` variable takes precedence over the plain variable, trims trailing `\r\n`, and fails if the file is unreadable or empty.

The limits of the API (types, size, dimensions) are fixed by the contract, not by configuration. Only the variables of the storage you use need real values; S3 and Dropbox adapters are built lazily on demand, so missing or invalid S3 or Dropbox settings fail only uploads to that storage (`500` over HTTP, exit code `2` in the CLI, details in the log), not startup, `/health` or `local`.

## API

The contract is [openapi.yaml](openapi.yaml) (OpenAPI 3.0): fields, limits, responses and error codes. Contract tests check the responses against it.

Any other path returns `404` with `{"status": "error", "errors": [{"field": null, "code": "not_found", "message": "Not found."}]}`. Any HTTP method other than `GET`, `POST` and `HEAD` returns `405` with `Allow: GET, POST, HEAD` and `{"status": "error", "errors": [{"field": null, "code": "method_not_allowed", "message": "Method not allowed."}]}`.

### `GET /health`

Tells whether the application is up; meant for container health checks and monitoring. Returns `200` with `Cache-Control: no-store, private`:

```json
{"status": "ok"}
```

### `POST /upload`

`multipart/form-data` fields:

| Field | Required | Description |
|-------|----------|-------------|
| `file` | `file` or `image` | JPEG, PNG or WebP, at most 5 MB and 5000 × 5000 px (for JPEG, after EXIF orientation); the type is read from the content and the extension must match it; a file that does not decode (an animated WebP, a truncated JPEG) is `unsupported_type` |
| `image` | `file` or `image` | name of an image in the input directory (see `GET /images`) instead of sending a file; the same rules apply |
| `max_width` | yes | width of the frame, 40–5000 px |
| `max_height` | yes | height of the frame, 40–5000 px |
| `service` | no | `local` (default), `s3` or `dropbox` |
| `output_filename` | no | letters, digits, `-` and `_`, up to 100 characters; a `_v<n>` suffix keeps names unique |

The image is scaled down until it covers the frame and the overflow is cut off evenly, so the result has exactly the frame's size and the source's format. An image smaller than the frame is rejected rather than enlarged.

```sh
curl -X POST http://localhost:8080/upload \
  -F "file=@/path/to/image.jpg" \
  -F "max_width=200" \
  -F "max_height=150" \
  -F "service=local" \
  -F "output_filename=thumbnail"
```

Success (`200`):

```json
{"status": "success", "path": "thumbnail_v1.jpg", "url": "http://localhost:8080/files/thumbnail_v1.jpg"}
```

Invalid fields return `422` with all errors at once; a request that is not `multipart/form-data`, or whose file was only partly uploaded, returns `400` in the same shape:

```json
{"status": "error", "errors": [
  {"field": "file", "code": "smaller_than_frame", "message": "The image is 150 × 150 px; it must be at least 200 × 150 px to fill the frame."},
  {"field": "service", "code": "unsupported", "message": "service must be one of: local, s3, dropbox."}
]}
```

The codes are listed in [openapi.yaml](openapi.yaml). Processing and storage failures return `500` with `{"status": "error", "errors": [{"field": null, "code": "server_error", "message": "The image could not be processed or stored."}]}`; the details go to the container log (`docker compose logs web`).

`url` points to the stored file: for `local` it is served by `GET /files/{name}` below, for `s3` it is the object's URL, for `dropbox` a shared link.

### `GET /images`

Lists the images in the input directory, `storage/input/`, whose names are plain: letters, digits, spaces, `-` and `_`, not starting with a space or a dot, and a `.jpg`, `.jpeg`, `.png` or `.webp` extension in any case (`My Photo.JPG`); other files are left out. They are the samples shipped in `resources/images/` (put there when the container starts, without replacing a file of the same name) and the ones added with `POST /images`.

```sh
curl http://localhost:8080/images
# {"images":["landscape.jpg","portrait.png","square.webp"]}
```

Crop one of them by its name instead of sending a file:

```sh
curl -X POST http://localhost:8080/upload -F "image=landscape.jpg" -F "max_width=200" -F "max_height=150"
```

### `POST /images`

Adds an image to the input directory. `file` follows the same rules as in `POST /upload`, without the frame; it is re-encoded in its own format (applying JPEG EXIF orientation) to strip embedded metadata (EXIF/GPS). The optional `name` (letters, digits, `-` and `_`, up to 100 characters) sets its name, otherwise the file's own name is used, with Polish letters turned into ASCII and any other character into one `_` (`żółw.jpg` gives `zolw.jpg`), and the extension comes from the type. The input directory holds at most 10 images (including the sample ones), returning `422` `limit_reached` when full. A name that is taken is `422` `already_exists`: nothing is replaced.

```sh
curl -X POST http://localhost:8080/images -F "file=@/path/to/photo.jpg" -F "name=holiday"
# {"status":"success","name":"holiday.jpg"}   (201)
```

### `GET /files/{name}`

Serves an image stored with the `local` service, under the name `POST /upload` returned:

```sh
curl -o thumbnail.jpg http://localhost:8080/files/thumbnail_v1.jpg
```

Only plain names of JPEG, PNG and WebP files directly in `storage/` are served; anything else, `storage/input/` included, is `404`.

A `Range: bytes=…` header gets `206` with that part of the image and its `Content-Range`; a range past the end of the image gets `416` with an empty body and `Content-Range: bytes */<size>`.

To send these requests from PhpStorm, with ready examples and checks of the responses, follow [docs/phpstorm-http-client.md](docs/phpstorm-http-client.md).

## CLI

The CLI is `bin/console` with three commands: `app:image:resize`, described here, and the two storage commands described at the end of this section. `app:image:resize` reads images only from the input directory, `storage/input/` (`INPUT_DIR` overrides it), the same one `GET /images` lists, and goes through the same validation and processing as the API:

```sh
cp photo.jpg storage/input/
docker compose exec web bin/console app:image:resize -f photo.jpg --mw 200 --mh 150 -o thumbnail
# Stored thumbnail_v1.jpg
docker compose exec web bin/console app:image:resize -f landscape.jpg --mw 200 --mh 150   # a sample image
```

| Option | Description |
|--------|-------------|
| `-f`, `--file` | name of an image in the input directory, the same names as `image` in `POST /upload` and `GET /images` lists; a name leading outside it (`../`, an absolute path, a symlink pointing outside) is reported as not existing |
| `--mw`, `--mh` | width and height of the frame in px, as `max_width` and `max_height` in the API; no short names, since `-h` is the help |
| `-s`, `--service` | `local` (default), `s3` or `dropbox` |
| `-o`, `--output` | name of the stored file, as `output_filename` in the API |

A negative number needs an equals sign (`--mw=-1`); a repeated option takes its last value. A short option takes its value after a space (`-o thumbnail`) or a long option with `=` (`--output=thumbnail`); `-o=thumbnail` and `-o -thumb` are not accepted. `-h` is the console help, not the height: the old `-w 200 -h 150` prints the help and exits `0` without storing anything, so use `--mw` and `--mh`. `bin/console list` and `bin/console app:image:resize --help` show the rest.

Exit codes: `0` when the image is stored; `1` when options are invalid: the validation reports one line per invalid option on stderr, followed by the usage line, and Symfony's own text reports an unknown option, an unexpected argument or a missing value; `2` when processing or storage fails: `Error: The image could not be processed or stored.` on stderr, while the exception details go to `var/log/cli.log`, not to stderr.

### Storage commands

| Command | What it does |
|---------|--------------|
| `app:storage:remove-partials` | removes the partial files (`.{16 hex}-{name}`) a killed process left directly in the storage directory and in the input directory, wherever it lies; symlinks and every other file stay; prints nothing. Both containers run it on start, and a failure there is a warning on stderr, not a reason to stop the container |
| `app:storage:clean` | not available in `prod`; brings the local directories back to their initial state: removes the files and symlinks in the storage directory except `.gitkeep`, and in the input directory except `.lock` and `.gitkeep`, then puts the sample images back; prints how many files it removed. An input directory outside the storage directory may hold someone's own images, so the command leaves it alone and says so. Subdirectories and symlink targets stay. It does not touch S3 or Dropbox |

```sh
docker compose exec web bin/console app:storage:clean
# Removed 3 files.
```

Both exit with `0` on success, also when a directory does not exist, and with `2` on a failure, reported like in `app:image:resize`.

## Development

Tests and quality tools run in the container as Composer scripts:

```sh
docker compose exec web composer test                # all tests; test:unit, test:functional, test:integration or test:contract for one suite
docker compose exec web composer phpstan             # static analysis, level max, and architecture rules
docker compose exec web composer cs                  # code style check (PER-CS); cs:fix applies it
docker compose exec web composer check               # cs, phpstan and test in one go, as before a PR
```

`docker compose exec web composer list` shows them with descriptions. PHPStan runs at level max without a baseline: the code has no recorded errors left.

The architecture rules are PHPStan rules from phpat, written as methods of one class in `tests/Architecture`, one rule per method, each stating its reason in `because()`. Calls to I/O functions (`file_put_contents`, `getenv`) and scripts without a class (`bin/console`, `public/index.php`) are out of their reach and stay with code review.

The tests are in four suites, each run by its own Composer script: unit (`test:unit`) covers single classes; functional (`test:functional`) covers HTTP routing (the Symfony routes and `JsonErrorListener`), container/env resolution (`ContainerTest`) or a service with its external client mocked; integration (`test:integration`) covers parallel uploads, the image limit under a race, the largest images processed in their own processes, the CLI (the three commands through the kernel, and `bin/console` as a process with its own environment, both in a temporary directory without mocks); contract (`test:contract`) sends one request per rule of `openapi.yaml` and checks every response against it. `tests/Architecture` holds the phpat rules above, which run inside PHPStan, not PHPUnit. `tests/Support` holds shared helpers, not tests. S3 and Dropbox have no integration tests, since they need real accounts.

Tests take their environment variables from `phpunit.xml`, not from `.env`, and run in random order, so they cannot lean on each other. PHPUnit prints the seed; `docker compose exec web vendor/bin/phpunit --random-seed <seed>` repeats that order.

To run and debug tests from PhpStorm (Docker interpreter, Xdebug), follow [docs/phpstorm-xdebug.md](docs/phpstorm-xdebug.md).

CI runs `composer check`, `composer audit --locked` (the `audit` job) and the production image health check on every push.

## Project structure

```
src/
├── Domain/                enums, value objects and interfaces (ports)
├── Application/           the resize and input-library (`InputImages`) use cases and validation
└── Infrastructure/        Symfony kernel, config, HTTP controllers, CLI, adapters and helpers (see its README)
config/                    Symfony bundles, Monolog and DI service definitions
public/index.php           HTTP entry point → Kernel → routing (config/routes.yaml) → controllers
bin/console                Symfony console: the CLI entry point (`app:image:resize`, `app:storage:remove-partials`, `app:storage:clean`)
openapi.yaml               API contract
resources/images/          sample images, copied into the input directory on start
docker/entrypoint.sh       dev container start: dependencies, storage and input dirs, partial cleanup, sample images, Apache
docker/entrypoint-prod.sh  prod container start: partial cleanup (`app:storage:remove-partials`), Apache
docker/apache.conf         Apache: the errors it answers itself (404, TRACE 405) as the API's JSON, ServerName
docker/php.ini             PHP settings: errors to the log, not to responses
docker/xdebug.ini          Xdebug settings, dev image only
docs/                      step-by-step guides, linked from this README
http/                      PhpStorm HTTP client requests (api.http) and environments
tests/                     Unit, Functional, Integration and Contract (PHPUnit), Architecture (phpat); Support/ holds helpers
phpstan.neon.dist          PHPStan config
.php-cs-fixer.dist.php     PHP CS Fixer config
```

## License

MIT, see [LICENSE](LICENSE).
