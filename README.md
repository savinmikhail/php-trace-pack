# php-trace-pack

Framework-agnostic PHP request trace pack generator.

Produces a single JSON “trace pack” per run:
- call list (file/line/function, duration)
- touched `src/` files (excludes `vendor/`)
- top functions by total time
- basic run metadata (CLI/HTTP entry, PHP version, git commit)

Works by starting/stopping **Xdebug function trace** from `auto_prepend_file` and post-processing the trace into JSON.

## Requirements

- PHP 8.x
- Xdebug 3.x loaded
- Xdebug mode includes `trace`

Verify:
```bash
php -v
php -i | grep -E "xdebug.mode|xdebug.start_with_request|xdebug.use_compression"
````

Recommended settings:

```ini
xdebug.mode=trace
xdebug.start_with_request=no
xdebug.use_compression=0
```

## Install

Copy `trace.php` into your project (any path).

Create output directory (optional):

```bash
mkdir -p /tmp/php-trace
```

## Usage

### CLI (one-off run)

```bash
TRACE=1 XDEBUG_MODE=trace TRACE_OUT_DIR=/tmp/php-trace \
php -d xdebug.use_compression=0 \
    -d auto_prepend_file=/absolute/path/to/trace.php \
    index.php --days=1
```

Result (printed to STDERR):

* `run_id=...`
* `report=/tmp/php-trace/trace-pack-<run_id>.json`

### HTTP (FPM/Apache)

1. Configure `auto_prepend_file` in php.ini / pool:

```ini
auto_prepend_file=/absolute/path/to/trace.php
```

2. Trigger tracing per-request:

* add `?trace=1` to URL, or
* set env `TRACE=1` for the process (not recommended globally)

Output JSON will be written to `TRACE_OUT_DIR` (default: system temp dir under `php-trace/`).

## Configuration (env)

* `TRACE=1`
  Enables tracing (required).

* `TRACE_OUT_DIR=/path`
  Where to write reports. Default: `<system_tmp>/php-trace`.

* `TRACE_ROOT=/path`
  Project root for “only keep files inside root” filtering.
  Default: walk up from `cwd` until `composer.json` is found.

## Output format (high level)

`trace-pack-<run_id>.json`:

* `meta`: run_id, timestamp, duration, php version, cwd, argv / request info, git commit
* `xdebug`: enabled, trace_file
* `files.touched_src`: list of touched files (excluding `vendor/`)
* `summary.top_methods_by_time`: top functions grouped by file
* `calls[]`: call records (id/parent_id, function, file, line, start/end/duration, args_summary)

## Troubleshooting

### “Cannot load Xdebug - it was already loaded”

Xdebug is configured twice (e.g. in `php.ini` and `conf.d/xdebug.ini`). Keep only one `zend_extension=xdebug...`.

### Trace file ends with `.gz` and report is empty

Disable compression for trace parsing:

```bash
php -d xdebug.use_compression=0 ...
```

(or set `xdebug.use_compression=0` in xdebug.ini)

### `calls` is empty but Xdebug is enabled

* Ensure tracing is actually triggered (`TRACE=1`).
* Ensure output directory is writable (`TRACE_OUT_DIR`).
* Confirm `xdebug.mode` contains `trace`.

## Safety notes

* The tool stores only a summarized view of args (`args_summary`) and redacts obvious secrets, but you should still treat trace packs as potentially sensitive.
* By default `vendor/` is excluded from call list, but vendor classes may appear in metadata (`touched_vendor_fqcn` if implemented later).
