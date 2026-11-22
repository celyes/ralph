<?php

declare(strict_types=1);

namespace Celyes\RalphPhp\Git;

use Celyes\RalphPhp\State\AgentRecord;
use Celyes\RalphPhp\Tasks\TaskGeneration;
use Celyes\RalphPhp\Verification\CheckRun;
use Celyes\RalphPhp\Verification\VerificationReport;

/**
 * The message a task's commit carries.
 *
 * `git.commit_on_success` is worth having only if the commits it makes are
 * readable a month later, which is the whole of what this class is for: the
 * commit is the one account of a run that outlives the terminal, the logs and
 * the runtime directory, and `TASK-19E0214A` alone would make `git log` a list
 * of identifiers nobody can read.
 *
 * **A subject in the project's own words.** The identifier, then the task as the
 * checklist words it, within the width Git and every tool that renders it
 * assume. A description too long for that is cut at a word rather than mid-word
 * and repeated in full on the first line of the body, so nothing a user wrote is
 * lost to a column limit.
 *
 * **A body that says what the tick rested on.** Which agent did the work, which
 * attempt earned it, and which checks passed over it — the same facts the
 * completion record holds ({@see \Celyes\RalphPhp\Run\CompletionEvidence}),
 * because a reviewer reading `git show` is asking the same question as a reviewer
 * reading that file and should not have to find the file. A run that froze no
 * checks says so: a commit that rests on the agent's own result alone must not
 * read like one a suite passed.
 *
 * **Trailers, so a program can read it too.** `Ralph-Task` and `Ralph-Run` are
 * ordinary Git trailers in the `git interpret-trailers` sense, so the task and
 * the run behind a commit can be recovered with `git log --format=%(trailers)`
 * long after the state database has been deleted — which is exactly the case
 * this setting exists for.
 *
 * Nothing here is configurable in this release. The format is one thing to read
 * and one thing to parse, and a template setting would be a second thing to get
 * wrong before the first has been used.
 */
final class CommitMessage
{
    /**
     * How wide the subject line may be.
     *
     * The 72 columns Git's own tooling assumes — `git log --oneline`, the
     * wrapping `git commit` does on a message it writes, and every review tool
     * that elides past it. A subject this package composes should not be the one
     * that needs scrolling.
     */
    public const int SUBJECT_WIDTH = 72;

    /**
     * The trailer naming the task a commit implements.
     */
    public const string TASK_TRAILER = 'Ralph-Task';

    /**
     * The trailer naming the run that made it.
     */
    public const string RUN_TRAILER = 'Ralph-Run';

    /**
     * @param list<string> $body the lines between the subject and the trailers
     * @param array<string, string> $trailers in the order they are written
     */
    private function __construct(
        private readonly string $subject,
        private readonly array $body,
        private readonly array $trailers,
    ) {
    }

    /**
     * The message for a task the checks have just passed over.
     *
     * @param string $description the task as the checklist words it
     * @param int|null $attempt which attempt within the pass earned the work,
     *        or null for a pass finished without one — a resumed finalization
     *        whose attempt rows are a run old, where the commit is still the
     *        task's and the attempt is not this run's to claim
     * @param string $runId the run as `ralph status` and `ralph logs` name it
     */
    public static function forTask(
        TaskGeneration $generation,
        string $description,
        ?int $attempt,
        AgentRecord $agent,
        ?VerificationReport $verification,
        string $runId,
    ): self {
        $description = self::oneLine($description);
        $subject = self::subjectFor($generation, $description);

        $body = [];

        // Only when the subject could not hold it. Repeating a description that
        // already fits would make every commit say the same thing twice.
        if (!str_ends_with($subject, $description)) {
            $body[] = $description;
        }

        $body[] = $attempt === null
            ? sprintf(
                'Carried out by %s, and committed by Ralph PHP because git.commit_on_success is on.',
                $agent->describe(),
            )
            : sprintf(
                'Carried out by %s on attempt %d, and committed by Ralph PHP because '
                    . 'git.commit_on_success is on.',
                $agent->describe(),
                $attempt,
            );

        $body[] = self::verificationLine($verification);

        return new self($subject, $body, [
            self::TASK_TRAILER => $generation->task()->value(),
            self::RUN_TRAILER => $runId,
        ]);
    }

    /**
     * The first line of the message.
     */
    public function subject(): string
    {
        return $this->subject;
    }

    /**
     * The whole message, as `git commit` reads it from standard input.
     */
    public function text(): string
    {
        $trailers = [];

        foreach ($this->trailers as $name => $value) {
            $trailers[] = $name . ': ' . $value;
        }

        $paragraphs = [$this->subject, ...$this->body, implode("\n", $trailers)];

        return implode("\n\n", $paragraphs) . "\n";
    }

    /**
     * `TASK-19E0214A: the task, as far as it fits`.
     *
     * The identifier first, because that is what the commit is being looked up
     * by, and it is never the part that gets cut.
     */
    private static function subjectFor(TaskGeneration $generation, string $description): string
    {
        $prefix = $generation->task()->value() . ': ';
        $room = self::SUBJECT_WIDTH - mb_strlen($prefix);

        if ($room < 1) {
            // Unreachable with the identifiers this package generates, and the
            // identifier is still what a reader needs most.
            return rtrim($prefix, ' ');
        }

        return $prefix . self::fit($description, $room);
    }

    /**
     * A description cut to fit, at a word boundary where there is one.
     *
     * The ellipsis is part of the budget, so the result is never wider than it
     * was given room for. A cut that would leave a single word is made
     * mid-word instead: a subject of one word and an ellipsis says less than a
     * truncated word does.
     */
    private static function fit(string $text, int $width): string
    {
        if (mb_strlen($text) <= $width) {
            return $text;
        }

        $cut = mb_substr($text, 0, $width - 1);
        $boundary = mb_strrpos($cut, ' ');

        if ($boundary !== false && $boundary >= (int) ($width / 2)) {
            $cut = mb_substr($cut, 0, $boundary);
        }

        return rtrim($cut) . '…';
    }

    /**
     * What the checks said, or that there were none.
     *
     * The distinction is the one PROJECT.md section G, item 2 turns on and the
     * completion record makes in the same words: a commit nothing was verified
     * against rests on the agent's own reported result, and a reader of `git
     * show` is owed that before they take the commit for a verified one.
     */
    private static function verificationLine(?VerificationReport $verification): string
    {
        if ($verification === null) {
            return 'The checks behind this task are the ones its own pass recorded; this commit was '
                . 'made when the task was finalised.';
        }

        if ($verification->verifiedNothing()) {
            return 'No verification command ran: this run froze an empty "checks" set, so what the '
                . 'work rests on is the agent\'s own reported result. Read the diff.';
        }

        return sprintf(
            'Verified by the package, not by the agent: %s (%s).',
            $verification->describe(),
            implode(', ', array_map(
                static fn (CheckRun $run): string => $run->name(),
                $verification->runs(),
            )),
        );
    }

    /**
     * A description as one line of a commit subject.
     *
     * A checklist item is a single Markdown line, so this is a guard rather than
     * a transformation: a newline or a tab in a subject would make `git log`
     * render a message this package did not compose.
     */
    private static function oneLine(string $text): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', $text);

        return trim($collapsed ?? $text);
    }
}
