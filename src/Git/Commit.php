<?php

declare(strict_types=1);

namespace Celyes\RalphPhp\Git;

use InvalidArgumentException;

/**
 * What committing a task's changes actually did.
 *
 * Two outcomes, and they are not symmetrical.
 *
 *  - **Made.** There is a commit, and this holds its SHA, its subject and the
 *    paths that went into it — the staged diff summary PROJECT.md section F,
 *    item 6 asked for, which is what makes "the run committed something" a
 *    reviewable claim rather than a reassuring one.
 *  - **Not made**, with a {@see CommitRefusal} saying which of the four reasons
 *    it was, and — where Git itself refused — what Git said.
 *
 * Returned rather than raised, in every case. A commit is made after a task's
 * checks have passed, its row has been completed and its box has been ticked, so
 * nothing this discovers is a reason to withdraw any of that: the work is
 * verified and in the working tree whatever Git decided, which is exactly where
 * it would have been with the setting off. What a refusal costs is a commit, and
 * a line in the run's output saying so.
 */
final class Commit
{
    /**
     * @param list<string> $paths the staged paths, relative to the project, in
     *        Git's own order
     */
    private function __construct(
        private readonly ?string $sha,
        private readonly ?string $subject,
        private readonly array $paths,
        private readonly ?CommitRefusal $refusal,
        private readonly ?string $detail,
    ) {
    }

    /**
     * A commit was made.
     *
     * @param string $sha the commit as `git rev-parse HEAD` reported it
     * @param list<string> $paths what was staged into it; never empty, since a
     *        commit with nothing in it is {@see self::nothingToCommit()}
     *
     * @throws InvalidArgumentException when nothing was staged, which would mean
     *         an empty commit had been made and recorded as an ordinary one
     */
    public static function made(string $sha, string $subject, array $paths): self
    {
        if ($paths === []) {
            throw new InvalidArgumentException(
                'A commit names what went into it; nothing was staged, which is a no-change outcome.',
            );
        }

        return new self($sha, $subject, $paths, null, null);
    }

    /**
     * No commit was made, for one of the two ordinary reasons.
     */
    public static function none(CommitRefusal $refusal): self
    {
        return new self(null, null, [], $refusal, null);
    }

    /**
     * Git refused, and this is what it said.
     *
     * @param string $detail Git's own first line of complaint, which is what
     *        names the fix: an unconfigured identity, a hook, a locked index
     */
    public static function refused(string $detail): self
    {
        return new self(null, null, [], CommitRefusal::Refused, $detail);
    }

    /**
     * The commit, or null when none was made.
     */
    public function sha(): ?string
    {
        return $this->sha;
    }

    /**
     * The first seven characters of the SHA, as Git abbreviates it.
     */
    public function shortSha(): ?string
    {
        return $this->sha === null ? null : substr($this->sha, 0, 7);
    }

    /**
     * The commit's subject line, or null when none was made.
     */
    public function subject(): ?string
    {
        return $this->subject;
    }

    /**
     * The paths that went into it.
     *
     * @return list<string>
     */
    public function paths(): array
    {
        return $this->paths;
    }

    /**
     * Whether a commit was made.
     */
    public function wasMade(): bool
    {
        return $this->sha !== null;
    }

    /**
     * Why no commit was made, or null when one was.
     */
    public function refusal(): ?CommitRefusal
    {
        return $this->refusal;
    }

    /**
     * What Git said, for a refusal that came from Git.
     */
    public function detail(): ?string
    {
        return $this->detail;
    }

    /**
     * Whether this outcome is worth a line on the terminal.
     *
     * A commit always is: it is a change to the project's history, and a package
     * that made one silently would be the package a user cannot account for. A
     * refusal is worth one only when the project asked for a commit and did not
     * get one ({@see CommitRefusal::isWorthReporting()}).
     */
    public function isWorthReporting(): bool
    {
        return $this->wasMade() || ($this->refusal?->isWorthReporting() ?? false);
    }

    /**
     * One line for the run's output and the attempt's log.
     */
    public function describe(): string
    {
        if ($this->wasMade()) {
            return sprintf(
                'committed %s as %s — %s',
                $this->files(count($this->paths)),
                (string) $this->shortSha(),
                (string) $this->subject,
            );
        }

        if ($this->detail !== null) {
            return sprintf('not committed: %s — %s', $this->refusal?->describe() ?? 'no commit', $this->detail);
        }

        return 'not committed: ' . ($this->refusal?->describe() ?? 'no commit was made');
    }

    /**
     * What a user can do about a commit that was not made.
     *
     * Only the refusal that came from Git has anything to act on. The other
     * three are the package behaving as configured, and advice about them would
     * read as a problem where there is none.
     *
     * @return list<string>
     */
    public function hints(): array
    {
        if ($this->refusal !== CommitRefusal::Refused) {
            return [];
        }

        return [
            'The task is verified, checked off, and its changes are still in the checkout — staged, '
                . 'where the staging got that far: nothing was lost, and committing them yourself is '
                . 'all that is outstanding.',
            'A commit refused for an unconfigured author identity is fixed with `git config user.name` '
                . 'and `git config user.email`.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'made' => $this->wasMade(),
            'sha' => $this->sha,
            'subject' => $this->subject,
            'paths' => $this->paths,
            'refusal' => $this->refusal?->value,
            'detail' => $this->detail,
        ];
    }

    /**
     * "1 file", "3 files".
     */
    private function files(int $count): string
    {
        return sprintf('%d file%s', $count, $count === 1 ? '' : 's');
    }
}
