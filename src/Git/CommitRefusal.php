<?php

declare(strict_types=1);

namespace Celyes\RalphPhp\Git;

/**
 * Why a task's changes were not committed.
 *
 * The decision, where {@see Commit} is the event — the same split
 * {@see \Celyes\RalphPhp\Log\LogRetentionReason} draws against
 * {@see \Celyes\RalphPhp\Log\LogWipe}, and for the same reason: a commit that
 * was not wanted and a commit that could not be made are different facts, and a
 * reader told only "no commit" would not know which of the two they are looking
 * at.
 *
 * Each case is a thing a user can act on, and the wording says what to do about
 * it where there is anything to do.
 */
enum CommitRefusal: string
{
    /**
     * `git.commit_on_success` is off, which is the default.
     *
     * Not a failure and nothing to report: the work is in the working tree for
     * its owner to read and commit, which is what the package does when it is
     * not asked to do otherwise.
     */
    case Configured = 'configured';

    /**
     * The pass is not one that succeeded.
     *
     * The setting is `commit_on_success`, and this is the "on success" half held
     * as a condition rather than as a habit of the caller: a failed, blocked or
     * interrupted task leaves changes that did not pass the checks, and
     * committing those would record work as done that the package has just
     * declined to tick off.
     */
    case Unsuccessful = 'unsuccessful';

    /**
     * The task changed nothing that Git can see.
     *
     * A task already satisfied, or one whose work the agent put somewhere Git
     * ignores. No empty commit is made for it — PROJECT.md section G, item 6
     * asks for a verified no-change outcome rather than an empty commit, and the
     * ticked box and the completion record are that outcome.
     */
    case NothingToCommit = 'nothing_to_commit';

    /**
     * Git itself refused, or could not be run.
     *
     * A project that is not a repository, a `git` that is not installed, an
     * author identity that was never configured, a hook that rejected the
     * commit, an index another process holds. The work is verified, ticked and
     * still in the working tree, so every one of these costs a commit and
     * nothing else.
     */
    case Refused = 'refused';

    /**
     * One phrase for a line of output.
     */
    public function describe(): string
    {
        return match ($this) {
            self::Configured => 'git.commit_on_success is off, so the changes are left in the working tree',
            self::Unsuccessful => 'the task did not succeed, so its changes are left in the working tree',
            self::NothingToCommit => 'the task changed nothing Git can see, so there was nothing to commit',
            self::Refused => 'git refused the commit',
        };
    }

    /**
     * Whether this is worth saying on the terminal.
     *
     * The two ordinary answers are not. A project that has not asked for commits
     * is not owed a line per task saying so, and a task that is already
     * satisfied has the same account of itself as before this setting existed.
     * What is worth a line is Git having refused something the project did ask
     * for.
     */
    public function isWorthReporting(): bool
    {
        return $this === self::Refused;
    }
}
