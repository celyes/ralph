<?php

declare(strict_types=1);

namespace Celyes\RalphPhp\Tests\Git;

use Celyes\RalphPhp\Config\AgentDefinition;
use Celyes\RalphPhp\Config\GitSettings;
use Celyes\RalphPhp\Config\VerificationCommand;
use Celyes\RalphPhp\Git\Commit;
use Celyes\RalphPhp\Git\CommitMessage;
use Celyes\RalphPhp\Git\CommitRefusal;
use Celyes\RalphPhp\Git\Committer;
use Celyes\RalphPhp\State\AgentRecord;
use Celyes\RalphPhp\State\Database;
use Celyes\RalphPhp\State\GenerationRecord;
use Celyes\RalphPhp\State\GenerationStore;
use Celyes\RalphPhp\State\StateBootstrap;
use Celyes\RalphPhp\State\TaskStore;
use Celyes\RalphPhp\Support\FrozenClock;
use Celyes\RalphPhp\Tasks\ChecklistItem;
use Celyes\RalphPhp\Tasks\Task;
use Celyes\RalphPhp\Tasks\TaskGeneration;
use Celyes\RalphPhp\Tasks\TaskSnapshot;
use Celyes\RalphPhp\Tests\Log\RecordingSink;
use Celyes\RalphPhp\Tests\Support\Git;
use Celyes\RalphPhp\Tests\Support\TemporaryDirectory;
use Celyes\RalphPhp\Verification\CheckOutcome;
use Celyes\RalphPhp\Verification\CheckRun;
use Celyes\RalphPhp\Verification\VerificationReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `git.commit_on_success` against a real repository and a real state store.
 *
 * Every case here really runs `git`. A committer tested against a stub would
 * prove that the stub was called with the arguments the test expected, and the
 * questions actually worth asking are the ones only Git can answer: whether the
 * commit exists, what went into it, what its message says, whether a repository
 * with no author identity refuses it, and whether a repository with nothing to
 * commit is left with its history where it was.
 *
 * The two refusals that are not failures get the same treatment. A project that
 * has not turned the setting on and a pass that did not succeed both leave the
 * working tree exactly as it was, and that is asserted by reading the repository
 * rather than by trusting the returned reason.
 */
#[CoversClass(Committer::class)]
#[CoversClass(Commit::class)]
#[CoversClass(CommitRefusal::class)]
final class CommitterTest extends TestCase
{
    private const string DESCRIPTION = 'Add a --dry-run option to the import command';

    private string $project;

    private Database $database;

    private TaskStore $tasks;

    private GenerationStore $generations;

    /**
     * The pass under test, opened once: a generation is recorded once per task
     * and a case that asked for it twice would be refused by the store.
     */
    private ?GenerationRecord $pass = null;

    /**
     * That pass once it is completed, for the same reason.
     */
    private ?GenerationRecord $completed = null;

    /**
     * Environment variables a case overrode, and what they were.
     *
     * @var array<string, string|false>
     */
    private array $environment = [];

    protected function setUp(): void
    {
        if (!Git::isAvailable()) {
            self::markTestSkipped('Git is not installed, and committing is what is under test.');
        }

        $this->project = TemporaryDirectory::create('ralph-commit');

        Git::initialise($this->project);
        Git::setIdentity($this->project);
        file_put_contents($this->project . '/.gitignore', "/.ralph/runtime/\n");

        // A file the repository already tracks, so that "the task edited
        // something" and "the task added something" are different cases rather
        // than the same untracked path twice.
        $this->write('src/Import.php', "<?php\n");

        Git::run($this->project, 'add', '--all');
        Git::commit($this->project, 'Set up the project');

        $clock = FrozenClock::at('2026-11-22T09:30:00+00:00');
        $this->database = (new StateBootstrap())->openInMemory()->database();
        $this->tasks = new TaskStore($this->database, $clock);
        $this->generations = new GenerationStore($this->database, $clock);
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }

        $this->environment = [];
        $this->pass = null;
        $this->completed = null;

        TemporaryDirectory::remove($this->project);
    }

    /**
     * The setting itself: a task that succeeded is committed, with the task in
     * the message and the task's own files in the commit.
     */
    #[Test]
    public function a_successful_tasks_changes_are_committed(): void
    {
        $before = $this->head();
        $this->write('src/Import.php', "<?php\n\n// --dry-run\n");

        $commit = $this->committer()->commit($this->completed(), $this->message());

        self::assertTrue($commit->wasMade());
        self::assertNotSame($before, $this->head());
        self::assertSame($this->head(), $commit->sha());
        self::assertSame(['src/Import.php'], $commit->paths());

        // The message is the one the package composed, as Git now holds it.
        self::assertStringContainsString(self::DESCRIPTION, $this->messageOf('HEAD'));
        self::assertStringContainsString(CommitMessage::TASK_TRAILER . ':', $this->messageOf('HEAD'));

        // And the working tree is clean: the task's work is in history now
        // rather than waiting to be read.
        self::assertSame([], $this->workingTreeChanges());
    }

    /**
     * A file the agent added is part of the task as much as one it edited.
     */
    #[Test]
    public function a_file_the_task_added_goes_into_the_commit(): void
    {
        $this->write('src/DryRun.php', "<?php\n");
        $this->write('tests/DryRunTest.php', "<?php\n");

        $commit = $this->committer()->commit($this->completed(), $this->message());

        self::assertTrue($commit->wasMade());
        self::assertSame(['src/DryRun.php', 'tests/DryRunTest.php'], $commit->paths());
        self::assertSame([], $this->workingTreeChanges());
    }

    /**
     * The default. A project that has not asked for commits gets the behaviour
     * it had before the setting existed: the changes stay in the working tree.
     */
    #[Test]
    public function nothing_is_committed_when_the_setting_is_off(): void
    {
        $before = $this->head();
        $this->write('src/Import.php', "<?php\n\n// --dry-run\n");

        $commit = $this->committer(new GitSettings(false))->commit($this->completed(), $this->message());

        self::assertFalse($commit->wasMade());
        self::assertSame(CommitRefusal::Configured, $commit->refusal());
        self::assertSame($before, $this->head());
        self::assertSame(['M src/Import.php'], $this->workingTreeChanges());
    }

    /**
     * The "on success" half, held as a condition rather than as a habit of the
     * caller: a pass that did not succeed is not committed however it is asked.
     */
    #[Test]
    public function a_pass_that_did_not_succeed_is_not_committed(): void
    {
        $before = $this->head();
        $this->write('src/Import.php', "<?php\n\n// half a --dry-run\n");

        $commit = $this->committer()->commit($this->failed(), $this->message());

        self::assertFalse($commit->wasMade());
        self::assertSame(CommitRefusal::Unsuccessful, $commit->refusal());
        self::assertSame($before, $this->head());
        self::assertSame(['M src/Import.php'], $this->workingTreeChanges());
    }

    /**
     * A task already satisfied makes no empty commit (PROJECT.md section G,
     * item 6): the ticked box and the completion record are its evidence.
     */
    #[Test]
    public function a_task_that_changed_nothing_makes_no_empty_commit(): void
    {
        $before = $this->head();

        $commit = $this->committer()->commit($this->completed(), $this->message());

        self::assertFalse($commit->wasMade());
        self::assertSame(CommitRefusal::NothingToCommit, $commit->refusal());
        self::assertSame($before, $this->head());
    }

    /**
     * What the project ignores is not the task's work. The runtime directory is
     * the whole of what a run writes outside the tree, and a commit per task
     * must not become a commit of the run's own logs.
     */
    #[Test]
    public function changes_the_repository_ignores_are_not_a_commit(): void
    {
        $before = $this->head();
        $this->write('.ralph/runtime/logs/attempt-01-agent.log', "working…\n");

        $commit = $this->committer()->commit($this->completed(), $this->message());

        self::assertFalse($commit->wasMade());
        self::assertSame(CommitRefusal::NothingToCommit, $commit->refusal());
        self::assertSame($before, $this->head());
    }

    /**
     * Git refusing costs a commit and nothing else.
     *
     * The refusal here is a `pre-commit` hook that says no, which is both the
     * commonest real one and the reason the committer passes no `--no-verify`:
     * a commit this package makes in a user's repository should be a commit that
     * repository would have accepted. A hook that rejects it is the repository
     * declining, and the work is still exactly where it was.
     */
    #[Test]
    public function a_repository_git_refuses_to_commit_in_keeps_its_changes(): void
    {
        $this->withARejectingHook();
        $before = $this->head();
        $this->write('src/Import.php', "<?php\n\n// --dry-run\n");

        $sink = new RecordingSink();
        $commit = $this->committer()->commit($this->completed(), $this->message(), $sink);

        self::assertFalse($commit->wasMade());
        self::assertSame(CommitRefusal::Refused, $commit->refusal());
        self::assertNotNull($commit->detail());
        self::assertSame($before, $this->head());

        // The changes are still there to be committed by hand, which is what
        // the hints say to do.
        self::assertContains('src/Import.php', $this->changedPaths());
        self::assertNotSame([], $commit->hints());
        self::assertStringContainsString('not committed', implode("\n", $sink->notes));
    }

    /**
     * An author identity Git will not guess at is the same refusal.
     *
     * Produced the only way it can be produced reliably: the committer runs
     * `git` in the project and inherits the environment, so a machine whose
     * global configuration has an identity would otherwise supply one. The
     * repository is pointed at a configuration file of its own that has none.
     */
    #[Test]
    public function a_repository_with_no_author_identity_is_a_refusal(): void
    {
        $this->withoutAnIdentity();
        $before = $this->head();
        $this->write('src/Import.php', "<?php\n\n// --dry-run\n");

        $commit = $this->committer()->commit($this->completed(), $this->message());

        self::assertFalse($commit->wasMade());
        self::assertSame(CommitRefusal::Refused, $commit->refusal());
        self::assertSame($before, $this->head());
        self::assertContains('src/Import.php', $this->changedPaths());

        // And the hint says what to configure.
        self::assertStringContainsString('git config user.name', implode(' ', $commit->hints()));
    }

    /**
     * A `git` that cannot be run at all is the same refusal, and arrives as an
     * exception rather than as a status.
     */
    #[Test]
    public function a_git_that_is_not_installed_is_a_refusal_and_not_a_failure(): void
    {
        $this->write('src/Import.php', "<?php\n\n// --dry-run\n");

        $committer = new Committer(
            $this->project,
            new GitSettings(true),
            git: 'git-that-does-not-exist-' . bin2hex(random_bytes(4)),
        );

        $before = $this->head();
        $commit = $committer->commit($this->completed(), $this->message());

        self::assertFalse($commit->wasMade());
        self::assertSame(CommitRefusal::Refused, $commit->refusal());
        self::assertSame($before, $this->head());
        self::assertContains('src/Import.php', $this->changedPaths());
    }

    /**
     * A commit is a change to the project's history, so it is always said. The
     * two ordinary refusals are not: a project that has not asked for commits is
     * not owed a line per task about it.
     */
    #[Test]
    public function a_commit_is_reported_and_the_ordinary_refusals_are_not(): void
    {
        $this->write('src/Import.php', "<?php\n\n// --dry-run\n");

        $made = new RecordingSink();
        $this->committer()->commit($this->completed(), $this->message(), $made);

        self::assertCount(1, $made->notes);
        self::assertStringContainsString('committed 1 file as ', $made->notes[0]);
        self::assertStringContainsString(self::DESCRIPTION, $made->notes[0]);

        // A second change, so that the setting being off is what keeps this
        // quiet rather than there being nothing left to commit.
        $this->write('src/Import.php', "<?php\n\n// and again\n");

        $off = new RecordingSink();
        $off_commit = $this->committer(new GitSettings(false))->commit($this->completed(), $this->message(), $off);

        self::assertSame(CommitRefusal::Configured, $off_commit->refusal());
        self::assertSame([], $off->notes);
    }

    /**
     * A path with a space in it is one path. The staged diff summary is read
     * NUL-separated for exactly this: Git quotes such a name in its ordinary
     * output, and a commit claiming `"src/dry run.php"` with the quotes in it
     * would be naming a file nobody has.
     */
    #[Test]
    public function a_path_with_a_space_in_it_is_named_as_itself(): void
    {
        $this->write('src/dry run.php', "<?php\n");

        $commit = $this->committer()->commit($this->completed(), $this->message());

        self::assertTrue($commit->wasMade());
        self::assertSame(['src/dry run.php'], $commit->paths());
    }

    /**
     * A line of the message that begins with `#` is kept.
     *
     * A repository configured with `commit.cleanup = strip` — or a future Git
     * whose default for a message read from a file changes — would read such a
     * line as commentary and delete it, and the line it would delete is the one
     * carrying a long task's description in full. Passing the cleanup mode
     * explicitly is what makes the message Git stores the message the package
     * composed.
     */
    #[Test]
    public function a_line_beginning_with_a_hash_survives_a_repository_that_strips_comments(): void
    {
        Git::run($this->project, 'config', 'commit.cleanup', 'strip');

        // Long enough that the description is repeated in the body, which is
        // where a line can begin with the hash at all.
        $description = '#dryrun: add a --dry-run option to the import command, and document it in the '
            . 'README beside the other options';

        $this->write('README.md', "# Title\n");

        $commit = $this->committer()->commit($this->completed(), $this->message($description));

        self::assertTrue($commit->wasMade());
        self::assertStringContainsString($description, $this->messageOf('HEAD'));
    }

    private function committer(?GitSettings $settings = null): Committer
    {
        return new Committer($this->project, $settings ?? new GitSettings(true));
    }

    private function message(string $description = self::DESCRIPTION): CommitMessage
    {
        return CommitMessage::forTask(
            TaskGeneration::first(TaskSnapshot::of(Task::fromItem($this->item()))->id()),
            $description,
            1,
            AgentRecord::ofDefinition(AgentDefinition::builtIn('codex')),
            VerificationReport::of(
                CheckRun::of(new VerificationCommand('tests', ['composer', 'test']), CheckOutcome::Passed, null, 0, 1.0),
            ),
            'RUN-0001',
        );
    }

    private function completed(): GenerationRecord
    {
        return $this->completed ??= $this->generations->complete(
            $this->generations->beginAttempt($this->start()),
        );
    }

    private function failed(): GenerationRecord
    {
        return $this->generations->fail($this->generations->beginAttempt($this->start()));
    }

    private function start(): GenerationRecord
    {
        if ($this->pass !== null) {
            return $this->pass;
        }

        $snapshot = TaskSnapshot::of(Task::fromItem($this->item()));
        $this->tasks->record($snapshot);

        return $this->pass = $this->generations->start(
            TaskGeneration::first($snapshot->id()),
            $snapshot,
            AgentRecord::ofDefinition(AgentDefinition::builtIn('codex')),
        );
    }

    private function item(): ChecklistItem
    {
        return new ChecklistItem(self::DESCRIPTION, false, 1, '- [ ] ' . self::DESCRIPTION, []);
    }

    /**
     * Write a file in the project, creating its directory.
     */
    private function write(string $relative, string $contents): void
    {
        $path = $this->project . '/' . $relative;
        $directory = dirname($path);

        if (!is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }

        file_put_contents($path, $contents);
    }

    /**
     * Take the repository's author identity away, as an unconfigured machine
     * has it.
     *
     * The committer inherits this process's environment, so the developer's own
     * global and system configuration has to be pointed away from as well:
     * without that, this case would pass or fail according to whose machine ran
     * it. `user.useConfigOnly` stops Git from constructing an identity out of
     * the hostname instead.
     */
    private function withoutAnIdentity(): void
    {
        foreach ([
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
            'GIT_AUTHOR_NAME' => null,
            'GIT_AUTHOR_EMAIL' => null,
            'GIT_COMMITTER_NAME' => null,
            'GIT_COMMITTER_EMAIL' => null,
            'EMAIL' => null,
        ] as $name => $value) {
            $this->environment[$name] = getenv($name);
            putenv($value === null ? $name : $name . '=' . $value);
        }

        Git::run($this->project, 'config', '--unset', 'user.name');
        Git::run($this->project, 'config', '--unset', 'user.email');
        Git::run($this->project, 'config', 'user.useConfigOnly', 'true');
    }

    /**
     * Install a `pre-commit` hook that refuses every commit.
     */
    private function withARejectingHook(): void
    {
        $hook = Git::run($this->project, 'rev-parse', '--git-path', 'hooks')->standardOutput;
        $directory = trim($hook);

        if (!str_starts_with($directory, '/')) {
            $directory = $this->project . '/' . $directory;
        }

        if (!is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }

        file_put_contents(
            $directory . '/pre-commit',
            "#!/bin/sh\necho 'the project does not accept this' >&2\nexit 1\n",
        );

        chmod($directory . '/pre-commit', 0o700);
    }

    private function head(): string
    {
        return trim(Git::run($this->project, 'rev-parse', 'HEAD')->standardOutput);
    }

    private function messageOf(string $revision): string
    {
        return Git::run($this->project, 'log', '-1', '--format=%B', $revision)->standardOutput;
    }

    /**
     * Every path the checkout holds a change to, staged or not.
     *
     * For the refusals: a commit Git would not make leaves the work staged
     * rather than in the working tree alone, and what the case is asking is that
     * the change is still in the checkout and not that it is in one half of it.
     *
     * @return list<string>
     */
    private function changedPaths(): array
    {
        $paths = array_map(
            static fn (string $line): string => substr($line, 3),
            Git::run($this->project, 'status', '--porcelain')->standardOutputLines(),
        );

        sort($paths);

        return $paths;
    }

    /**
     * @return list<string>
     */
    private function workingTreeChanges(): array
    {
        $lines = array_map(
            static fn (string $line): string => trim($line),
            Git::run($this->project, 'status', '--porcelain')->standardOutputLines(),
        );

        sort($lines);

        return $lines;
    }
}
