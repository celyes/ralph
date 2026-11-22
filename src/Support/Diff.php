<?php

declare(strict_types=1);

namespace Celyes\RalphPhp\Support;

/**
 * The code a tool call is about to change, as the lines of a diff.
 *
 * An agent working on a checkout spends most of its session editing files, and
 * an edit reported as `⏺ Edit(src/Import.php)` says which file and nothing
 * about what happened to it. What a person watching the loop wants there is the
 * same thing they would want in a review: the line that went and the line that
 * came. So the call's own input is read back into the two halves of a diff,
 * which is the one presentation of a change every reader already knows.
 *
 * **Shape, not tool name.** Nothing here asks what the tool was called. A call
 * carrying an `old_string` and a `new_string` is replacing text in a file
 * whatever its tool is named, a call carrying `edits` is doing it several times
 * over, and a call carrying `content` for a path is writing a file; a project
 * pointing an adapter at a CLI whose tools are named differently gets the same
 * reading. A call whose input holds none of those shapes has no diff, which is
 * most calls.
 *
 * **Plain text, prefixed and bounded.** Each line is returned as `- ` or `+ `
 * and the code as it was written, with its own indentation left alone — code
 * re-flowed or trimmed is code a reader cannot compare. Long lines are cut and
 * a long change is cut short with an ellipsis: this is a rendering for somebody
 * watching, and the whole input is in the attempt's log either way. No colour
 * and no glyphs, for the reason {@see \Celyes\RalphPhp\Log\Activity} gives —
 * where a line is coloured is where its terminal is known.
 */
final class Diff
{
    /**
     * How many lines of a change are shown.
     *
     * A replacement is usually a handful of lines, and a file being written for
     * the first time is occasionally hundreds. Past this the diff says there was
     * more rather than becoming the flood of output a quiet run is trying not to
     * be.
     */
    public const int LINES = 16;

    /**
     * How wide a line of code is shown.
     *
     * Wide enough for a realistic line of PHP under the indent the run's output
     * carries, and narrow enough that one line of code stays one line on the
     * terminal: a diff that wraps is a diff whose `-` and `+` no longer line up.
     */
    public const int WIDTH = 100;

    /**
     * The fields a call names the text it is replacing with.
     *
     * In pairs, old before new, so a tool that uses either vocabulary is read
     * the same way.
     *
     * @var list<array{string, string}>
     */
    private const array REPLACEMENTS = [
        ['old_string', 'new_string'],
        ['old_source', 'new_source'],
        ['old_text', 'new_text'],
    ];

    /**
     * The fields a call names the file it is changing with.
     *
     * Only used to tell a file being written from a tool that happens to carry
     * some other `content`.
     *
     * @var list<string>
     */
    private const array PATHS = ['file_path', 'notebook_path', 'path'];

    /**
     * The change a tool call's input describes, or no lines when it describes
     * none.
     *
     * @param array<string, mixed> $input the call's input, as the agent sent it
     *
     * @return list<string> each line prefixed with `- `, `+ `, or the ellipsis
     *         that stands for the lines left out
     */
    public static function of(array $input, int $limit = self::LINES, int $width = self::WIDTH): array
    {
        $lines = [];

        foreach (self::hunks($input) as [$before, $after]) {
            foreach (self::split($before) as $line) {
                $lines[] = self::line('- ', $line, $width);
            }

            foreach (self::split($after) as $line) {
                $lines[] = self::line('+ ', $line, $width);
            }
        }

        if (count($lines) > max($limit, 0)) {
            return [...array_slice($lines, 0, max($limit, 0)), '…'];
        }

        return $lines;
    }

    /**
     * The before-and-after pairs a call's input holds, in the order it made
     * them.
     *
     * One pair for a replacement, one per edit for a call that batches them,
     * and one with an empty half for a file being written whole.
     *
     * @param array<string, mixed> $input
     *
     * @return list<array{string, string}>
     */
    private static function hunks(array $input): array
    {
        $replacement = self::replacement($input);

        if ($replacement !== null) {
            return [$replacement];
        }

        $hunks = [];

        /** @var mixed $edits */
        $edits = $input['edits'] ?? null;

        if (is_array($edits)) {
            foreach ($edits as $edit) {
                if (!is_array($edit)) {
                    continue;
                }

                /** @var array<string, mixed> $edit */
                $hunk = self::replacement($edit);

                if ($hunk !== null) {
                    $hunks[] = $hunk;
                }
            }
        }

        if ($hunks !== []) {
            return $hunks;
        }

        $written = self::written($input);

        return $written === null ? [] : [['', $written]];
    }

    /**
     * One before-and-after pair, or null when this input is not one.
     *
     * A pair whose halves are the same text is not a change, and a reader shown
     * one would be looking for the difference between two identical lines.
     *
     * @param array<string, mixed> $input
     *
     * @return array{string, string}|null
     */
    private static function replacement(array $input): ?array
    {
        foreach (self::REPLACEMENTS as [$old, $new]) {
            /** @var mixed $before */
            $before = $input[$old] ?? null;
            /** @var mixed $after */
            $after = $input[$new] ?? null;

            if (!is_string($before) || !is_string($after)) {
                continue;
            }

            if ($before === $after || ($before === '' && $after === '')) {
                return null;
            }

            return [$before, $after];
        }

        return null;
    }

    /**
     * The contents of a file being written, or null when the call is not
     * writing one.
     *
     * The path is what makes this a file rather than a tool with a `content`
     * field of its own: a call that names neither is not something to draw a
     * diff of.
     *
     * @param array<string, mixed> $input
     */
    private static function written(array $input): ?string
    {
        /** @var mixed $content */
        $content = $input['content'] ?? null;

        if (!is_string($content) || $content === '') {
            return null;
        }

        foreach (self::PATHS as $field) {
            $path = $input[$field] ?? null;

            if (is_string($path) && trim($path) !== '') {
                return $content;
            }
        }

        return null;
    }

    /**
     * One side of a hunk, as its own lines.
     *
     * An empty side has no lines at all — not one empty one — so that a file
     * being written shows additions only. The final newline a block of code
     * usually ends with is not an empty last line either.
     *
     * @return list<string>
     */
    private static function split(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];

        if ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        return $lines;
    }

    /**
     * One line of the diff: its marker, and the code as it was written.
     *
     * The code's own indentation is kept and only the end of a long line is cut,
     * because the indentation is part of what a reader is comparing. Trailing
     * whitespace goes: it is invisible, it would pad the line out of the width
     * it was cut to, and a blank line of code is then its marker alone rather
     * than a marker and a space nobody can see.
     */
    private static function line(string $marker, string $code, int $width): string
    {
        $code = rtrim($code);

        if (mb_strlen($code) > $width) {
            $code = mb_substr($code, 0, max($width - 1, 0)) . '…';
        }

        return rtrim($marker . $code);
    }

    private function __construct()
    {
    }
}
