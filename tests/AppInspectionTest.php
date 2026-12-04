<?php

declare(strict_types=1);

namespace Kinetis\Orbitron\Tests;

use JsonException;
use Kinetis\McpProtocol\ToolResult;
use Kinetis\Orbitron\Mcp\AppInspection;
use PHPUnit\Framework\TestCase;

/**
 * How the child process's outcome becomes a tool result, with a stand-in
 * PHP script in place of `vendor/bin/kinetis app:inspect`. The real
 * command is run end to end in {@see OrbitronMcpBinaryTest}.
 */
final class AppInspectionTest extends TestCase
{
    private ScaffoldProject $project;

    /**
     * @throws JsonException
     */
    protected function setUp(): void
    {
        $this->project = new ScaffoldProject();
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    /**
     * @throws JsonException
     */
    private function inspect(string $script, int $timeoutSeconds = AppInspection::TIMEOUT_SECONDS): ToolResult
    {
        return new AppInspection($this->project->root, [PHP_BINARY, '-r', $script], $timeoutSeconds)->run();
    }

    /**
     * @return array<string, mixed>
     * @throws JsonException
     */
    private static function failure(ToolResult $result): array
    {
        self::assertTrue($result->isError);
        self::assertNotNull($result->structuredContent);
        self::assertSame(json_decode($result->text, true, flags: JSON_THROW_ON_ERROR), $result->structuredContent);

        return $result->structuredContent;
    }

    /**
     * The text is the command's own output, byte for byte, and the
     * structured copy keeps an empty object an object.
     *
     * @throws JsonException
     */
    public function test_a_zero_exit_with_a_json_object_is_the_result_verbatim(): void
    {
        $output = "{\n    \"formatVersion\": 1,\n    \"plugins\": {}\n}\n";

        $result = $this->inspect('echo ' . var_export($output, true) . ';');

        self::assertFalse($result->isError);
        self::assertSame($output, $result->text);
        self::assertSame('{"formatVersion":1,"plugins":{}}', json_encode((object) $result->structuredContent, JSON_THROW_ON_ERROR));
    }

    /**
     * @throws JsonException
     */
    public function test_the_child_runs_in_the_project_root_with_app_env_alone(): void
    {
        $result = $this->inspect('echo json_encode(["cwd" => getcwd(), "env" => getenv()]);');

        self::assertFalse($result->isError);
        self::assertSame(
            ['cwd' => realpath($this->project->root), 'env' => ['APP_ENV' => 'development']],
            json_decode($result->text, true, flags: JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @throws JsonException
     */
    public function test_a_non_zero_exit_is_an_error_carrying_the_exit_code_and_stderr(): void
    {
        $document = self::failure($this->inspect('echo "{}"; fwrite(STDERR, "Discovery failed."); exit(3);'));

        self::assertSame([
            'status' => 'error',
            'code' => 'app_inspect_failed',
            'exitCode' => 3,
            'stderr' => 'Discovery failed.',
            'stderrTruncated' => false,
        ], $document);
    }

    /**
     * @throws JsonException
     */
    public function test_output_that_is_not_a_json_object_is_an_error(): void
    {
        $document = self::failure($this->inspect('echo "[1]";'));

        self::assertSame('app_inspect_invalid_output', $document['code']);
        self::assertSame(0, $document['exitCode']);
    }

    /**
     * @throws JsonException
     */
    public function test_a_child_past_the_deadline_is_killed_and_reported(): void
    {
        $started = hrtime(true);
        $document = self::failure($this->inspect('sleep(20);', timeoutSeconds: 1));

        self::assertSame('app_inspect_timeout', $document['code']);
        self::assertNull($document['exitCode']);
        self::assertLessThan(10_000_000_000, hrtime(true) - $started);
    }

    /**
     * @throws JsonException
     */
    public function test_stdout_past_the_cap_kills_the_child_and_is_reported(): void
    {
        $document = self::failure($this->inspect(
            'echo str_repeat("x", ' . (AppInspection::MAX_STDOUT_BYTES + 1) . '); sleep(20);',
        ));

        self::assertSame('app_inspect_oversize', $document['code']);
    }

    /**
     * The rest of a long stderr is drained rather than left to fill the
     * pipe, so the child still exits and its code is reported.
     *
     * @throws JsonException
     */
    public function test_stderr_is_bounded_and_marked_truncated(): void
    {
        $document = self::failure($this->inspect(
            'fwrite(STDERR, str_repeat("e", ' . (4 * AppInspection::MAX_STDERR_BYTES) . ')); exit(1);',
        ));

        self::assertSame(1, $document['exitCode']);
        self::assertSame(str_repeat('e', AppInspection::MAX_STDERR_BYTES), $document['stderr']);
        self::assertTrue($document['stderrTruncated']);
    }

    /**
     * @throws JsonException
     */
    public function test_stderr_that_is_not_utf8_is_reported_with_replacement_characters(): void
    {
        $document = self::failure($this->inspect('fwrite(STDERR, "bad \xff byte"); exit(1);'));

        self::assertSame("bad \u{FFFD} byte", $document['stderr']);
    }
}
