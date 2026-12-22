# Image Rescaler

A Symfony REST API and CLI tool that crops an image to a thumbnail of exactly the requested size and stores it in the chosen storage: local filesystem, Amazon S3 or Dropbox.

## How this was built

I wrote the first version myself in two days in June 2024, as a recruitment task.

In November and December 2026 AI agents from two vendors (Claude Code and Antigravity) rebuilt it.
I handed out tasks, refined them with the agents and accepted the results. The agents did the rest:
a lead planned, a coder wrote, QA and architecture reviewers checked. A month later that was
68 merged pull requests, about 2,700 lines of code and 3,600 lines of tests.

This is my experience from that month, not a benchmark.

**What worked**

- Starting fast: Docker, CI and a small working project were ready almost at once.
- Security: trying to break the running application found path traversal, secrets in logs and GPS
  data kept in uploaded images.
- Documentation: an agent that sees only the README, not the code, quickly shows what it fails to
  explain.

**What did not**

- **DRY is their Achilles' heel.** Agents do not look for what is already there; they write it again,
  a little differently, even with a written rule to search first. It happened everywhere: two ways
  to open the same input file, the file name rule, error handling in the controllers, tests repeated
  between suites, READMEs repeating the code. We cleaned that up, and it came back. Many validation
  cases are still tested twice, and the check that a file really lies inside its directory, a
  security check, exists in two versions that already differ.
- **Agents add; they rarely remove.** It took two audits, which I did together with the agents, to
  find what the everyday reviews had let through. Cleaning up took two weeks, 14 pull requests and
  more of my time than anything else. The code got better, but not smaller.
- **The code works, but it is not clean.** Long chains of `if`s, thin classes copied field by field,
  similar problems solved in different ways. The agents called it style; I saw it in minutes.
- **They do not follow written rules reliably.** Agents from both vendors had the same rules and
  each read them differently. The layer boundaries held only because a tool checks them. The rest
  drifted: some value objects sit in `ValueObjects/`, others next to the services or the validators.
- **They approve each other's work.** Reviewers from two model families passed hard-coded test data,
  skipped tests and code that I then sent back. My own review caught more than theirs.
- **They never asked whether something was needed** or could be simpler.
- **More roles did not mean better code.** A separate lead and coder were dead weight.
- **The pace beat me.** With a large pull request every half an hour I stopped reading and just
  approved. That switched off the one review that worked.

The result passes every check, and it is still heavier and messier than a project this small should
be. It got worse as it grew. I leave it that way on purpose, as a snapshot of the experiment.

My conclusion: soft rules do not work on agents. What a tool checks, holds; what is only written down,
they sooner or later ignore. So I do not hand the writing over to them. If you do not watch every
line, this is the code you get.

I started with pair programming and I am back to it: one agent, small pieces, and I read every line.
Agents are fast at doing the task. Deciding what the task should be, and when the result is too
much, is still my job.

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

Several copies of the project, e.g. clones or worktrees, can run on one machine at the same time. In each additional copy's `.env` uncomment and set its own Compose project name and host port:

```sh
APP_PORT=8090
COMPOSE_PROJECT_NAME=image-rescaler-copy2
```

Then `docker compose up --build -d` serves `http://localhost:8090`, and `docker compose exec web …` runs in that copy's container. Without `COMPOSE_PROJECT_NAME`, the development setup takes the directory name as its project and `compose.prod.yaml` takes `image-rescaler-prod`.

The `curl` examples in this README assume the default port `8080`; with another `APP_PORT`, replace the port in the URL.

## Production image

The Dockerfile has two targets. `dev` is what Quick start runs. `prod` holds only the application code and production dependencies (no Composer, Xdebug or dev packages of its own), runs Apache as `www-data` and reports its health through `GET /health`:

```sh
docker compose -f compose.prod.yaml up --build -d
docker compose -f compose.prod.yaml ps      # STATUS shows (healthy)
```

Both `compose.yaml` and `compose.prod.yaml` read the same `.env`: with the same `APP_PORT`, stop the development container first (`docker compose stop`), or, with `COMPOSE_PROJECT_NAME` commented out, change `APP_PORT` before starting `prod` to run both side by side. In `prod`, files stored with the `local` service and the input directory live in the `storage` volume, which starts with the sample images when it is created.

## Configuration

All settings come from `.env`: Compose passes them to the container as environment variables, and the DI container resolves them at runtime. Tests take theirs from `phpunit.xml`.

| Variable | Description |
|----------|-------------|
| `APP_PORT` | host port of the container, `8080` by default |
| `DEFAULT_URI` | base URI with its scheme, used for `local` file URLs outside an HTTP request, e.g. `https://images.example.com`; empty means `http://localhost:<APP_PORT>`. The CLI builds the URL internally but prints only the stored path |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | S3 credentials |
| `AWS_REGION` | S3 region, e.g. `eu-central-1` |
| `AWS_BUCKET_NAME` | target bucket |
| `DROPBOX_ACCESS_TOKEN` | Dropbox API token; the app needs the `files.content.write`, `files.metadata.read`, `sharing.write` and `sharing.read` scopes, the last two for the returned link (`sharing.read` to reuse a link the file already has) |
| `DROPBOX_DIRECTORY` | Dropbox folder the images go to, `/Apps/image-rescaler` by default; must start with `/` |
| `INPUT_DIR` | input directory inside the container (used by `GET /images`, `POST /images` and the CLI); relative paths are resolved from the project root, `storage/input` when empty |

For each secret (`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `DROPBOX_ACCESS_TOKEN`), a non-empty `<NAME>_FILE` variable pointing at a secret file takes precedence over the plain variable; trailing `\r\n` is trimmed, and an unreadable or empty file is an error.

Only the variables of the storage you use need real values: S3 and Dropbox are built on demand, so missing or invalid settings fail only uploads to that storage (`500` over HTTP, exit code `2` in the CLI, details in the log), not startup, `/health` or `local`. The limits of the API are fixed by the contract, not by configuration.

A `local` file URL in an HTTP response takes its scheme, host and port from the request: behind a reverse proxy, the proxy must pass the original `Host` header through, and since `X-Forwarded-*` headers are ignored, a proxy that terminates TLS leaves the `url` on `http`. A request without a `Host` header (HTTP/1.0) gets `localhost` with port `8080`, whatever `APP_PORT` is.

## API

The contract is [openapi.yaml](openapi.yaml) (OpenAPI 3.0): fields, limits, responses and error codes, including the `404` for any other path and the `405` for a method other than `GET`, `POST` and `HEAD`. Contract tests check the responses against it; this section shows how to use it.

### `GET /health`

Tells whether the application is up; meant for container health checks and monitoring:

```json
{"status": "ok"}
```

### `POST /upload`

Crops an image to a frame and stores it. `multipart/form-data` fields:

| Field | Description |
|-------|-------------|
| `file` | the image: JPEG, PNG or WebP |
| `image` | instead of `file`: the name of an image in the input directory (see `GET /images`) |
| `max_width`, `max_height` | the frame in px (required) |
| `service` | `local` (default), `s3` or `dropbox` |
| `output_filename` | name of the stored file without extension; a `_v<n>` suffix keeps names unique |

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

Invalid fields return `422` with all errors at once, an unreadable request `400`, in the same shape:

```json
{"status": "error", "errors": [
  {"field": "file", "code": "smaller_than_frame", "message": "The image is 150 × 150 px; it must be at least 200 × 150 px to fill the frame."},
  {"field": "service", "code": "unsupported", "message": "service must be one of: local, s3, dropbox."}
]}
```

A processing or storage failure returns `500` (`server_error`); the details go to the container log (`docker compose logs web`).

`url` points to the stored file: for `local` it is served by `GET /files/{name}` below, for `s3` it is the object's URL, for `dropbox` a shared link.

### `GET /images`

Lists the images in the input directory, `storage/input/`: the samples shipped in `resources/images/` (put there when the container starts) and the ones added with `POST /images`.

```sh
curl http://localhost:8080/images
# {"images":["landscape.jpg","portrait.png","square.webp"]}
```

Crop one of them by its name instead of sending a file:

```sh
curl -X POST http://localhost:8080/upload -F "image=landscape.jpg" -F "max_width=200" -F "max_height=150"
```

### `POST /images`

Adds an image to the input directory under `name`, or under the file's own name reduced to safe characters. The image is re-encoded to strip embedded metadata (EXIF/GPS), an existing image is never replaced, and the directory holds a limited number of images.

```sh
curl -X POST http://localhost:8080/images -F "file=@/path/to/photo.jpg" -F "name=holiday"
# {"status":"success","name":"holiday.jpg"}   (201)
```

### `GET /files/{name}`

Serves an image stored with the `local` service, under the name `POST /upload` returned; `Range` requests get part of it:

```sh
curl -o thumbnail.jpg http://localhost:8080/files/thumbnail_v1.jpg
```

To send these requests from PhpStorm, with ready examples and checks of the responses, follow [docs/phpstorm-http-client.md](docs/phpstorm-http-client.md).

## CLI

The CLI is `bin/console` with three commands: `app:image:resize`, described here, and the two storage commands below. `app:image:resize` reads images only from the input directory, `storage/input/` (`INPUT_DIR` overrides it), the same one `GET /images` lists, and goes through the same validation and processing as the API:

```sh
cp photo.jpg storage/input/
docker compose exec web bin/console app:image:resize -f photo.jpg --mw 200 --mh 150 -o thumbnail
# Stored thumbnail_v1.jpg
docker compose exec web bin/console app:image:resize -f landscape.jpg --mw 200 --mh 150   # a sample image
```

| Option | Description |
|--------|-------------|
| `-f`, `--file` | name of an image in the input directory, as `image` in `POST /upload` |
| `--mw`, `--mh` | width and height of the frame in px, as `max_width` and `max_height`; no short names, since `-h` is the help |
| `-s`, `--service` | `local` (default), `s3` or `dropbox` |
| `-o`, `--output` | name of the stored file, as `output_filename` |

A negative number needs an equals sign (`--mw=-1`); a repeated option takes its last value. A short option takes its value after a space (`-o thumbnail`), a long one also with `=` (`--output=thumbnail`); `-o=thumbnail` is not accepted. `-h` is the console help, not the height: `-w 200 -h 150` prints the help and exits `0` without storing anything. `bin/console list` and `bin/console app:image:resize --help` show the rest.

Exit codes: `0` when the image is stored; `1` when options are invalid, with one line per invalid option and the usage line on stderr (Symfony's own text for an unknown option, an unexpected argument or a missing value); `2` when processing or storage fails, with `Error: The image could not be processed or stored.` on stderr and the details in `var/log/cli.log`.

### Storage commands

| Command | What it does |
|---------|--------------|
| `app:storage:remove-partials` | removes the partial files a killed process left in the storage and input directories; prints nothing. Both containers run it on start, and a failure there is a warning, not a reason to stop the container |
| `app:storage:clean` | not available in `prod`; brings the storage and input directories back to their initial state with the sample images and prints how many files it removed. An input directory outside the storage directory may hold someone's own images, so it is left alone. S3 and Dropbox are not touched |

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
