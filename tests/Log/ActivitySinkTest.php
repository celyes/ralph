<?php

declare(strict_types=1);

namespace Celyes\RalphPhp\Tests\Log;

use Celyes\RalphPhp\Console\ColourChoice;
use Celyes\RalphPhp\Console\Verbosity;
use Celyes\RalphPhp\Log\Activity;
use Celyes\RalphPhp\Log\ActivitySink;
use Celyes\RalphPhp\Log\OutputStream;
use Celyes\RalphPhp\Tests\Support\CapturingOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a quiet run is shown of the session itself.
 *
 * The third of the three sinks a terminal is made of
 * ({@see \Celyes\RalphPhp\Log\AttemptLog}), and the one a user watching a loop
 * work on their checkout actually reads. {@see TerminalSinkTest} covers the
 * verbose account and {@see ProgressSinkTest} the heartbeat that stands in for
 * one; what has to be shown here is that a quiet run can follow the work — the
 * thinking, the commands, the agent's own words — without being handed the
 * transcript it asked not to have.
 */
#[CoversClass(ActivitySink::class)]
#[CoversClass(Activity::class)]
final class ActivitySinkTest extends TestCase
{
    private CapturingOutput $terminal;

    protected function setUp(): void
    {
        $this->terminal = new CapturingOutput();
    }

    /**
     * The fact first and without the words: a watcher is asking whether
     * anything is happening at all, and that answer should not wait for the
     * paragraph.
     */
    #[Test]
    public function thinking_is_reported_as_the_fact_that_it_is_happening(): void
    {
        $this->sink()->activity(Activity::thinking());

        self::assertStringContainsString('thinking', $this->terminal->standardOutput());
    }

    /**
     * And then the reasoning itself, which is good to see.
     */
    #[Test]
    public function the_reasoning_is_shown_when_the_words_arrive(): void
    {
        $this->sink()->activity(Activity::thinking("Which file declares the filter?\nThe request names it."));

        $output = $this->terminal->standardOutput();

        self::assertStringContainsString('Which file declares the filter?', $output);
        self::assertStringContainsString('The request names it.', $output);
    }

    /**
     * Quietly, though. The reasoning is not what a reader is waiting for, so it
     * is the lightest thing on the screen and the answer is the brightest
     * ({@see \Celyes\RalphPhp\Console\Style::reasoning()}).
     */
    #[Test]
    public function the_reasoning_is_lighter_than_the_answer(): void
    {
        $terminal = new CapturingOutput();
        $terminal->output()->useColour(ColourChoice::Always);

        $sink = new ActivitySink($terminal->output());

        $sink->activity(Activity::thinking('Which file declares the filter?'));
        $sink->activity(Activity::response('The filter is declared in the request.'));

        $output = $terminal->standardOutput();

        $thought = self::sequenceBefore('Which file', $output);
        $answer = self::sequenceBefore('The filter is declared', $output);

        self::assertNotSame($thought, $answer);
        self::assertNotSame('', $thought, 'the reasoning is styled rather than left as it came');
        self::assertNotSame('', $answer, 'and so is the answer');
    }

    /**
     * A model can reason for a page at a time, and a quiet run is not the place
     * for it: past the limit the paragraph says there was more. The session's
     * own stream is in the attempt's log in full either way.
     */
    #[Test]
    public function a_very_long_block_of_reasoning_is_cut_short(): void
    {
        $this->sink()->activity(Activity::thinking(implode("\n", array_fill(0, 40, 'weighing it up'))));

        $lines = explode("\n", trim($this->terminal->standardOutput()));

        self::assertLessThan(20, count($lines));
        self::assertStringContainsString('…', end($lines));
    }

    /**
     * The agent's own message, which is the part a reader is waiting for.
     */
    #[Test]
    public function a_response_is_shown_in_the_agents_own_words(): void
    {
        $this->sink()->activity(Activity::response("I'll read the filter first."));

        self::assertStringContainsString("I'll read the filter first.", $this->terminal->standardOutput());
    }

    /**
     * A message is a thing said rather than a step in something being said, so
     * what follows it starts clear of it (PROJECT.md section K, item 3).
     */
    #[Test]
    public function a_blank_line_follows_each_response(): void
    {
        $sink = $this->sink();

        $sink->activity(Activity::response('Done reading.'));
        $sink->activity(Activity::toolCall('Read', 'src/Import.php'));

        self::assertStringContainsString("Done reading.\n\n", $this->terminal->standardOutput());
    }

    /**
     * Owed rather than written, so an attempt whose last activity was a
     * message does not pay for a blank line nothing follows
     * ({@see \Celyes\RalphPhp\Console\Output::separate()}).
     */
    #[Test]
    public function the_blank_line_after_the_last_response_is_not_written_twice(): void
    {
        $sink = $this->sink();

        $sink->activity(Activity::response('All done.'));
        $this->terminal->output()->finishLine();

        self::assertStringEndsWith("All done.\n\n", $this->terminal->standardOutput());
    }

    /**
     * A message of several lines keeps its own shape: it is the agent talking,
     * and re-flowing it would leave a reader wondering which part is the
     * package's.
     */
    #[Test]
    public function a_response_keeps_the_lines_the_agent_wrote(): void
    {
        $this->sink()->activity(Activity::response("First, the filter.\n\nThen the request."));

        $output = $this->terminal->standardOutput();

        self::assertStringContainsString('First, the filter.', $output);
        self::assertStringContainsString('Then the request.', $output);
        self::assertStringContainsString("First, the filter.\n\n  Then the request.", $output);
    }

    /**
     * What a reader is scanning the output for: a command runs a program in the
     * user's repository, and a box is what makes it findable in the scrollback
     * without reading the prose around it.
     */
    #[Test]
    public function a_command_is_drawn_in_a_box(): void
    {
        $this->sink()->activity(Activity::command('Bash', 'make test'));

        $output = $this->terminal->standardOutput();

        self::assertStringContainsString('make test', $output);
        self::assertStringContainsString('╭', $output);
        self::assertStringContainsString('╰', $output);
        self::assertStringContainsString('│', $output);
    }

    /**
     * Named on the rim, so a reader knows what is running the command without
     * a second line to say so.
     */
    #[Test]
    public function the_box_names_the_tool_running_the_command(): void
    {
        $this->sink()->activity(Activity::command('Bash', 'php artisan migrate'));

        self::assertStringContainsString('Bash', $this->terminal->standardOutput());
    }

    /**
     * A box whose lines are different lengths is a broken box. Every line of
     * one is the same width, whatever the command did.
     */
    #[Test]
    public function the_box_is_square(): void
    {
        $this->sink()->activity(Activity::command('Bash', "cd src\nvendor/bin/pint --dirty"));

        $widths = [];

        // Trailing newlines only: trimming the whole output would take the
        // indent off the first line and measure a box this sink never drew.
        foreach (explode("\n", rtrim($this->terminal->standardOutput(), "\n")) as $line) {
            $widths[] = mb_strlen($line);
        }

        self::assertCount(4, $widths, 'a two-line command is a top, two lines and a bottom');
        self::assertCount(1, array_unique($widths), 'every line of a box is the same width');
    }

    /**
     * A command longer than the box is wrapped into it rather than hanging out
     * of it: a long word in a command is a path or a URL, and a box with one
     * line sticking out reads as a broken box rather than as a long path.
     */
    #[Test]
    public function a_long_command_is_wrapped_inside_the_box(): void
    {
        $this->sink()->activity(Activity::command('Bash', str_repeat('a', 200)));

        $lines = explode("\n", rtrim($this->terminal->standardOutput(), "\n"));
        $widths = array_map(static fn (string $line): int => mb_strlen($line), $lines);

        self::assertGreaterThan(3, count($lines), 'a 200-character command does not fit on one line');
        self::assertCount(1, array_unique($widths), 'every line of a box is the same width');
    }

    /**
     * And every other call gets the same box, for the same reason: a read, an
     * edit and a command are all the agent's work on the user's checkout, and
     * one shape for all of them is what a reader can skim without having
     * learned two.
     */
    #[Test]
    public function a_tool_call_is_drawn_in_the_same_box(): void
    {
        $this->sink()->activity(Activity::toolCall('Read', 'src/app/Filters/OrderFilter.php'));

        $lines = explode("\n", rtrim($this->terminal->standardOutput(), "\n"));
        $widths = array_map(static fn (string $line): int => mb_strlen($line), $lines);

        self::assertStringContainsString('Read', $lines[0]);
        self::assertStringContainsString('╭', $lines[0]);
        self::assertStringContainsString('src/app/Filters/OrderFilter.php', $lines[1]);
        self::assertStringContainsString('╰', end($lines));

        self::assertCount(3, $lines, 'a subject is a top, one line and a bottom');
        self::assertCount(1, array_unique($widths), 'every line of a box is the same width');
    }

    /**
     * A subject is already an excerpt of what the tool named, and which file is
     * all a reader wants off it — so it is cut to the box rather than wrapped
     * into it, where a command is wrapped whole because a command is read
     * before it runs.
     */
    #[Test]
    public function a_long_subject_is_cut_to_the_box_rather_than_wrapped(): void
    {
        $this->sink()->activity(Activity::toolCall('Read', 'src/' . str_repeat('a', 200) . '.php'));

        $lines = explode("\n", rtrim($this->terminal->standardOutput(), "\n"));
        $widths = array_map(static fn (string $line): int => mb_strlen($line), $lines);

        self::assertCount(3, $lines, 'however long the path was');
        self::assertStringContainsString('…', $lines[1]);
        self::assertCount(1, array_unique($widths), 'every line of a box is the same width');
    }

    /**
     * A call whose tool named no subject is the rim and nothing else: a box
     * with an empty line in it reads as a box that failed to draw.
     */
    #[Test]
    public function a_call_with_nothing_to_say_is_an_empty_box(): void
    {
        $this->sink()->activity(Activity::toolCall('TodoWrite', ''));

        $lines = explode("\n", rtrim($this->terminal->standardOutput(), "\n"));

        self::assertCount(2, $lines);
        self::assertStringContainsString('TodoWrite', $lines[0]);
    }

    /**
     * And a result is one line under it, which is what says whether the call
     * worked.
     */
    #[Test]
    public function a_result_is_shown_under_the_call_it_answers(): void
    {
        $sink = $this->sink();

        $sink->activity(Activity::toolCall('Read', 'src/Import.php'));
        $sink->activity(Activity::toolResult('1→<?php declare(strict_types=1);'));

        self::assertStringContainsString('1→<?php', $this->terminal->standardOutput());
    }

    /**
     * What a call came back with is the answer to the question a reader is
     * following the session with, so the glyph tying it to its call is dimmed
     * and the text is not.
     */
    #[Test]
    public function a_results_own_text_is_brighter_than_the_glyph_before_it(): void
    {
        $terminal = new CapturingOutput();
        $terminal->output()->useColour(ColourChoice::Always);

        (new ActivitySink($terminal->output()))->activity(Activity::toolResult('PASS  OrderFilterTest'));

        $output = $terminal->standardOutput();

        self::assertStringContainsString('⎿', $output);
        self::assertStringContainsString('⎿ PASS  OrderFilterTest', self::withoutSequences($output));
        self::assertNotSame(
            self::sequenceBefore('⎿', $output),
            self::sequenceBefore('PASS', $output),
            'the glyph is scaffolding and the text is the answer',
        );
    }

    /**
     * An edit says which file in its own box and what happened to it here: the
     * lines that went and the lines that came, which is the one presentation of
     * a change every reader already knows.
     *
     * The change alone, so that the box the call before it draws cannot be
     * mistaken for one drawn round the code.
     */
    #[Test]
    public function a_change_is_shown_as_the_lines_that_went_and_came(): void
    {
        $this->sink()->activity(Activity::change(
            'src/app/Filters/OrderFilter.php',
            "-         return \$query->where('status', \$status);\n+         return \$query->whereIn('status', \$status);",
        ));

        $output = $this->terminal->standardOutput();

        self::assertStringContainsString("-         return \$query->where('status', \$status);", $output);
        self::assertStringContainsString("+         return \$query->whereIn('status', \$status);", $output);

        // Marked down the left rather than boxed: code padded to a box's width
        // is code that no longer lines up.
        self::assertStringContainsString('│', $output);
        self::assertStringNotContainsString('╭', $output);
        self::assertStringNotContainsString('╰', $output);
    }

    /**
     * The two halves read differently before a word of either has been read.
     */
    #[Test]
    public function the_two_halves_of_a_change_are_coloured_apart(): void
    {
        $terminal = new CapturingOutput();
        $terminal->output()->useColour(ColourChoice::Always);

        (new ActivitySink($terminal->output()))->activity(Activity::change(
            'src/Import.php',
            "- private int \$tries = 1;\n+ private int \$tries = 3;",
        ));

        $output = $terminal->standardOutput();

        self::assertNotSame(
            self::sequenceBefore('$tries = 1;', $output),
            self::sequenceBefore('$tries = 3;', $output),
        );
    }

    /**
     * How the session ended, and something that went wrong in it: both are
     * worth a line, and neither decides anything about the attempt.
     */
    #[Test]
    public function the_outcome_and_the_problems_are_shown(): void
    {
        $sink = $this->sink();

        $sink->activity(Activity::outcome('done · 7 turns · 42.1s'));
        $sink->activity(Activity::problem('api error: overloaded · retry 1/3'));

        $output = $this->terminal->standardOutput();

        self::assertStringContainsString('done · 7 turns · 42.1s', $output);
        self::assertStringContainsString('api error: overloaded', $output);
    }

    /**
     * The whole feed is already on a verbose terminal, rendered by the adapter
     * that knows the format, so a curated second telling of it would be the
     * session twice over.
     */
    #[Test]
    public function a_verbose_run_is_told_none_of_it(): void
    {
        $terminal = new CapturingOutput(Verbosity::Verbose);
        $sink = new ActivitySink($terminal->output());

        $sink->activity(Activity::thinking());
        $sink->activity(Activity::response('Reading the filter.'));
        $sink->activity(Activity::command('Bash', 'make test'));

        self::assertSame('', $terminal->standardOutput());
    }

    /**
     * A worker's bytes are not this sink's business — they are
     * {@see \Celyes\RalphPhp\Log\TerminalSink}'s when a run asked for them and
     * the log file's always — and neither are the package's own notes.
     */
    #[Test]
    public function bytes_and_notes_are_left_to_the_sinks_they_belong_to(): void
    {
        $sink = $this->sink();

        $sink->write(OutputStream::Standard, "{\"type\":\"assistant\"}\n");
        $sink->write(OutputStream::Error, "warning: retrying\n");
        $sink->note('workspace /home/user/project');
        $sink->close();

        self::assertSame('', $this->terminal->standardOutput());
        self::assertSame('', $this->terminal->errorOutput());
    }

    private function sink(): ActivitySink
    {
        return new ActivitySink($this->terminal->output());
    }

    /**
     * The styling in force where the given text begins.
     *
     * What a case about weight is actually asking: not which colour a line is,
     * but whether two things a reader should tell apart were written in the same
     * one. The last sequence opened before the text is the one it is wearing,
     * since every one of them is closed by a reset ({@see Style}).
     */
    private static function sequenceBefore(string $needle, string $output): string
    {
        $at = mb_strpos($output, $needle);

        self::assertNotFalse($at, sprintf('%s is not in the output at all', $needle));

        preg_match_all('/\033\[[0-9;]*m/', mb_substr($output, 0, $at), $matches);

        return $matches[0] === [] ? '' : (string) end($matches[0]);
    }

    private static function withoutSequences(string $text): string
    {
        return (string) preg_replace('/\033\[[0-9;]*m/', '', $text);
    }
}
