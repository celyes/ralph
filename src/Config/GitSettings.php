<?php

declare(strict_types=1);

namespace Celyes\RalphPhp\Config;

/**
 * The `git` section: whether a task that succeeded is committed for you.
 *
 * One setting, and it is on:
 *
 * ```json
 * {"git": {"commit_on_success": false}}
 * ```
 *
 * **What it is for.** Under PROJECT.md section K, item 1 a task is implemented
 * in the user's own checkout and the checks run against it there, on the branch
 * they already had checked out. What a run does with the result is this
 * setting's question, and the answer suits the run that is left alone: ten tasks
 * worked through in one evening would otherwise leave ten tasks' worth of edits
 * in one undifferentiated diff, and the question a reviewer arrives with the
 * next morning — *which of these changes belongs to which task?* — could no
 * longer be answered from the repository. One commit per task, named after the
 * task, answers it in the only place that survives the run.
 *
 * **Turning it off** leaves every change in the working tree instead, which is
 * what a project wants when a person reads the work before any of it is
 * recorded: the one outward claim the package makes is then a ticked box, and
 * `git diff` is the whole of the review surface. Either way nothing is branched
 * and nothing is pushed.
 *
 * **What it does not change.** It is not a condition on completing a task. The
 * commit is made after the checks have passed, the pass's row is completed and
 * the box is ticked, and a commit that cannot be made is reported and changes
 * nothing about any of them ({@see \Celyes\RalphPhp\Git\Committer}). A task is
 * earned by its checks, as it has always been; what this setting decides is
 * whether the package writes the result down in Git as well.
 *
 * **Why a section rather than a flag on something else.** Committing is neither
 * a limit nor a question about logs, and the name is the one the section used to
 * have: a project configured for an earlier release of this package already
 * writes `git` for exactly this kind of setting. The section is also where a
 * later release would put a second one — a push, a message template, a signing
 * key — and one named section is where everything downstream already looks.
 */
final class GitSettings
{
    public function __construct(
        private readonly bool $commitOnSuccess = Defaults::COMMIT_ON_SUCCESS,
    ) {
    }

    public static function fromRaw(RawConfiguration $raw): self
    {
        $raw->rejectUnknownKeys(['commit_on_success']);

        return new self($raw->bool('commit_on_success', Defaults::COMMIT_ON_SUCCESS));
    }

    /**
     * Whether a task's changes are committed once its completion is durable.
     */
    public function commitsOnSuccess(): bool
    {
        return $this->commitOnSuccess;
    }

    /**
     * Whether every change a run makes is left in the working tree, which a
     * project asks for by turning the setting off.
     *
     * The same answer as {@see self::commitsOnSuccess()} read the other way
     * round, so that a caller explaining what it did not do — a completion
     * record saying where the work is, a committer saying why it made no commit
     * — says what it means rather than negating a verb.
     */
    public function leavesChangesUncommitted(): bool
    {
        return !$this->commitOnSuccess;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'commit_on_success' => $this->commitOnSuccess,
        ];
    }
}
