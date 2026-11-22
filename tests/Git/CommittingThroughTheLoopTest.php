<?php

declare(strict_types=1);

namespace Celyes\RalphPhp\Tests\Git;

use Celyes\RalphPhp\Console\ExitCode;
use Celyes\RalphPhp\Git\CommitMessage;
use Celyes\RalphPhp\Git\Committer;
use Celyes\RalphPhp\Tests\Fixture\FixtureStep;
use Celyes\RalphPhp\Tests\Support\Git;
use Celyes\RalphPhp\Tests\Support\LoopProject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `git.commit_on_success` driven through a real run.
 *
 * {@see CommitterTest} covers what the committer stages and refuses; what only a
 * run can answer is whether it is ever **asked**, and asked in the right place.
 * A committer nothing calls would pass every unit assertion made against it and
 * leave a user's checkout exactly as uncommitted as before; one called too early
 * would commit a task whose checks had not passed, or a task whose box the
 * checklist does not yet tick.
 *
 * So each case here starts a real `ralph` subprocess against a real repository
 * and reads the answer out of Git afterwards: the commits, their messages, what
 * went into them, and what the working tree still holds.
 */
#[CoversClass(Committer::class)]
#[CoversClass(CommitMessage::class)]
final class CommittingThroughTheLoopTest extends TestCase
{
    private const string FIRST = 'Add a --dry-run option to the import command';

    private const string SECOND = 'Document the import command in the README';

    private const string EDITED = 'src/Import.php';

    private const string EDIT = "<?php\n\n// --dry-run\n";

    private const string DOCUMENTED = 'README.md';

    private LoopProject $project;

    protected function setUp(): void
    {
        if (!Git::isAvailable()) {
            self::markTestSkipped('Git is not installed, and committing is what is under test.');
        }

        $this->project = LoopProject::create();
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    /**
     * The setting itself: the task's work is committed, named after the task,
     * and the checkout is left clean.
     */
    #[Test]
    public function a_successful_task_is_committed_with_a_message_naming_it(): void
    {
        $this->project
            ->withWorker(FixtureStep::success([self::EDITED => self::EDIT]))
            ->withTasks([self::FIRST])
            ->withConfiguration(['git' => ['commit_on_success' => true]]);

        $before = $this->head();
        $result = $this->project->ralph(['run']);

        self::assertSame(ExitCode::SUCCESS, $result->exitCode, $result->describe());
        self::assertStringContainsString('- [x] ' . self::FIRST, $this->project->checklist());

        // One commit, and it is the run's.
        self::assertSame([$before], $this->parentsOfHead());
        self::assertStringContainsString(self::FIRST, $this->messageOfHead());
        self::assertStringContainsString(CommitMessage::TASK_TRAILER . ': TASK-', $this->messageOfHead());

        // The agent's change is in it, and nothing is left over.
        self::assertContains(self::EDITED, $this->filesInHead());
        self::assertSame([], $this->project->workingTreeChanges());

        // And the run said so, because a commit is a change to the project's
        // history and a package that made one silently would be one a user
        // cannot account for.
        self::assertSame(
            1,
            substr_count($result->standardOutput, "\n  committed 2 files as "),
            $result->describe(),
        );

        // Including on the closing line: the work is in the history now, so
        // sending a reader to `git diff` would send them to an empty diff.
        self::assertStringContainsString('`git log`', $result->standardOutput, $result->describe());
        self::assertStringNotContainsString(
            'Review the changes with `git diff`',
            $result->standardOutput,
            $result->describe(),
        );
    }

    /**
     * A verbose run says it once.
     *
     * The commit reaches the attempt's log as a note, and a verbose run echoes
     * every note to the terminal — so the line the pass prints for a quiet run
     * has to stand down, or the same commit would read as two.
     */
    #[Test]
    public function a_verbose_run_reports_the_commit_once(): void
    {
        $this->project
            ->withWorker(FixtureStep::success([self::EDITED => self::EDIT]))
            ->withTasks([self::FIRST])
            ->withConfiguration(['git' => ['commit_on_success' => true]]);

        $result = $this->project->ralph(['run', '--verbose']);

        self::assertSame(ExitCode::SUCCESS, $result->exitCode, $result->describe());

        // The note is there, echoed from the attempt's log with its prefix.
        self::assertStringContainsString('committed 2 files as ', $result->standardOutput, $result->describe());

        // And the pass's own line — the one a quiet run gets, indented and
        // unprefixed — is not, because it would be the same sentence twice.
        self::assertSame(
            0,
            substr_count($result->standardOutput, "\n  committed 2 files as "),
            $result->describe(),
        );
    }

    /**
     * The commit contains the ticked box, because it is made after the box is
     * written. That is what makes one commit the whole of a task's result for a
     * project whose checklist is tracked.
     */
    #[Test]
    public function the_commit_holds_the_ticked_checkbox(): void
    {
        $this->project
            ->withWorker(FixtureStep::success([self::EDITED => self::EDIT]))
            ->withTasks([self::FIRST])
            ->withConfiguration(['git' => ['commit_on_success' => true]]);

        $this->project->ralph(['run']);

        self::assertContains('.ralph/tasks.md', $this->filesInHead());
        self::assertStringContainsString(
            '- [x] ' . self::FIRST,
            Git::run($this->project->root(), 'show', 'HEAD:.ralph/tasks.md')->standardOutput,
        );
    }

    /**
     * One commit per task, which is the whole point: a checklist worked through
     * overnight is a history a reviewer can read a task at a time.
     */
    #[Test]
    public function each_task_of_a_run_gets_its_own_commit(): void
    {
        $this->project
            ->withWorker(
                FixtureStep::success([self::EDITED => self::EDIT]),
                FixtureStep::success([self::DOCUMENTED => "# Import\n"]),
            )
            ->withTasks([self::FIRST, self::SECOND])
            ->withConfiguration(['git' => ['commit_on_success' => true]]);

        $before = $this->head();
        $result = $this->project->ralph(['run']);

        self::assertSame(ExitCode::SUCCESS, $result->exitCode, $result->describe());

        $subjects = $this->subjectsSince($before);

        self::assertCount(2, $subjects);
        self::assertStringContainsString(self::SECOND, $subjects[0], 'The newest commit is the last task.');
        self::assertStringContainsString(self::FIRST, $subjects[1]);

        // Each commit holds its own task's file, and not the other's.
        self::assertContains(self::DOCUMENTED, $this->filesInHead());
        self::assertNotContains(self::EDITED, $this->filesInHead());
        self::assertSame([], $this->project->workingTreeChanges());
    }

    /**
     * The "on success" half, through the loop. A task that did not pass is not
     * committed, and the task that did pass in the same run is — so the one
     * commit the run made is a commit of verified work only.
     */
    #[Test]
    public function a_failing_task_is_not_committed_and_a_passing_one_in_the_same_run_is(): void
    {
        $this->project
            ->withWorker(
                FixtureStep::success([self::EDITED => self::EDIT]),
                FixtureStep::failure('the option could not be documented')
                    ->editing([self::DOCUMENTED => "# Half an import\n"]),
            )
            ->withTasks([self::FIRST, self::SECOND])
            ->withConfiguration(['git' => ['commit_on_success' => true]]);

        $before = $this->head();
        $result = $this->project->ralph(['run']);

        self::assertSame(ExitCode::EXECUTION, $result->exitCode, $result->describe());

        $subjects = $this->subjectsSince($before);

        self::assertCount(1, $subjects);
        self::assertStringContainsString(self::FIRST, $subjects[0]);

        // The failed task's changes are where a failure always leaves them: in
        // the checkout, for a person to read.
        self::assertContains(self::DOCUMENTED, $this->changedPaths());
        self::assertStringContainsString('- [ ] ' . self::SECOND, $this->project->checklist());
    }

    /**
     * Turned off, through the loop. A project that sets the setting to false
     * gets the behaviour this package had before it existed: the work left in
     * the working tree, for its owner to read and commit.
     */
    #[Test]
    public function nothing_is_committed_when_the_project_turns_it_off(): void
    {
        $this->project
            ->withWorker(FixtureStep::success([self::EDITED => self::EDIT]))
            ->withTasks([self::FIRST])
            ->withConfiguration(['git' => ['commit_on_success' => false]]);

        $before = $this->head();
        $result = $this->project->ralph(['run']);

        self::assertSame(ExitCode::SUCCESS, $result->exitCode, $result->describe());
        self::assertSame($before, $this->head());
        self::assertSame([], $this->subjectsSince($before));
        self::assertContains(self::EDITED, $this->changedPaths());
    }

    /**
     * A run's own runtime data is not the task's work. The commit is of the
     * project, not of the account the package keeps of itself.
     */
    #[Test]
    public function the_runs_own_runtime_directory_stays_out_of_the_commit(): void
    {
        $this->project
            ->withWorker(FixtureStep::success([self::EDITED => self::EDIT]))
            ->withTasks([self::FIRST])
            ->withConfiguration(['git' => ['commit_on_success' => true]]);

        $this->project->ralph(['run']);

        foreach ($this->filesInHead() as $path) {
            self::assertStringStartsNotWith('.ralph/runtime/', $path);
        }
    }

    /**
     * The completion record says where the work ended up, because that is the
     * file somebody reads when they ask why a box is ticked.
     */
    #[Test]
    public function the_completion_record_names_the_commit(): void
    {
        $this->project
            ->withWorker(FixtureStep::success([self::EDITED => self::EDIT]))
            ->withTasks([self::FIRST])
            ->withConfiguration(['git' => ['commit_on_success' => true]]);

        $this->project->ralph(['run']);

        $records = glob($this->project->path('.ralph/runtime/logs/*/attempt-*-completed.md')) ?: [];

        self::assertNotSame([], $records, 'The pass wrote no completion record.');

        $written = (string) file_get_contents($records[0]);

        self::assertStringContainsString('git.commit_on_success', $written);
        self::assertStringContainsString('Committed as `' . $this->head() . '`', $written);
        self::assertStringContainsString('`git revert ', $written);
        self::assertStringNotContainsString('Nothing was branched, committed or pushed.', $written);
    }

    private function head(): string
    {
        return trim(Git::run($this->project->root(), 'rev-parse', 'HEAD')->standardOutput);
    }

    /**
     * @return list<string>
     */
    private function parentsOfHead(): array
    {
        return Git::run($this->project->root(), 'log', '-1', '--format=%P', 'HEAD')
            ->standardOutputLines();
    }

    private function messageOfHead(): string
    {
        return Git::run($this->project->root(), 'log', '-1', '--format=%B', 'HEAD')->standardOutput;
    }

    /**
     * The subject of every commit made since a revision, newest first.
     *
     * @return list<string>
     */
    private function subjectsSince(string $revision): array
    {
        return Git::run($this->project->root(), 'log', '--format=%s', $revision . '..HEAD')
            ->standardOutputLines();
    }

    /**
     * The paths one commit changed.
     *
     * @return list<string>
     */
    private function filesInHead(): array
    {
        return Git::run(
            $this->project->root(),
            'show',
            '--name-only',
            '--format=',
            'HEAD',
        )->standardOutputLines();
    }

    /**
     * Every path the checkout holds a change to, staged or not.
     *
     * @return list<string>
     */
    private function changedPaths(): array
    {
        return array_map(
            static fn (string $line): string => substr($line, 3),
            $this->project->workingTreeChanges(),
        );
    }
}
