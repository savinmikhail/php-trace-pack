<?php
/**
 * trace.php — framework-agnostic “request trace → JSON pack”
 *
 * What it does:
 * - If Xdebug tracing is enabled, starts a function trace (computerized format)
 * - On shutdown, stops tracing, parses the trace, filters out vendor/, writes JSON report
 *
 * How to use (CLI):
 *   php -d auto_prepend_file=trace.php your_script.php
 *   TRACE=1 php -d auto_prepend_file=trace.php your_script.php
 *
 * How to use (FPM/Apache):
 *   - add to php.ini / pool config:
 *       auto_prepend_file=/absolute/path/to/trace.php
 *   - enable trace trigger (recommended):
 *       xdebug.start_with_request=trigger
 *       xdebug.mode=trace
 *   - then send request with ?XDEBUG_TRIGGER=1 or cookie/header via env (see Xdebug docs)
 *
 * Notes:
 * - FULL call-level tracing requires Xdebug (or another low-level profiler). Without it, this file will only emit a minimal report.
 */

declare(strict_types=1);

final class TracePack
{
    private string $runId;
    private float $t0;
    private string $outDir;
    private ?string $xdebugTraceFile = null;

    /** @var array<int, array<string,mixed>> */
    private array $caughtErrors = [];
    /** @var array<int, array<string,mixed>> */
    private array $caughtExceptions = [];

    public function __construct()
    {
        $this->runId = gmdate('Ymd\THis\Z') . '_' . bin2hex(random_bytes(4));
        $this->t0 = microtime(true);
        $this->outDir = rtrim((string)(getenv('TRACE_OUT_DIR') ?: (sys_get_temp_dir() . '/php-trace')), '/');

        if (!is_dir($this->outDir)) {
            @mkdir($this->outDir, 0777, true);
        }

        $this->installHandlers();
        $this->maybeStartXdebugTrace();
        $this->emitRunIdHint();
    }

    private function installHandlers(): void
    {
        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            $this->caughtErrors[] = [
                'severity' => $severity,
                'message' => $message,
                'file' => $file,
                'line' => $line,
                'ts_ms' => (int) round((microtime(true) - $this->t0) * 1000),
            ];
            return false; // keep normal error handling too
        });

        set_exception_handler(function (Throwable $e): void {
            $this->caughtExceptions[] = $this->normalizeException($e);
            // rethrow default behavior (so you still see it)
            throw $e;
        });

        register_shutdown_function(function (): void {
            $this->shutdown();
        });
    }

    private function normalizeException(Throwable $e): array
    {
        return [
            'class' => $e::class,
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTrace(),
        ];
    }

    private function shouldTrace(): bool
    {
        // 1) env
        $env = getenv('TRACE');
        if ($env !== false && $env !== '' && $env !== '0') return true;

        // 2) query param
        if (isset($_GET['trace']) && $_GET['trace'] !== '0') return true;

        // 3) header (works in most SAPIs)
        if (function_exists('getallheaders')) {
            $h = getallheaders();
            if (is_array($h)) {
                foreach (['X-Trace', 'XDEBUG_TRIGGER'] as $k) {
                    if (isset($h[$k]) && (string)$h[$k] !== '' && (string)$h[$k] !== '0') return true;
                }
            }
        }

        // 4) cookie
        if (isset($_COOKIE['trace']) && $_COOKIE['trace'] !== '0') return true;

        return false;
    }

    private function xdebugAvailableForTrace(): bool
    {
        if (!extension_loaded('xdebug')) return false;
        if (!function_exists('xdebug_start_trace') || !function_exists('xdebug_stop_trace')) return false;

        // xdebug.mode must include "trace" (cannot be forced from userland)
        $mode = (string) ini_get('xdebug.mode');
        $modes = array_filter(array_map('trim', explode(',', $mode)));
        return in_array('trace', $modes, true);
    }

    private function maybeStartXdebugTrace(): void
    {
        if (!$this->shouldTrace()) {
            return;
        }
        if (!$this->xdebugAvailableForTrace()) {
            return;
        }

        // Best-effort runtime knobs (may be ignored depending on ini mode/permissions)
        @ini_set('xdebug.trace_format', '1');       // computerized/tab-separated
        @ini_set('xdebug.collect_params', '1');     // keep low to avoid secrets/huge blobs

        $base = $this->outDir . '/xdebug-trace-' . $this->runId;

        // Prefer constants if available; otherwise use numeric values.
        $optComputerized = defined('XDEBUG_TRACE_COMPUTERIZED') ? constant('XDEBUG_TRACE_COMPUTERIZED') : 0x02;
        $optNaked = defined('XDEBUG_TRACE_NAKED_FILENAME') ? constant('XDEBUG_TRACE_NAKED_FILENAME') : 0x08;

        $file = @xdebug_start_trace($base, $optComputerized | $optNaked);
        if (is_string($file) && $file !== '') {
            $this->xdebugTraceFile = $file; // already final filename
        }
    }

    private function emitRunIdHint(): void
    {
        // Useful for correlating logs with a request; harmless if ignored
        if (PHP_SAPI !== 'cli') {
            @header('X-Trace-Run-Id: ' . $this->runId);
        } else {
            // STDERR hint, so stdout remains clean for pipes
            @fwrite(STDERR, "[trace] run_id={$this->runId}\n");
        }
    }

    private function shutdown(): void
    {
        $traceFile = $this->xdebugTraceFile;

        if ($traceFile !== null) {
            // Stop trace; xdebug_stop_trace() returns filename too, but we trust stored one
            @xdebug_stop_trace();
        }

        $report = [
            'meta' => $this->collectMeta(),
            'errors' => $this->caughtErrors,
            'exceptions' => $this->caughtExceptions,
            'xdebug' => [
                'enabled' => $traceFile !== null,
                'trace_file' => $traceFile,
            ],
        ];

        if ($traceFile !== null && is_file($traceFile)) {
            $parsed = $this->parseXdebugTraceFormat1($traceFile);
            $report = array_merge($report, $parsed);
        } else {
            // Minimal fallback: included files snapshot
            $report['files'] = [
                'included' => array_values(array_map('strval', get_included_files())),
            ];
        }

        $jsonFile = $this->outDir . '/trace-pack-' . $this->runId . '.json';
        @file_put_contents($jsonFile, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        if (PHP_SAPI === 'cli') {
            @fwrite(STDERR, "[trace] report={$jsonFile}\n");
        }
    }

    private function collectMeta(): array
    {
        $entry = ['type' => (PHP_SAPI === 'cli' ? 'cli' : 'http')];

        if (PHP_SAPI === 'cli') {
            $entry['argv'] = $_SERVER['argv'] ?? [];
        } else {
            $entry['method'] = $_SERVER['REQUEST_METHOD'] ?? null;
            $entry['uri'] = $_SERVER['REQUEST_URI'] ?? null;
            $entry['host'] = $_SERVER['HTTP_HOST'] ?? null;
        }

        return [
            'run_id' => $this->runId,
            'ts_utc' => gmdate('c'),
            'duration_ms' => (int) round((microtime(true) - $this->t0) * 1000),
            'php_version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'cwd' => getcwd(),
            'entry' => $entry,
            'git_commit' => $this->detectGitCommit(),
        ];
    }

    private function detectGitCommit(): ?string
    {
        $root = $this->projectRoot();
        if ($root === null) return null;

        $head = $root . '/.git/HEAD';
        if (!is_file($head)) return null;

        $headContent = trim((string) @file_get_contents($head));
        if ($headContent === '') return null;

        if (str_starts_with($headContent, 'ref:')) {
            $ref = trim(substr($headContent, 4));
            $refFile = $root . '/.git/' . $ref;
            if (is_file($refFile)) {
                $sha = trim((string) @file_get_contents($refFile));
                return $sha !== '' ? $sha : null;
            }
            return null;
        }

        // Detached HEAD
        return $headContent;
    }

    private function projectRoot(): ?string
    {
        $env = getenv('TRACE_ROOT');
        if ($env !== false && $env !== '') return rtrim($env, '/');

        $cwd = getcwd();
        if ($cwd === false) return null;

        // Heuristic: walk up until composer.json exists
        $dir = $cwd;
        for ($i = 0; $i < 8; $i++) {
            if (is_file($dir . '/composer.json')) return $dir;
            $parent = dirname($dir);
            if ($parent === $dir) break;
            $dir = $parent;
        }

        return $cwd;
    }

    /**
     * Parse Xdebug trace format 1 ("computerized", tab-separated).
     * Fields are documented under xdebug.trace_format=1 (entry/exit/return records).
     */
    private function parseXdebugTraceFormat1(string $file): array
    {
        $root = (string) $this->projectRoot();
        $rootReal = realpath($root) ?: $root;

        $calls = [];
        $stack = []; // stack of node ids
        $openByFuncNo = []; // funcNo => nodeId
        $nextId = 1;

        $timeMax = 0.0;

        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return ['trace' => ['parse_error' => 'cannot_open_trace_file']];
        }

        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '' || str_starts_with($line, 'Version:') || str_starts_with($line, 'File format:') || str_starts_with($line, 'TRACE ')) {
                continue;
            }

            $parts = explode("\t", $line);

            // Need at least [level, funcNo, recordType, timeIndex, memUsage]
            if (count($parts) < 5) continue;

            $level = (int) $parts[0];
            $funcNo = (int) $parts[1];
            $recordType = $parts[2]; // '0' entry, '1' exit, 'R' return

            if ($recordType === '0') {
                // Entry record fields (by spec):
                // 0 level, 1 func#, 2 '0', 3 time index, 4 mem usage,
                // 5 func name, 6 user/internal, 7 include/require file, 8 filename, 9 line, 10 argc, 11.. args
                if (count($parts) < 10) continue;

                $timeIndex = (float) $parts[3];
                $mem = (int) $parts[4];

                $funcName = $parts[5] ?? '';
                $userDefined = isset($parts[6]) ? ((int)$parts[6] === 1) : null;
                $incFile = $parts[7] ?? null;
                $srcFile = $parts[8] ?? null;
                $srcLine = isset($parts[9]) ? (int)$parts[9] : null;

                $argc = isset($parts[10]) ? (int)$parts[10] : 0;
                $args = [];
                if ($argc > 0 && count($parts) >= 11) {
                    $args = array_slice($parts, 11, $argc);
                }

                $srcFileNorm = $srcFile ? $this->normalizePath($srcFile) : null;

                $parentId = empty($stack) ? null : $stack[count($stack) - 1];

                $id = $nextId++;
                $calls[$id] = [
                    'id' => $id,
                    'parent_id' => $parentId,
                    'level' => $level,
                    'function_no' => $funcNo,
                    'function' => $funcName,
                    'user_defined' => $userDefined,
                    'file' => $srcFileNorm,
                    'line' => $srcLine,
                    'include_file' => $incFile ? $this->normalizePath($incFile) : null,
                    'start_time' => $timeIndex,
                    'end_time' => null,
                    'duration' => null,
                    'mem_start' => $mem,
                    'mem_end' => null,
                    'args_summary' => $this->summarizeArgs($args),
                ];

                $stack[] = $id;
                $openByFuncNo[$funcNo] = $id;

                if ($timeIndex > $timeMax) $timeMax = $timeIndex;
            } elseif ($recordType === '1') {
                // Exit record fields:
                // 0 level, 1 func#, 2 '1', 3 time index, 4 mem usage
                $timeIndex = (float) $parts[3];
                $mem = (int) $parts[4];
                if ($timeIndex > $timeMax) $timeMax = $timeIndex;

                if (isset($openByFuncNo[$funcNo])) {
                    $id = $openByFuncNo[$funcNo];
                    if (isset($calls[$id])) {
                        $calls[$id]['end_time'] = $timeIndex;
                        $calls[$id]['duration'] = max(0.0, $timeIndex - (float)$calls[$id]['start_time']);
                        $calls[$id]['mem_end'] = $mem;
                    }
                    unset($openByFuncNo[$funcNo]);
                }

                // Best-effort stack pop
                if (!empty($stack)) {
                    array_pop($stack);
                }
            } else {
                // Ignore return records for MVP
                continue;
            }
        }
        fclose($fh);

        // Filter + summaries
        $nodes = array_values($calls);

        $nodes = array_values(array_filter($nodes, function (array $n) use ($rootReal): bool {
            $file = $n['file'];
            if (!is_string($file) || $file === '') return false;

            $real = realpath($file) ?: $file;

            // exclude vendor
            if (str_contains($real, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)) return false;

            // keep only within project root (best effort)
            if ($rootReal !== '' && !str_starts_with($real, $rootReal)) return false;

            return true;
        }));

        $filesTouched = [];
        $byFunc = [];

        foreach ($nodes as $n) {
            if (is_string($n['file'])) $filesTouched[$n['file']] = true;

            $key = ($n['function'] ?? '') . ' @ ' . ($n['file'] ?? '');
            if (!isset($byFunc[$key])) {
                $byFunc[$key] = [
                    'function' => $n['function'],
                    'file' => $n['file'],
                    'line' => $n['line'],
                    'calls' => 0,
                    'time' => 0.0,
                ];
            }
            $byFunc[$key]['calls']++;
            $byFunc[$key]['time'] += (float)($n['duration'] ?? 0.0);
        }

        usort($nodes, fn($a, $b) => ($b['duration'] ?? 0) <=> ($a['duration'] ?? 0));

        $top = array_values($byFunc);
        usort($top, fn($a, $b) => $b['time'] <=> $a['time']);
        $top = array_slice($top, 0, 30);

        return [
            'trace' => [
                'total_time' => $timeMax,
                'total_calls_kept' => count($nodes),
            ],
            'files' => [
                'touched_src' => array_values(array_keys($filesTouched)),
            ],
            'summary' => [
                'top_methods_by_time' => $top,
            ],
            'calls' => $nodes, // already filtered, still includes parent_id for reconstruction
        ];
    }

    private function normalizePath(string $path): string
    {
        // Xdebug may produce relative paths like "../file.php"
        if ($path === '') return $path;

        // If it already looks absolute, keep it
        if ($path[0] === '/' || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1) {
            return $path;
        }

        $cwd = getcwd() ?: '.';
        return $cwd . DIRECTORY_SEPARATOR . $path;
    }

    /**
     * Keep args safe and small.
     * Xdebug args in trace format are already strings; still cap length and redact obvious secrets.
     */
    private function summarizeArgs(array $args): array
    {
        $out = [];
        foreach ($args as $i => $a) {
            $s = (string)$a;

            // very rough redaction
            if (preg_match('~(authorization|bearer|token|secret|password|cookie)~i', $s)) {
                $s = '[REDACTED]';
            }

            if (strlen($s) > 200) {
                $s = substr($s, 0, 200) . '…';
            }

            $out[] = $s;
            if ($i >= 9) break; // cap number of args
        }
        return $out;
    }
}

// bootstrap
$GLOBALS['__trace_pack'] = new TracePack();
