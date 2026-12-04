<?php

declare(strict_types=1);

namespace Kinetis\Orbitron\Mcp;

use JsonException;
use Kinetis\McpProtocol\ToolResult;
use Kinetis\Orbitron\JsonDocument;
use stdClass;

/**
 * `orbitron_app_inspect`: the project's own `vendor/bin/kinetis
 * app:inspect`, run as a fresh PHP process in the project root for each
 * call. A fresh process sees source edited since the last call, and the
 * application's classes never load into this long-lived server.
 *
 * The child's environment is `APP_ENV=development` and nothing else, so
 * none of this server's environment reaches it, and `bin/kinetis`
 * discovers the command live rather than reading or writing
 * `.kinetis-cache/compiled.php`. Its stdin is closed. The framework
 * command itself runs no bootstrap and reads no configuration.
 *
 * The wait is bounded three ways: a deadline after which the child is
 * killed, a stdout cap past which it is killed, and a stderr cap past
 * which the rest is read and dropped, so the child never blocks on a full
 * pipe. The MCP server handles one message at a time, so this call
 * blocks it for at most the deadline.
 *
 * A zero exit with a JSON object on stdout is the result, its text
 * exactly as the framework wrote it. Every other outcome is an error
 * result carrying a code and the bounded stderr.
 */
final readonly class AppInspection
{
    public const int TIMEOUT_SECONDS = 30;

    public const int MAX_STDOUT_BYTES = 8 * 1024 * 1024;

    public const int MAX_STDERR_BYTES = 16 * 1024;

    private const int CHUNK_BYTES = 65536;

    /**
     * @param list<string>|null $command a test seam replacing the
     *        `vendor/bin/kinetis app:inspect` invocation; no MCP message
     *        reaches it
     */
    public function __construct(
        private string $projectRoot,
        private ?array $command = null,
        private int $timeoutSeconds = self::TIMEOUT_SECONDS,
    ) {}

    /**
     * @throws JsonException
     */
    public function run(): ToolResult
    {
        // This server is a standalone stdio development process that
        // answers one message at a time, not a worker with an event loop.
        // @phpstan-ignore kinetis.blockingCall
        $process = proc_open(
            $this->command ?? [PHP_BINARY, $this->projectRoot . '/vendor/bin/kinetis', 'app:inspect'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            $this->projectRoot,
            ['APP_ENV' => 'development'],
        );

        if (!\is_resource($process)) {
            return self::failure('app_inspect_failed', null, '', false);
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $stderrTruncated = false;
        $code = null;
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        $deadline = hrtime(true) + $this->timeoutSeconds * 1_000_000_000;

        while ($open !== []) {
            $remaining = $deadline - hrtime(true);

            if ($remaining <= 0) {
                $code = 'app_inspect_timeout';

                break;
            }

            $read = array_values($open);
            $write = null;
            $except = null;

            if (stream_select($read, $write, $except, intdiv($remaining, 1_000_000_000), intdiv($remaining % 1_000_000_000, 1000)) === false) {
                $code = 'app_inspect_failed';

                break;
            }

            foreach ($read as $stream) {
                $chunk = (string) fread($stream, self::CHUNK_BYTES);

                if ($stream === $pipes[1]) {
                    $stdout .= $chunk;
                } elseif (\strlen($stderr) < self::MAX_STDERR_BYTES) {
                    $stderr .= $chunk;
                } else {
                    $stderrTruncated = $stderrTruncated || $chunk !== '';
                }

                if ($chunk === '' && feof($stream)) {
                    unset($open[$stream === $pipes[1] ? 1 : 2]);
                }
            }

            if (\strlen($stdout) > self::MAX_STDOUT_BYTES) {
                $code = 'app_inspect_oversize';

                break;
            }
        }

        if ($code !== null) {
            proc_terminate($process, 9);
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if (\strlen($stderr) > self::MAX_STDERR_BYTES) {
            $stderr = substr($stderr, 0, self::MAX_STDERR_BYTES);
            $stderrTruncated = true;
        }

        if ($code !== null) {
            return self::failure($code, null, $stderr, $stderrTruncated);
        }

        if ($exitCode !== 0) {
            return self::failure('app_inspect_failed', $exitCode, $stderr, $stderrTruncated);
        }

        $document = json_decode($stdout);

        if (!$document instanceof stdClass) {
            return self::failure('app_inspect_invalid_output', $exitCode, $stderr, $stderrTruncated);
        }

        // Decoded to objects, not arrays, so an empty JSON object in the
        // framework's document stays `{}` in structuredContent.
        return ToolResult::structured($stdout, get_object_vars($document), false);
    }

    /**
     * @throws JsonException
     */
    private static function failure(string $code, ?int $exitCode, string $stderr, bool $stderrTruncated): ToolResult
    {
        $document = [
            'status' => 'error',
            'code' => $code,
            'exitCode' => $exitCode,
            'stderr' => self::utf8($stderr),
            'stderrTruncated' => $stderrTruncated,
        ];

        return ToolResult::structured(JsonDocument::render($document), $document, true);
    }

    /**
     * The bytes as valid UTF-8, each invalid sequence — a character the
     * stderr cap cut through included — replaced by U+FFFD, without
     * requiring ext-mbstring.
     */
    private static function utf8(string $text): string
    {
        return htmlspecialchars_decode(
            htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ENT_NOQUOTES,
        );
    }
}
