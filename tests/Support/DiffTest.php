<?php

declare(strict_types=1);

namespace Celyes\RalphPhp\Tests\Support;

use Celyes\RalphPhp\Support\Diff;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The code a tool call is changing, read back off the call.
 *
 * Two properties carry the risk. **A call that is not changing code has no
 * diff**, because the alternative is a session whose every search and every
 * file read is followed by a block of nonsense; the input is a model's, so the
 * reading has to be sure rather than hopeful. And **code is shown as it was
 * written** — its own indentation, its own line breaks — because a `-` and a `+`
 * a reader cannot line up is worse than no diff at all.
 */
#[CoversClass(Diff::class)]
final class DiffTest extends TestCase
{
    /**
     * The ordinary edit: one line out, one line in.
     */
    #[Test]
    public function a_replacement_is_the_line_that_went_and_the_line_that_came(): void
    {
        $lines = Diff::of([
            'file_path' => 'src/app/Filters/OrderFilter.php',
            'old_string' => "        return \$query->where('status', \$status);",
            'new_string' => "        return \$query->whereIn('status', Arr::wrap(\$status));",
        ]);

        self::assertSame(
            [
                "-         return \$query->where('status', \$status);",
                "+         return \$query->whereIn('status', Arr::wrap(\$status));",
            ],
            $lines,
        );
    }

    /**
     * The indentation is part of what is being compared, so it survives: a diff
     * whose lines have been trimmed cannot be read as a diff.
     */
    #[Test]
    public function the_codes_own_indentation_is_kept(): void
    {
        $lines = Diff::of([
            'file_path' => 'src/Import.php',
            'old_string' => "    private int \$tries = 1;",
            'new_string' => "    private int \$tries = 3;",
        ]);

        self::assertSame('-     private int $tries = 1;', $lines[0]);
        self::assertSame('+     private int $tries = 3;', $lines[1]);
    }

    /**
     * A multi-line replacement keeps the breaks the agent wrote, in order:
     * removals first, then what replaces them.
     */
    #[Test]
    public function a_multi_line_replacement_keeps_its_own_lines(): void
    {
        $lines = Diff::of([
            'file_path' => 'src/Import.php',
            'old_string' => "if (\$order === null) {\n    return;\n}",
            'new_string' => "if (\$order === null) {\n    throw new MissingOrder();\n}",
        ]);

        self::assertSame(
            [
                '- if ($order === null) {',
                '-     return;',
                '- }',
                '+ if ($order === null) {',
                '+     throw new MissingOrder();',
                '+ }',
            ],
            $lines,
        );
    }

    /**
     * A call that batches edits is every edit, in the order it made them.
     */
    #[Test]
    public function a_batched_call_is_every_edit_it_makes(): void
    {
        $lines = Diff::of([
            'file_path' => 'src/Import.php',
            'edits' => [
                ['old_string' => 'first was', 'new_string' => 'first is'],
                ['old_string' => 'second was', 'new_string' => 'second is'],
            ],
        ]);

        self::assertSame(
            ['- first was', '+ first is', '- second was', '+ second is'],
            $lines,
        );
    }

    /**
     * A file being written has no before: all of it is new.
     */
    #[Test]
    public function a_file_being_written_is_additions_only(): void
    {
        $lines = Diff::of([
            'file_path' => 'src/Support/Diff.php',
            'content' => "<?php\n\ndeclare(strict_types=1);\n",
        ]);

        self::assertSame(['+ <?php', '+', '+ declare(strict_types=1);'], $lines);
    }

    /**
     * The shapes that are not a change, each of which would otherwise put a
     * block of nonsense under a perfectly ordinary call.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function callsWithNoCode(): array
    {
        return [
            'a command' => [['command' => 'make test', 'description' => 'Run the tests']],
            'a read' => [['file_path' => 'src/Import.php']],
            'a search' => [['pattern' => 'OrderFilter', 'path' => 'src']],
            'a fetch' => [['url' => 'https://example.test', 'prompt' => 'What changed?']],
            'a list of todos' => [['todos' => ['first', 'second']]],
            'content without a file' => [['content' => 'a tool that carries content of its own']],
            'a replacement that replaces nothing' => [['file_path' => 'src/Import.php', 'old_string' => 'same', 'new_string' => 'same']],
            'halves that are not text' => [['file_path' => 'src/Import.php', 'old_string' => 1, 'new_string' => 2]],
            'an empty input' => [[]],
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[Test]
    #[DataProvider('callsWithNoCode')]
    public function a_call_that_is_not_changing_code_has_no_diff(array $input): void
    {
        self::assertSame([], Diff::of($input));
    }

    /**
     * A file written for the first time can be hundreds of lines, and this is a
     * rendering for somebody watching: past the limit it says there was more.
     */
    #[Test]
    public function a_long_change_is_cut_short_and_says_so(): void
    {
        $lines = Diff::of([
            'file_path' => 'src/Import.php',
            'content' => implode("\n", array_fill(0, 40, 'a line')),
        ], limit: 4);

        self::assertSame(['+ a line', '+ a line', '+ a line', '+ a line', '…'], $lines);
    }

    /**
     * And a long line is cut rather than wrapped: one line of code is one line
     * of the diff, or the two halves stop lining up.
     */
    #[Test]
    public function a_long_line_is_cut_to_the_width(): void
    {
        $lines = Diff::of([
            'file_path' => 'src/Import.php',
            'old_string' => str_repeat('a', 300),
            'new_string' => 'short',
        ], width: 20);

        self::assertSame('- ' . str_repeat('a', 19) . '…', $lines[0]);
        self::assertSame('+ short', $lines[1]);
    }

    /**
     * A tool that names its halves differently is still replacing text: what
     * decides the reading is the shape of the input, not what the tool is
     * called.
     */
    #[Test]
    public function the_other_names_a_tool_may_use_are_read_too(): void
    {
        self::assertSame(
            ['- one', '+ two'],
            Diff::of(['notebook_path' => 'notes.ipynb', 'old_source' => 'one', 'new_source' => 'two']),
        );

        self::assertSame(
            ['- one', '+ two'],
            Diff::of(['path' => 'src/Import.php', 'old_text' => 'one', 'new_text' => 'two']),
        );
    }
}
