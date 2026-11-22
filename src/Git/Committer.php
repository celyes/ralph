<?php

declare(strict_types=1);

namespace Celyes\RalphPhp\Git;

use Celyes\RalphPhp\Config\Configuration;
use Celyes\RalphPhp\Config\GitSettings;
use Celyes\RalphPhp\Exception\ProcessException;
use Celyes\RalphPhp\Log\OutputSink;
use Celyes\RalphPhp\Process\ProcessResult;
use Celyes\RalphPhp\Process\ProcessRunner;
use Celyes\RalphPhp\State\GenerationRecord;
use Celyes\RalphPhp\State\LifecycleState;

/**
 * Commits what a successful task changed, unless the project turned that off.
 *
 * {@see GitSettings} is the switch, on by default; this is the commit it makes. It is the
 * only thing in the package that writes to Git, and it does exactly one thing:
 * stage what is in the project directory and record it as one commit, named
 * after the task that produced it ({@see CommitMessage}).
 *
 * **It commits a task that succeeded, and only that.** The pass's row must say
 * `completed`, which at the point the runner calls this means its checks have
 * passed, its row is written and the box in the user's checklist is ticked. The
 * condition is held here rather than left to the caller for the reason every
 * other end-of-pass condition is ({@see \Celyes\RalphPhp\Run\CompletionEvidence}):
 * a commit is this package's one outward claim about the project's history, and
 * it must not become reachable from a failed pass by someone reordering the code
 * above it.
 *
 * **It never fails a task.** Every refusal is a {@see Commit} and a line of
 * output. By the time this runs the work is verified, the row is completed and
 * the box is ticked, and all three are true whether or not Git cooperates: a
 * missing identity, a rejecting hook or a locked index costs the commit and
 * leaves the changes exactly where they would have been with the setting off —
 * in the working tree, for their owner to commit. Withdrawing a verified
 * completion over a `git` invocation would be the worse answer by a long way.
 *
 * **It makes no empty commit.** A task that changed nothing Git can see — one
 * already satisfied, or one whose work went somewhere `.gitignore` covers — is a
 * no-change outcome with the ticked box and the completion record as its
 * evidence, which is what PROJECT.md section G, item 6 asks for.
 *
 * **What it stages is everything in the project directory that is not ignored.**
 * `git add --all` under the project root, so the runtime directory and the
 * dependencies a project ignores stay out of it, and anything the agent added
 * goes in. It does not try to tell the agent's changes from changes that were
 * already in the working tree when the run started — nothing in the package
 * knows which were which, and a commit that silently left some of a task's work
 * out would be worse than one that swept something in. A project turning this on
 * is expected to start its runs from a checkout it is happy to commit; that is
 * said in the README beside the setting, because it is the one way this setting
 * surprises someone.
 *
 * **The repository's own configuration decides the rest.** The author identity
 * is the repository's, hooks run as they would for a commit made by hand, and
 * nothing here passes `--no-verify` or an identity of its own: a commit this
 * package makes in a user's repository should be a commit that repository would
 * have accepted.
 */
final class Committer
{
    /**
     * Seconds the commit itself may take.
     *
     * Generous, because a commit runs the repository's `pre-commit` and
     * `commit-msg` hooks, and a project whose hook formats the tree or runs a
     * linter is a project where that is the commit's real cost. The staging and
     * the reads either side of it are instant and use the runner's own default.
     */
    public const int COMMIT_TIMEOUT_SECONDS = 300;

    public function __construct(
        private readonly string $projectRoot,
        private readonly GitSettings $settings,
        private readonly ProcessRunner $processes = new ProcessRunner(),
        private readonly string $git = 'git',
    ) {
    }

    /**
     * The committer for a project, reading its `git` section.
     */
    public static function forProject(Configuration $configuration, ?ProcessRunner $processes = null): self
    {
        return new self(
            $configuration->projectRoot(),
            $configuration->git(),
            $processes ?? new ProcessRunner(),
        );
    }

    /**
     * Whether this committer would commit anything at all.
     *
     * Asked by callers that have a line to print or a briefing to compose before
     * a task is carried out, so that a project which has not turned the setting
     * on is not told about a commit that was never going to happen.
     */
    public function isEnabled(): bool
    {
        return $this->settings->commitsOnSuccess();
    }

    /**
     * Commit one pass's changes, or say why none were committed.
     *
     * @param GenerationRecord $record the row **as the store now holds it**:
     *        whether a pass may be committed turns on the pass being completed,
     *        and a caller's older copy would be answering about a moment before
     *        that became true
     * @param OutputSink|null $sink where the outcome is noted, when there is one
     *        worth noting ({@see Commit::isWorthReporting()})
     */
    public function commit(GenerationRecord $record, CommitMessage $message, ?OutputSink $sink = null): Commit
    {
        try {
            $commit = $this->carryOut($record, $message);
        } catch (ProcessException $unavailable) {
            // `git` is not installed, or the project is not somewhere it can be
            // run. The one refusal that arrives as an exception, and it means
            // the same as every other: the work is verified and in the working
            // tree, and there is no commit.
            $commit = Commit::refused($unavailable->getMessage());
        }

        if ($commit->isWorthReporting()) {
            $sink?->note($commit->describe());
        }

        return $commit;
    }

    /**
     * Decide, stage, then commit — in that order and only in that order.
     */
    private function carryOut(GenerationRecord $record, CommitMessage $message): Commit
    {
        $refusal = $this->refuse($record);

        if ($refusal !== null) {
            return Commit::none($refusal);
        }

        $staged = $this->run([$this->git, 'add', '--all', '--', '.']);

        if (!$staged->succeeded()) {
            return Commit::refused($staged->failureReason());
        }

        $paths = $this->stagedPaths();

        if ($paths === null) {
            return Commit::refused('the staged changes could not be read');
        }

        if ($paths === []) {
            return Commit::none(CommitRefusal::NothingToCommit);
        }

        return $this->record($message, $paths);
    }

    /**
     * Make the commit, and read back what it became.
     *
     * The message goes in on standard input rather than in an argument, so a
     * task description of any length and any contents reaches Git as a message
     * and never as part of a command line.
     *
     * `--cleanup=whitespace` is passed explicitly rather than left to Git's
     * default for a message read from a file, which is already this mode: what
     * it defends against is a repository configured with `commit.cleanup =
     * strip`, under which a line of the message beginning with `#` would be read
     * as commentary and deleted — and the line that would go is the one carrying
     * a long task's description in full.
     *
     * @param list<string> $paths what was staged
     */
    private function record(CommitMessage $message, array $paths): Commit
    {
        $committed = $this->run(
            [$this->git, 'commit', '--quiet', '--cleanup=whitespace', '--file', '-'],
            self::COMMIT_TIMEOUT_SECONDS,
            $message->text(),
        );

        if (!$committed->succeeded()) {
            return Commit::refused($committed->failureReason());
        }

        $head = $this->run([$this->git, 'rev-parse', 'HEAD']);

        if (!$head->succeeded()) {
            // The commit was made; only its name could not be read back. Said as
            // a refusal would claim nothing was committed, which is worse than
            // an unnamed commit — so it is reported as what it is, with the
            // subject standing in for the SHA.
            return Commit::made('unknown', $message->subject(), $paths);
        }

        return Commit::made(trim($head->standardOutput()), $message->subject(), $paths);
    }

    /**
     * Why this pass is not a candidate, or null when it is.
     */
    private function refuse(GenerationRecord $record): ?CommitRefusal
    {
        if ($this->settings->leavesChangesUncommitted()) {
            return CommitRefusal::Configured;
        }

        if ($record->state() !== LifecycleState::Completed) {
            return CommitRefusal::Unsuccessful;
        }

        return null;
    }

    /**
     * The paths now staged, or null when Git could not be asked.
     *
     * `git status` rather than `git diff --cached`, because the question has to
     * have the same answer in a repository with no commit in it yet: a diff
     * against `HEAD` has nothing to compare against there, while the status of
     * the index is the same reading either way.
     *
     * NUL-separated, so a path with a space, a quote or a newline in it is one
     * record rather than something to unescape. A rename carries its old path as
     * a record of its own, which is consumed with it: both halves are part of the
     * same change, and the new path is the one a reader wants named.
     *
     * @return list<string>|null
     */
    private function stagedPaths(): ?array
    {
        $status = $this->run([$this->git, 'status', '--porcelain', '-z']);

        if (!$status->succeeded()) {
            return null;
        }

        $records = array_values(array_filter(
            explode("\0", $status->standardOutput()),
            static fn (string $record): bool => $record !== '',
        ));
        $paths = [];

        for ($index = 0; $index < count($records); $index++) {
            $record = $records[$index];

            if (strlen($record) < 4) {
                continue;
            }

            $staged = $record[0];
            $path = substr($record, 3);

            // A rename or a copy is followed by the path it came from.
            if ($staged === 'R' || $staged === 'C') {
                $index++;
            }

            // Everything `git add --all` could not stage: a path the repository
            // ignores is not reported at all, so what is left here is a file
            // only the working tree has changed — which is a change this commit
            // does not contain and must not claim.
            if ($staged === ' ' || $staged === '?') {
                continue;
            }

            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * Run one Git command in the project.
     *
     * @param list<string> $command
     *
     * @throws ProcessException when `git` cannot be run at all
     */
    private function run(
        array $command,
        int $timeout = ProcessRunner::DEFAULT_TIMEOUT_SECONDS,
        ?string $input = null,
    ): ProcessResult {
        return $this->processes->run($command, $this->projectRoot, $timeout, input: $input);
    }
}
