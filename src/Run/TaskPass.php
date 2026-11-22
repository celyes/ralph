<?php

declare(strict_types=1);

namespace Celyes\RalphPhp\Run;

use Celyes\RalphPhp\Agent\AgentSelection;
use Celyes\RalphPhp\Agent\ExecutionAdapter;
use Celyes\RalphPhp\Agent\ExecutionBudget;
use Celyes\RalphPhp\Agent\ExecutionRequest;
use Celyes\RalphPhp\Agent\ExecutionResult;
use Celyes\RalphPhp\Agent\Workspace;
use Celyes\RalphPhp\Config\Configuration;
use Celyes\RalphPhp\Config\VerificationSnapshot;
use Celyes\RalphPhp\Console\Output;
use Celyes\RalphPhp\Console\Style;
use Celyes\RalphPhp\Exception\ChecklistConflictException;
use Celyes\RalphPhp\Exception\ChecklistException;
use Celyes\RalphPhp\Exception\FilesystemException;
use Celyes\RalphPhp\Exception\InterruptionException;
use Celyes\RalphPhp\Exception\RalphException;
use Celyes\RalphPhp\Git\Commit;
use Celyes\RalphPhp\Git\CommitMessage;
use Celyes\RalphPhp\Git\CommitRefusal;
use Celyes\RalphPhp\Git\Committer;
use Celyes\RalphPhp\Log\AttemptLog;
use Celyes\RalphPhp\Log\LogWipe;
use Celyes\RalphPhp\Memory\AttemptContext;
use Celyes\RalphPhp\Memory\AttemptSummary;
use Celyes\RalphPhp\Process\Interruptions;
use Celyes\RalphPhp\State\AgentRecord;
use Celyes\RalphPhp\State\AttemptOutcome;
use Celyes\RalphPhp\State\AttemptRecord;
use Celyes\RalphPhp\State\Blocker;
use Celyes\RalphPhp\State\ChecklistUpdate;
use Celyes\RalphPhp\State\EvidenceTrail;
use Celyes\RalphPhp\State\FailureEvidence;
use Celyes\RalphPhp\State\GenerationRecord;
use Celyes\RalphPhp\State\LifecycleState;
use Celyes\RalphPhp\State\Phase;
use Celyes\RalphPhp\State\RunRecord;
use Celyes\RalphPhp\Support\Clock;
use Celyes\RalphPhp\Support\Secrets;
use Celyes\RalphPhp\Support\SystemClock;
use Celyes\RalphPhp\Tasks\CheckboxEdit;
use Celyes\RalphPhp\Tasks\ChecklistFile;
use Celyes\RalphPhp\Tasks\ChecklistSnapshot;
use Celyes\RalphPhp\Tasks\Task;
use Celyes\RalphPhp\Tasks\TaskSnapshot;
use Celyes\RalphPhp\Verification\VerificationReport;
use Celyes\RalphPhp\Verification\Verifier;
use InvalidArgumentException;

/**
 * One task, from a briefing to a ticked box.
 *
 * The four phases of PROJECT.md section D, item 3 carried out in order —
 * preparing, executing, verifying, finalizing — each one a step that already
 * exists and was built and tested on its own in sections C to G. What this
 * class owns is the order, the state written between the steps, and the
 * decisions. Nothing here runs a check or talks to an agent.
 *
 * **The work happens in the user's own checkout** (section K, item 1). The
 * workspace a pass hands the agent is the project root, on whatever branch the
 * user has checked out, and the checks are run in the same place. So there is
 * no workspace to prepare and none to clean up, nothing is branched or pushed,
 * and what a finished task leaves behind is changes in the working tree for its
 * owner to read and commit — unless the project asked for the one piece of Git
 * work the package does, `git.commit_on_success`, in which case the last thing
 * a successful pass does is commit them ({@see self::commit()}).
 *
 * **The agent does not decide anything.** A zero exit code gets the work
 * verified, and that is all it buys. The task's box is ticked only once the
 * configured checks have passed — PROJECT.md section 4 read as a sequence, and
 * section G, item 7 read as a condition.
 *
 * **Every exit records what it found.** A pass that throws its way out of a
 * phase still ends with a row saying which phase that was, a blocker naming the
 * next action, and the agent's claim stored as a claim. What it must never do
 * is leave a pass recorded as `running` by a process that has stopped, which is
 * why the body sits inside a `try` whose `catch` records the refusal and whose
 * `finally` writes the attempt up.
 *
 * **A failing check is tried again; nothing else is.** While the configured
 * checks decide against the work and the task's budget still has room, the pass
 * makes another attempt, and that attempt is told what the last one ran into
 * (section G, item 4). The box stays unticked for every one of them. Every
 * other way a pass can go wrong is left alone — see
 * {@see TaskResult::invitesAnotherAttempt()} for which, and why.
 *
 * **A stop is taken between phases.** Nothing in the middle of a phase is
 * abandoned, and nothing a cancelled command said is held against the work: a
 * step that refused while the run was stopping is recorded as the interruption
 * it was, with its own complaint kept as the detail. A run the user interrupted
 * puts the task down at the next phase boundary and records `interrupted`
 * rather than `failed` — resumable, the agent's changes left where they are,
 * attempt counted (PROJECT.md section H, item 4). The last boundary is before
 * the checkbox: once the checks have passed, the few milliseconds left in the
 * pass are spent writing the box, because a pass abandoned between a green
 * suite and the tick is work a user cannot see they have.
 *
 * **A pass that owes only the checklist write is not attempted again at all.**
 * The write to the user's file is the last thing a pass does and the only one
 * that can fail with everything else already done, so it is recorded as a plan
 * before it is made ({@see \Celyes\RalphPhp\State\ChecklistStore}). A pass
 * found with that plan still outstanding goes straight to
 * {@see self::finishTheChecklist()}: no agent, no checks, and no attempt spent
 * — section G, item 8.
 */
final class TaskPass
{
    /**
     * @param VerificationSnapshot $checks the run's frozen checks, read off the
     *        run's row rather than out of the configuration, so that a worker's
     *        edit cannot replace them mid-run (section G, item 3)
     * @param Clock $clock what times the gap between attempts within one pass,
     *        which is the part of the run's time budget no row has been written
     *        for yet
     * @param Interruptions $interruptions where a stop asked for from outside
     *        the process is noticed between phases
     * @param int $forgivenAttempts attempts already recorded against the pass
     *        that this run does not count against the per-task limit — what
     *        `ralph retry TASK-ID` grants. Zero for a `run` and a `resume`,
     *        where the limit means what it says: a task is not tried more than
     *        `limits.attempts_per_task` times because the loop came round
     *        again. A retry is a person asking for another go at one task, and
     *        a retry that refused the commonest thing there is to retry — a
     *        task whose attempts ran out — would be no retry at all. Fixed when
     *        the pass is built, so a retry grants one allowance rather than an
     *        endless one.
     */
    public function __construct(
        private readonly Configuration $configuration,
        private readonly Journal $journal,
        private readonly Workbench $workbench,
        private readonly RunRecord $run,
        private readonly AgentSelection $agent,
        private readonly ExecutionAdapter $adapter,
        private readonly Verifier $verifier,
        private readonly VerificationSnapshot $checks,
        private readonly Secrets $secrets,
        private readonly ?Output $terminal = null,
        private readonly Clock $clock = new SystemClock(),
        private readonly Interruptions $interruptions = new Interruptions(),
        private readonly int $forgivenAttempts = 0,
    ) {
    }

    /**
     * Carry out one task.
     *
     * Returns rather than throws for everything a pass can record: a failing
     * check, a checklist that could not be written and an agent that asked a
     * question are all outcomes, and what to do about them is the loop's
     * decision. What does come out as an exception is a
     * failure to *record* — a state database that cannot be written — because a
     * pass whose outcome was not stored is one nothing can reason about later.
     *
     * Attempts are made here, in a loop, for as long as the checks fail and the
     * budget holds. The task's box is not ticked by any of them, which is the
     * second half of section G, item 4 and needs no code of its own: ticking it
     * is what {@see self::finalize()} does, and verification failing never
     * reaches it.
     *
     * @param ChecklistSnapshot $snapshot the reading the run started from,
     *        which is what an edit made while the agent worked is compared
     *        against
     *
     * @throws RalphException        when the pass's own state could not be recorded
     * @throws InvalidArgumentException when the task is not in the snapshot
     */
    public function execute(Task $task, ChecklistSnapshot $snapshot): TaskResult
    {
        $recorded = $snapshot->find($task->id())
            ?? throw new InvalidArgumentException(sprintf(
                '%s is not in the checklist reading this run started from.',
                $task->id()->value(),
            ));

        $record = $this->open($task, $recorded);

        // Before a budget is measured or an agent is invoked: a pass whose
        // checks have passed and whose checklist write is still outstanding
        // owes one line in a Markdown file. Attempting the task again would
        // re-invoke the agent over work that is already done and verified
        // (section G, item 8).
        $owed = $this->owedChecklistWrite($record);

        if ($owed !== null) {
            return $this->finishTheChecklist($task, $snapshot, $record, $owed);
        }

        $unverified = null;
        $spent = 0.0;

        while (true) {
            $budget = $this->budgetFor($record, $spent);

            // Checked before the log is opened and before an attempt is spent:
            // a task with nothing left to spend on it has not failed again, it
            // was not tried again, and the two must not read the same
            // afterwards. A budget that ran out *between* attempts keeps the
            // last failure as the outcome — the task failed its checks, and
            // reporting a spent limit instead would bury what it failed on.
            if ($budget->isExhausted()) {
                return $unverified ?? $this->spent($task, $record, $budget);
            }

            $log = AttemptLog::open(
                $this->workbench->logs(),
                $record->generation(),
                $record->attempts() + 1,
                $this->terminal,
            );

            $began = $this->clock->now()->getTimestamp();

            try {
                $result = $this->carryOut($task, $snapshot, $record, $budget, $log);
            } finally {
                // Closed before the wipe, and the wipe after the close: the
                // file a successful task's logs are deleted from is the one
                // this handle is open on, and a deletion under an open handle
                // would send the rest of the attempt's notes to an inode
                // nothing can read ({@see self::wipeLogs()}).
                $log->close();
                $this->wipeLogs($record);
            }

            if (!$result->invitesAnotherAttempt()) {
                return $result;
            }

            $unverified = $result;
            $spent += (float) max(0, $this->clock->now()->getTimestamp() - $began);

            // Read back rather than carried: the attempt counter, the phase and
            // the blocker were all written by the attempt that just ended, and
            // the next one's budget is measured against them.
            $record = $this->journal->generations()->get($record->generation());

            $this->announceRetry($task, $record, $result);
        }
    }

    /**
     * What an attempt about to start has left to spend.
     *
     * The run's active seconds are read from its row rather than from the
     * record this pass was handed at construction: the loop adds each task's
     * time to that row as the run goes on, and a pass trusting its own copy
     * would offer the last task of a long run the whole budget again.
     *
     * `$spent` is this pass's own time since, which no row holds yet — the loop
     * writes the pass's elapsed time only once the pass returns, so between two
     * attempts of the same pass this is the only thing keeping the run's bound
     * true.
     *
     * The attempts a retry forgives come off the count rather than being added
     * to the limit, so that what every message quotes is still the configured
     * `limits.attempts_per_task` and not a number this pass invented.
     */
    private function budgetFor(GenerationRecord $record, float $spent): ExecutionBudget
    {
        return ExecutionBudget::of(
            $this->configuration->limits(),
            max(0, $record->attempts() - $this->forgivenAttempts),
            $this->activeSeconds() + $spent,
        );
    }

    /**
     * Active seconds the run has recorded so far.
     *
     * A row that cannot be read falls back to the copy this pass was
     * constructed with, which is stale rather than wrong: a budget measured
     * from it is too generous, and refusing to attempt the task at all over a
     * reading of the clock would be the worse answer.
     */
    /**
     * How this pass's own lines are styled.
     *
     * Read off the terminal rather than kept, for the reason
     * {@see Runner::style()} gives: the styling belongs to the stream, and a
     * pass with no terminal at all — which is most of the test suite — gets
     * plain text.
     */
    private function style(): Style
    {
        return $this->terminal?->style() ?? Style::plain();
    }

    private function activeSeconds(): float
    {
        try {
            return (float) $this->journal->runs()->get($this->run->rowId())->activeSeconds();
        } catch (RalphException) {
            return (float) $this->run->activeSeconds();
        }
    }

    /**
     * Say which part of the work the pass has got to.
     *
     * The four phases of PROJECT.md section D, item 3, named as each is
     * entered, and printed however quietly the run was asked to go. A quiet run
     * does not repeat the agent's output or the notes filed beside it (section
     * K, item 2), and without these it would print a task and then nothing at
     * all for twenty minutes — which is indistinguishable from a run that has
     * hung, and leaves a user with nothing to do but kill it and lose the work.
     * Four lines per attempt is what that costs: the phase a pass is in is one
     * short line, and it is the line that says the loop is still going and
     * which part of its own work it is in.
     *
     * Worded by {@see Phase::describe()} rather than here, so that a phase
     * reads the same while a run is printing it and afterwards when `ralph
     * status` is asked about the pass that stopped in it.
     */
    private function announcePhase(Phase $phase): void
    {
        $this->terminal?->line('  ' . $this->style()->muted($phase->describe()));
    }

    /**
     * Say that the checks failed and another attempt follows.
     *
     * Printed between the attempts rather than left to the run's summary: the
     * user is watching a task being worked on, and a second worker starting
     * with no line to explain it reads as the loop having lost its place.
     */
    private function announceRetry(Task $task, GenerationRecord $record, TaskResult $result): void
    {
        $style = $this->style();

        $this->terminal?->line(sprintf(
            '  %s: %s',
            $style->identifier($task->id()->value()),
            $style->warn(sprintf(
                '%s; attempt %d follows, with the failure as evidence',
                $result->verification()?->describe() ?? 'the checks decided against the work',
                $record->attempts() + 1,
            )),
        ));
    }

    /**
     * One attempt: brief the agent, invoke it, verify what it did, and finish.
     *
     * The phases of section D, item 3 in order, with the stop boundaries of
     * section H, item 4 between them. Everything it does happens in the user's
     * own checkout: there is no workspace to make, so preparing is loading the
     * context, and finishing is the checklist and — for a project that asked for
     * it — the commit after it.
     *
     * @throws RalphException when the attempt's own state could not be recorded
     */
    private function carryOut(
        Task $task,
        ChecklistSnapshot $snapshot,
        GenerationRecord $record,
        ExecutionBudget $budget,
        AttemptLog $log,
    ): TaskResult {
        $attempt = null;
        $verification = null;

        try {
            // Preparing. The workspace is the project itself (section K, item
            // 1), so what there is to prepare is the briefing: the project's
            // own context file and whatever bounded memory the earlier attempts
            // left (section D, item 5).
            $this->announcePhase(Phase::Preparing);

            $workspace = Workspace::at($this->configuration->projectRoot());
            $log->note('workspace ' . $workspace->path());

            $context = $this->workbench->context()->load($this->configuration, $task);

            // Before the attempt is spent: a run stopped while the briefing was
            // being read has not tried the task, and counting an attempt
            // against it would shorten its life for something that was not its
            // doing.
            $this->stopIfInterrupted('the agent was invoked');

            // The attempt is spent here and not before. Everything above can
            // fail with the agent never having been invoked, and an attempt
            // counted against a task whose context could not be read would
            // shorten that task's life for a reason that was not its own.
            $record = $this->journal->generations()->beginAttempt($record);
            $attempt = $this->journal->attempts()->begin($record, $this->run->rowId(), $log->path());

            // Executing.
            $this->announcePhase(Phase::Executing);

            $record = $this->journal->generations()->enterPhase($record, Phase::Executing);
            $attempt = $this->journal->attempts()->enterPhase($attempt, Phase::Executing);

            $result = $this->invoke($task, $record, $attempt, $workspace, $context, $budget, $log);
            $attempt = $this->journal->attempts()->recordClaim($attempt, $result->claim());

            if (!$result->hasCandidate()) {
                return $this->settled($task, $record, $attempt, $result, $log);
            }

            // Asked before the checks rather than after the agent: a stopped
            // worker's result is already cancelled, and running the project's
            // suite against a workspace nobody is going to look at would report
            // the suite as failing for a reason that is the stop's.
            $this->stopIfInterrupted('the checks were run');

            // Verifying: the configured checks, run against the project by
            // something that is not the worker.
            $this->announcePhase(Phase::Verifying);

            $record = $this->journal->generations()->enterPhase($record, Phase::Verifying);
            $attempt = $this->journal->attempts()->enterPhase($attempt, Phase::Verifying);

            $checked = $this->verifier->verify(
                $this->checks->commands(),
                $workspace->path(),
                $log,
                // The run's known secrets, so the excerpt a failing check is
                // recorded with does not carry one into the state store, the
                // next attempt's briefing or `ralph logs` (section I, item 6).
                $this->secrets,
            );

            // Asked again before the verdict is kept, and that is the point of
            // its placement: a stop cancels every command the package starts,
            // so a check cut off halfway reports failure. Recorded as a
            // verification result it would be a false accusation against the
            // work, stored as a row and handed to the next attempt as evidence
            // — so the run gives way here with nothing written about the
            // checks, which is the honest account of a run that stopped while
            // they were still going.
            $this->stopIfInterrupted('the checks had finished');

            $verification = $checked;
            $this->journal->verifications()->record($attempt, $verification);
            $log->note('verification: ' . $verification->describe());

            if (!$verification->passed()) {
                return $this->unverified($task, $record, $attempt, $result, $verification, $budget, $log);
            }

            // The last boundary a stop is taken at. Past this point the pass
            // has earned its box and writing it costs milliseconds, while
            // abandoning it would leave verified work with nothing in the
            // checklist to say so.
            $this->stopIfInterrupted('the task was checked off');

            return $this->finalize($task, $snapshot, $record, $attempt, $result, $verification, $log);
        } catch (InterruptionException $stopped) {
            return $this->interrupted($task, $record, $attempt, $verification, $stopped, $log);
        } catch (RalphException $refusal) {
            // A step that refused while the run was stopping refused *because*
            // the run was stopping: a stop cancels every command the package
            // starts, so "the checks could not be run" would send a reader to
            // look at their project. The step's own words are kept as the
            // detail; what the pass is recorded as is interrupted.
            $interruption = $this->interruptions->requested();

            if ($interruption !== null) {
                return $this->interrupted(
                    $task,
                    $record,
                    $attempt,
                    $verification,
                    InterruptionException::during($interruption, $refusal),
                    $log,
                );
            }

            return $this->refused($task, $record, $attempt, $verification, $refusal, $log);
        } finally {
            $this->remember($record, $attempt);
        }
    }

    /**
     * Open the pass: record the task as read, choose its generation, and get
     * the row it will be worked on through.
     *
     * A pass being continued keeps its history and its attempt count; a
     * reopened task gets a new generation, which is what keeps the completed
     * one intact (PROJECT.md section C, item 8).
     *
     * @throws RalphException when the rows cannot be written
     */
    private function open(Task $task, TaskSnapshot $recorded): GenerationRecord
    {
        $this->journal->tasks()->record($recorded);

        $selection = $this->workbench->passes()->selectFor(
            $task,
            $this->journal->generations()->history(),
        );

        if ($selection->continues() === null) {
            return $this->journal->generations()->start(
                $selection->generation(),
                $recorded,
                AgentRecord::of($this->agent),
                $this->run->rowId(),
            );
        }

        $record = $this->journal->generations()->get($selection->generation());

        // The task's wording may have moved under a pass that is being
        // continued. It is the same work — identity comes from the description
        // — but what was asked for has changed, and the row should say so
        // before the agent is told it.
        $record = $this->journal->generations()->refreshContent($record, $recorded);

        return $this->journal->generations()->assignRun($record, $this->run->rowId());
    }

    /**
     * Invoke the agent for this attempt.
     *
     * The previous attempts' evidence goes with the request, which is the whole
     * point of having kept it: a second attempt that is told nothing about the
     * first is not a second attempt, it is the same one again.
     *
     * The trail rather than the newest row alone, and bounded by
     * {@see EvidenceTrail} rather than by anything assembled here: an attempt
     * that errored or was cancelled recorded nothing the runner observed, and
     * the failing check behind it is still why the task is not done
     * (section G, item 4).
     */
    private function invoke(
        Task $task,
        GenerationRecord $record,
        AttemptRecord $attempt,
        Workspace $workspace,
        AttemptContext $context,
        ExecutionBudget $budget,
        AttemptLog $log,
    ): ExecutionResult {
        $evidence = EvidenceTrail::of($this->journal->attempts()->recallFor($record, EvidenceTrail::ROWS));

        $request = new ExecutionRequest(
            $this->agent,
            $record->generation(),
            $attempt->number(),
            $task,
            $workspace,
            $context,
            $budget,
            $evidence,
            $log,
        );

        $log->note($this->agent->describe() . ': ' . $request->summary());

        return $this->adapter->execute($request);
    }

    /**
     * The end of a pass whose work the checks passed.
     *
     * PROJECT.md section G, item 7 in both its halves. The condition first: the
     * checks are read off the evidence as one reading
     * ({@see CompletionEvidence::unmet()}) before the checklist is touched, so
     * what permits the tick is a question asked here rather than a property of
     * how the pass happened to arrive. The sequence above already guarantees
     * it, which is exactly why the reading is cheap and worth having: the one
     * write this package makes to a file the user owns should not depend on
     * nobody ever reordering the code above it.
     *
     * Then the record: every fact the tick rests on is kept together beside the
     * attempt's logs, because by the end of a pass they are spread across the
     * verification rows, the generation's columns, the attempt's claim and a
     * line in a Markdown file, and none of those answers "why is this ticked
     * off" on its own.
     *
     * The rest of the order is not interchangeable either. The checklist is
     * reconciled before it is written, because an edit to the task under the
     * pass means a tick would be applied to work nobody asked for. The box is
     * ticked before the pass is completed, because a complete pass whose box
     * could not be written is the one case that must be recognisable
     * afterwards as needing only the write. And the commit, where the project
     * asked for one, is last of all: it is the only step here whose failure
     * takes nothing back, so everything that can decide the task has already
     * decided it by then ({@see self::commit()}).
     */
    private function finalize(
        Task $task,
        ChecklistSnapshot $snapshot,
        GenerationRecord $record,
        AttemptRecord $attempt,
        ExecutionResult $result,
        VerificationReport $verification,
        AttemptLog $log,
    ): TaskResult {
        $this->announcePhase(Phase::Finalizing);

        $record = $this->journal->generations()->enterPhase($record, Phase::Finalizing);
        $attempt = $this->journal->attempts()->enterPhase($attempt, Phase::Finalizing);

        $evidence = CompletionEvidence::of(
            $record,
            $task->description(),
            $attempt->number(),
            $verification,
            $result->claim(),
            $this->configuration->tasksPath(),
        );

        // The conditions before the reconciliation, and both before the write:
        // whether the task moved under the pass does not matter about work that
        // did not earn a tick in the first place.
        $blocker = $this->unearned($evidence) ?? $this->movedUnderUs($task, $snapshot);

        if ($blocker === null) {
            $written = $this->tick($task, $record, $log);

            if ($written instanceof Blocker) {
                $blocker = $written;
            } else {
                $evidence = $evidence->ticked($written);
            }
        }

        if ($blocker !== null) {
            $log->note('not checked off: ' . $blocker->reason());

            return $this->stopped(
                $task,
                $this->journal->generations()->block($record, $blocker),
                $this->journal->attempts()->finish(
                    $attempt,
                    AttemptOutcome::Candidate,
                    LifecycleState::Blocked,
                    $result->exitCode(),
                    $this->milliseconds($result),
                    evidence: $evidence->evidence(),
                    blocker: $blocker,
                ),
                $verification,
                $blocker->reason(),
                $this->keep($evidence, $record, $attempt, $log),
            );
        }

        $this->journal->tasks()->markVerified($task->id());
        $record = $this->journal->generations()->complete($record);
        $attempt = $this->journal->attempts()->finish(
            $attempt,
            AttemptOutcome::Candidate,
            LifecycleState::Completed,
            $result->exitCode(),
            $this->milliseconds($result),
        );

        // Last of all, and only for a project that asked for it. Everything the
        // task is judged on is already durable, so a commit that cannot be made
        // costs a commit and nothing else ({@see Committer}).
        $commit = $this->commit($record, $task->description(), $attempt->number(), $verification, $log);

        return TaskResult::of(
            $task,
            $this->journal->generations()->find($record->generation()) ?? $record,
            $attempt,
            $verification,
            true,
            $this->whereTheWorkIs($commit),
            $this->keep($evidence->committed($commit), $record, $attempt, $log),
        );
    }

    /**
     * Commit the task's changes, when the project has asked for that.
     *
     * PROJECT.md section K's `git.commit_on_success`. The decision belongs to
     * {@see Committer} — whether the setting is on, whether the pass is one that
     * succeeded, whether there is anything to commit — and the only thing
     * decided here is *when it is asked*, which is the part that has to be
     * right: after the checks, after the pass's row is completed and after the
     * box in the user's checklist is written, so that a commit is made only for
     * work this package has already stood behind, and so that the commit
     * contains the ticked box for a project whose checklist is tracked.
     *
     * The row is re-read by the committer rather than taken on trust, for the
     * same reason {@see self::wipeLogs()} re-reads it: whether a pass may be
     * committed turns on the pass being completed, and the row is where that
     * became true.
     *
     * A commit is never a reason for a task to fail, so nothing here raises:
     * a refusal is a line on the attempt's log, a line on the terminal, and a
     * fact in the completion record.
     */
    private function commit(
        GenerationRecord $record,
        string $description,
        ?int $attempt,
        ?VerificationReport $verification,
        AttemptLog $log,
    ): Commit {
        $committer = $this->workbench->committer();

        if (!$committer->isEnabled()) {
            return Commit::none(CommitRefusal::Configured);
        }

        // No phase of its own: the commit happens within finalizing, which the
        // pass has already announced, and {@see Phase} has had no `committing`
        // case since the package stopped owning a branch per task. What is
        // worth a line is the commit itself, below.
        $current = $this->journal->generations()->find($record->generation()) ?? $record;

        $commit = $committer->commit(
            $current,
            CommitMessage::forTask(
                $current->generation(),
                $description,
                $attempt,
                $current->agent(),
                $verification,
                $this->run->runId(),
            ),
            $log,
        );

        if ($commit->isWorthReporting()) {
            $style = $this->style();

            // Said however quietly the run was asked to go, because a commit is
            // a change to the project's history and a refusal is a commit a
            // project asked for and did not get — neither is commentary. The
            // exception is a verbose run, which has already seen it: the note
            // the committer wrote to the attempt's log above is echoed by that
            // log's terminal sink, and saying it twice in different words would
            // read as two things having happened.
            if (!($this->terminal?->isVerbose() ?? false)) {
                $this->terminal?->line('  ' . ($commit->wasMade()
                    ? $style->muted($commit->describe())
                    : $style->warn($commit->describe())));
            }

            // The advice, which only a refusal has, and which every run gets:
            // what to do about work Git would not take is the line a user needs
            // most and the one the log does not carry.
            foreach ($commit->hints() as $hint) {
                $this->terminal?->line('  ' . $style->muted($hint));
            }
        }

        return $commit;
    }

    /**
     * Where a finished task's work ended up, for the loop's result line.
     */
    private function whereTheWorkIs(Commit $commit): string
    {
        if ($commit->wasMade()) {
            return sprintf('verified, and committed as %s', (string) $commit->shortSha());
        }

        if ($commit->refusal() === CommitRefusal::Refused) {
            return 'verified in the working tree; the commit was refused';
        }

        return 'verified in the working tree';
    }

    /**
     * Refuse a tick the pass has not earned, with what is missing.
     *
     * Blocked rather than failed when it happens: nothing here is a failing
     * check, so there is nothing a further attempt would be told that it does
     * not already know.
     */
    private function unearned(CompletionEvidence $evidence): ?Blocker
    {
        if ($evidence->isEarned()) {
            return null;
        }

        return Blocker::raised($evidence->summary(), implode(' ', $evidence->hints()));
    }

    /**
     * Keep the completion's evidence, and say on the log what it holds.
     *
     * Written for a refusal as well as for a tick: a pass that reached the end
     * and found a condition unmet is the case most worth being able to read
     * afterwards. The record is a copy of facts the state store already holds,
     * so a write that fails is noted and nothing about the outcome changes.
     */
    private function keep(
        CompletionEvidence $evidence,
        GenerationRecord $record,
        AttemptRecord $attempt,
        AttemptLog $log,
    ): CompletionEvidence {
        return $this->workbench->completions()->record(
            $evidence,
            $this->workbench->logs()->completionRecord($record->generation(), $attempt->number()),
            $log,
        );
    }

    /**
     * Tick the task's box, recording the write before making it.
     *
     * The plan goes in the state store first, which is what PROJECT.md
     * section G, item 8 turns on: the implementation and the commit are already
     * durable by the time this runs, so a checklist that cannot be written is a
     * pass pending its finalization rather than a lost pass, and the row is
     * what makes that recognisable afterwards. Without it, a pass blocked on an
     * unwritable file and a pass blocked on a question the agent asked are the
     * same row in `generations`.
     *
     * The edit is returned rather than discarded because the completion record
     * names the line it changed, which is the one part of the evidence that
     * exists nowhere else.
     *
     * @throws RalphException when the plan cannot be recorded, which is a
     *         failure to record and not a failed write: the box is left alone
     *         rather than ticked with nothing saying so
     */
    private function tick(Task $task, GenerationRecord $record, AttemptLog $log): CheckboxEdit|Blocker
    {
        return $this->apply($task, $record, $this->plan($task, $record, $log), $log);
    }

    /**
     * Record what the run means to write, before the file is touched.
     *
     * The checklist is hashed as it reads now rather than as the run first read
     * it: this is the state the write is about to be applied to, and it is what
     * the write itself is then made conditional on, so the document that lands
     * is the document this row describes plus one character (section H,
     * item 8). The task's own hash goes with it for the same reason — a retry
     * must be able to tell "the same write, not yet made" from "a different
     * task on that line now".
     *
     * A write that was already owed and whose file has moved since is noted
     * before the row is refreshed. It is not a refusal: an edit elsewhere in
     * the document is the user's own and is preserved by writing the box
     * against the file as it now reads, and an edit to *this task* is caught by
     * {@see self::movedUnderUs()} instead, which runs before any of this. What
     * would be wrong is to say nothing and leave the row claiming a reading of
     * the file that nobody would recognise.
     *
     * @throws RalphException when the checklist cannot be read, or the plan
     *         cannot be recorded
     */
    private function plan(Task $task, GenerationRecord $record, AttemptLog $log): ChecklistUpdate
    {
        $checklistHash = ChecklistFile::hash(ChecklistFile::read($this->configuration->tasksFile()));
        $owed = $this->journal->checklists()->outstandingFor($record);

        if ($owed !== null && !$owed->describes($checklistHash)) {
            $log->note(sprintf(
                '%s has been edited since this write was planned; the box is written against the file '
                    . 'as it now reads and the edit is kept',
                $this->configuration->tasksPath(),
            ));
        }

        return $this->journal->checklists()->plan(
            $record,
            $this->run->rowId(),
            $this->configuration->tasksPath(),
            $checklistHash,
            TaskSnapshot::hash($task->description(), $task->details()),
        );
    }

    /**
     * Make the planned write, and settle its row either way.
     *
     * The write is conditional on the reading the row was just recorded with,
     * so the bytes that land are the bytes it describes plus one character:
     * a checklist somebody edits in the moment between the plan and the rename
     * is seen, and their edit is left alone rather than overwritten by a
     * document derived from the file as it read before it (section H, item 8).
     *
     * The three failures are kept apart because they call for different things.
     * A {@see FilesystemException} is the file saying no — unwritable, full,
     * a rename that could not happen — and the plan stays outstanding, because
     * the work is done and retrying the write unchanged is exactly right.
     * A {@see ChecklistConflictException} is somebody else's edit arriving
     * mid-write: nothing was written, the plan stays outstanding too, and the
     * next run writes the box against the file as it then reads — the work must
     * not be repeated over a save in a text editor.
     * A {@see ChecklistException} means what the plan was made against has
     * changed, and retrying it would tick a line nobody asked about, so the
     * plan is closed and the pass stops for reconciliation.
     *
     * @throws RalphException when the row cannot be settled
     */
    private function apply(
        Task $task,
        GenerationRecord $record,
        ChecklistUpdate $planned,
        AttemptLog $log,
    ): CheckboxEdit|Blocker {
        try {
            $edit = $this->workbench->checkboxes()->tick(
                $this->configuration,
                $task->id(),
                $planned->expectedHash(),
            );
        } catch (ChecklistConflictException $edited) {
            $owed = $this->journal->checklists()->deferred($planned, $edited->getMessage());
            $log->note('pending finalization: ' . $owed->describe());

            return $this->editedUnderUs($record, $edited);
        } catch (FilesystemException $refused) {
            $owed = $this->journal->checklists()->deferred($planned, $refused->getMessage());
            $log->note('pending finalization: ' . $owed->describe());

            return $this->pendingFinalization($record, $refused);
        } catch (ChecklistException $changed) {
            $this->journal->checklists()->abandoned($planned, $changed->getMessage());

            return Blocker::raised(
                'the task is done, but its box could not be ticked: ' . $changed->getMessage(),
                sprintf(
                    'The agent\'s changes are left in the working tree and the work is not repeated. '
                        . 'Reconcile %s against the task this pass was given, then run `ralph retry %s`.',
                    $this->configuration->tasksPath(),
                    $task->id()->value(),
                ),
            );
        }

        $this->journal->checklists()->applied($planned, ChecklistFile::hash($edit->markdown()));

        return $edit;
    }

    /**
     * A pass that earned its tick and could not write it.
     *
     * The next action is the whole point of the state: a person makes the file
     * writable and resumes, and what resumes is the write and nothing else.
     */
    private function pendingFinalization(GenerationRecord $record, RalphException $failure): Blocker
    {
        return Blocker::raised(
            'the task is done, but its box could not be ticked: ' . $failure->getMessage(),
            sprintf(
                'The agent\'s changes are left in the working tree and the work is not repeated: the '
                    . 'pass is pending finalization, and a resume writes only the box. Make %s '
                    . 'writable, then run `ralph resume`.',
                $this->configuration->tasksPath(),
            ),
        );
    }

    /**
     * A pass that earned its tick and found the checklist being edited.
     *
     * The same pending finalization as an unwritable file — the write is still
     * owed and still the only thing owed — with a different next action, since
     * there is nothing to fix: somebody saved the file, their save is intact,
     * and running again writes the box into it. Said explicitly, because a user
     * who reads that a checkbox write was refused will otherwise go looking for
     * what they lost.
     */
    private function editedUnderUs(GenerationRecord $record, ChecklistConflictException $edited): Blocker
    {
        return Blocker::raised(
            'the task is done, but its box was not ticked: ' . $edited->getMessage(),
            sprintf(
                'The edit to %s was kept and nothing was overwritten. The agent\'s changes are left in '
                    . 'the working tree and the work is not repeated: the pass is pending '
                    . 'finalization, and a resume writes only the box, against the checklist as it '
                    . 'then reads.',
                $this->configuration->tasksPath(),
            ),
        );
    }

    /**
     * The checklist write this pass still owes, or null when it owes none.
     *
     * An outstanding plan is the whole of the answer, and it is why the plan is
     * recorded before the file is touched ({@see self::plan()}): the row exists
     * only for a pass whose checks had already passed, and it is still
     * `pending` only if the write never landed. A pass interrupted before the
     * checks has work to redo and no plan; a pass with a plan outstanding owes
     * a line in a file.
     *
     * @throws RalphException when the rows cannot be read
     */
    private function owedChecklistWrite(GenerationRecord $record): ?ChecklistUpdate
    {
        return $this->journal->checklists()->outstandingFor($record);
    }

    /**
     * Finish a pass that owes nothing but the write to the user's checklist.
     *
     * PROJECT.md section G, item 8's second half. The work is done and the
     * checks have passed, so nothing here invokes the agent or runs a check,
     * and no attempt is spent: a read-only file must not be able to exhaust the
     * budget of work that has already passed. The agent's log is reopened
     * rather than replaced, so the retry reads as the end of the attempt that
     * earned it.
     *
     * The task is still reconciled first. A pass can sit pending finalization
     * for as long as it takes someone to notice, and in that time the task may
     * have been reworded or removed — in which case the planned write is closed
     * rather than applied to whatever is on that line now.
     *
     * @throws RalphException when the outcome cannot be recorded
     */
    private function finishTheChecklist(
        Task $task,
        ChecklistSnapshot $snapshot,
        GenerationRecord $record,
        ChecklistUpdate $owed,
    ): TaskResult {
        $attempt = $this->journal->attempts()->latestFor($record);
        $log = $this->reopen($record, $attempt);

        try {
            $log->note('resuming finalization: ' . $owed->describe());
            $this->announceFinalization($task, $record, $owed);

            return $this->writeTheBox(
                $task,
                $snapshot,
                $this->journal->generations()->resumeFinalizing($record),
                $attempt,
                $attempt === null ? null : $this->journal->verifications()->reportFor($attempt),
                $owed,
                'the box was written; the checks are the ones this pass already recorded',
                $log,
            );
        } finally {
            $log->close();
            $this->wipeLogs($record);
        }
    }

    /**
     * Tick the box and finish a pass that was resumed rather than attempted.
     *
     * Kept apart from {@see self::finalize()} so that the one write this
     * package makes to a file the user owns is made the same way whether the
     * pass earned it a moment ago or a run ago. The task is reconciled first
     * either way: a pass can sit owing its write for as long as it takes
     * someone to notice, and in that time the task may have been reworded or
     * removed — in which case nothing is applied to whatever is on that line
     * now.
     *
     * Reconciled against the plan as well as against the snapshot, because on
     * a resume they answer different questions. The snapshot is this run's
     * reading, so an edit made between the runs is already in it and compares
     * equal; the plan was recorded by the run that did the work, and what it
     * holds is what the task said when the checks passed against it
     * ({@see self::editedWhileOwed()}).
     *
     * @param ChecklistUpdate|null $owed the write already planned, when one
     *        was; {@see self::plan()} records one when the time comes
     *
     * @throws RalphException when the outcome cannot be recorded
     */
    private function writeTheBox(
        Task $task,
        ChecklistSnapshot $snapshot,
        GenerationRecord $record,
        ?AttemptRecord $attempt,
        ?VerificationReport $verification,
        ?ChecklistUpdate $owed,
        string $summary,
        AttemptLog $log,
    ): TaskResult {
        $blocker = $this->movedUnderUs($task, $snapshot) ?? $this->editedWhileOwed($task, $record, $owed);

        if ($blocker !== null) {
            if ($owed !== null) {
                $this->journal->checklists()->abandoned($owed, $blocker->reason());
            }
        } else {
            // The same plan-then-write as a first-time finalization:
            // {@see self::plan()} reuses an outstanding row rather than adding
            // to it, so a retry refreshes what the write is about to be applied
            // against instead of recording a second claim on the same line.
            $written = $this->tick($task, $record, $log);
            $blocker = $written instanceof Blocker ? $written : null;
        }

        if ($blocker !== null) {
            $log->note('still not checked off: ' . $blocker->reason());

            return $this->stopped(
                $task,
                $this->journal->generations()->block($record, $blocker),
                $attempt,
                $verification,
                $blocker->reason(),
            );
        }

        $this->journal->tasks()->markVerified($task->id());
        $record = $this->journal->generations()->complete($record);

        // The same commit a first-time finalization makes, for the same reason:
        // the pass is completed here, and a project that asked for one commit
        // per finished task should not lose it because the box was written a run
        // later than the checks that earned it.
        $commit = $this->commit($record, $task->description(), $attempt?->number(), $verification, $log);

        return TaskResult::of(
            $task,
            $this->journal->generations()->find($record->generation()) ?? $record,
            $attempt,
            $verification,
            true,
            $commit->wasMade() ? $summary . ', and committed as ' . (string) $commit->shortSha() : $summary,
        );
    }

    /**
     * Refuse a write whose task has been rewritten since it was earned.
     *
     * The second of section H, item 8's source-content checks, and the one that
     * only a resume can need: the box's own line may have been left alone while
     * the acceptance criteria indented under it were rewritten, and a checklist
     * write made from the plan would then record a verified completion against
     * criteria nothing was ever checked against. The run that did the work
     * wrote down what the task said at the time, so that is what this compares
     * — the reading this run started from already contains the edit and would
     * find nothing wrong with it.
     *
     * Blocked rather than retried, like every other way the plan's subject can
     * change: the agent's changes stay in the working tree and are not asked
     * for again, and what has to happen is a person deciding whether the work
     * still satisfies the task as it now reads.
     */
    private function editedWhileOwed(Task $task, GenerationRecord $record, ?ChecklistUpdate $owed): ?Blocker
    {
        if ($owed === null || $owed->stillDescribes(TaskSnapshot::hash($task->description(), $task->details()))) {
            return null;
        }

        return Blocker::raised(
            sprintf(
                'the task is done, but %s states it differently now than when its checks passed, so its '
                    . 'box was not ticked',
                $this->configuration->tasksPath(),
            ),
            sprintf(
                'The edit was kept and nothing was overwritten. The agent\'s changes are left in the '
                    . 'working tree and the work is not repeated: decide whether it satisfies the task '
                    . 'as it now reads, then run `ralph retry %s`.',
                $task->id()->value(),
            ),
        );
    }

    /**
     * Reopen the log of the attempt that earned the work being resumed.
     *
     * Reopened rather than replaced, so the retry reads as the end of the
     * attempt that did the work instead of as an attempt of its own. A pass
     * with no attempt recorded has no log to append to and says what it is
     * doing on the terminal alone.
     */
    private function reopen(GenerationRecord $record, ?AttemptRecord $attempt): AttemptLog
    {
        if ($attempt === null) {
            return AttemptLog::toTerminal($this->terminal);
        }

        return AttemptLog::open(
            $this->workbench->logs(),
            $record->generation(),
            $attempt->number(),
            $this->terminal,
        );
    }

    /**
     * Say that the pass is being finished rather than attempted.
     *
     * Worth a line of its own: a run that prints a task and then neither a
     * worker's output nor a check reads as the loop having skipped it, when in
     * fact it is doing the one thing the task still needed.
     */
    private function announceFinalization(Task $task, GenerationRecord $record, ChecklistUpdate $owed): void
    {
        $style = $this->style();

        $this->terminal?->line(sprintf(
            '  %s: %s',
            $style->identifier($task->id()->value()),
            $style->muted(sprintf(
                '%s; writing only the box, the work is already done and verified',
                $owed->state()->describe(),
            )),
        ));
    }

    /**
     * Whether the task is still the work this pass was given.
     *
     * Read fresh from the file rather than from the run's snapshot, which is
     * the point: the user may have reworded or deleted the task while the agent
     * was working, and a tick applied to a line that now says something else is
     * worse than no tick at all (PROJECT.md section C, item 7).
     */
    private function movedUnderUs(Task $task, ChecklistSnapshot $snapshot): ?Blocker
    {
        try {
            $current = $this->workbench->checklist()->read($this->configuration);
            $reconciliation = $this->workbench->reconciler()->reconcile($snapshot, $task->id(), $current);
        } catch (RalphException $unreadable) {
            return Blocker::raised(
                'the task file could not be read back before the box was ticked: ' . $unreadable->getMessage(),
                sprintf('Fix %s, then run `ralph resume`.', $this->configuration->tasksPath()),
            );
        }

        if (!$reconciliation->requiresPause()) {
            return null;
        }

        return Blocker::raised(
            $reconciliation->reason(),
            $reconciliation->hints()[0] ?? 'Reconcile the task file, then run `ralph resume`.',
        );
    }

    /**
     * An agent that blocked, errored, timed out, or was cancelled.
     *
     * The outcome decides the state — that is what
     * {@see AttemptOutcome::settles()} is — and the state is recorded with
     * whatever the agent left behind as evidence for the next attempt.
     */
    private function settled(
        Task $task,
        GenerationRecord $record,
        AttemptRecord $attempt,
        ExecutionResult $result,
        AttemptLog $log,
    ): TaskResult {
        $state = $result->settles() ?? LifecycleState::Failed;
        $blocker = $result->blocker();

        $attempt = $this->journal->attempts()->finish(
            $attempt,
            $result->outcome(),
            $state,
            $result->exitCode(),
            $this->milliseconds($result),
            evidence: $result->evidence(),
            blocker: $blocker,
        );

        $record = match ($state) {
            LifecycleState::Blocked => $this->journal->generations()->block(
                $record,
                $blocker ?? Blocker::raised(
                    'the agent stopped and asked for human input',
                    sprintf('Read `ralph logs %s`, answer it, then run `ralph retry %s`.', $task->id()->value(), $task->id()->value()),
                ),
            ),
            LifecycleState::Interrupted => $this->journal->generations()->interrupt($record),
            default => $this->journal->generations()->fail($record, $blocker),
        };

        $log->note('the agent returned ' . $result->describe());

        return $this->stopped($task, $record, $attempt, null, $result->describe());
    }

    /**
     * A candidate implementation the checks decided against.
     *
     * The task stays unchecked and the evidence is stored for the next attempt
     * to read. Nothing is undone: whoever looks at why a check failed needs the
     * files that failed it, and they are where the agent left them.
     *
     * **The next action depends on whether this was the last attempt allowed.**
     * While the budget holds, another attempt follows inside this pass and a
     * person reading the row is being told what they could do instead. Once it
     * is spent there is no next attempt to wait for, and telling a user to
     * retry would send them into
     * {@see \Celyes\RalphPhp\Tasks\GenerationStart::Continued} — the same
     * pass, with the same spent attempts, stopping again without invoking the
     * agent. What actually gets another attempt out of it is a higher limit or
     * a restated task, and section H, item 9 is about saying so rather than
     * saying something that sounds like advice.
     *
     * @param ExecutionBudget $budget what this attempt was given, which is also
     *        what says whether it was the last one
     */
    private function unverified(
        Task $task,
        GenerationRecord $record,
        AttemptRecord $attempt,
        ExecutionResult $result,
        VerificationReport $verification,
        ExecutionBudget $budget,
        AttemptLog $log,
    ): TaskResult {
        $blocker = Blocker::raised(
            'verification failed: ' . $verification->describe(),
            !$budget->isLastAttempt()
                ? sprintf(
                    'The agent\'s changes are left in the working tree for inspection — read them with '
                    . '`git diff`. Fix them, or run `ralph retry %s` to let the agent try again with '
                    . 'the failure as evidence.',
                    $task->id()->value(),
                )
                : $this->nothingLeftToTry($task, $budget),
        );

        $attempt = $this->journal->attempts()->finish(
            $attempt,
            AttemptOutcome::Candidate,
            LifecycleState::Failed,
            $result->exitCode(),
            $this->milliseconds($result),
            evidence: $verification->evidence(),
            blocker: $blocker,
        );

        $log->note('not verified; the task stays unchecked');

        return $this->stopped(
            $task,
            $this->journal->generations()->fail($record, $blocker),
            $attempt,
            $verification,
            $blocker->reason(),
        );
    }

    /**
     * What to do about a task whose attempts are spent.
     *
     * Both halves of the honest answer. Whatever the agent did is still in the
     * working tree — nothing was undone and nothing was committed — and nothing
     * was checked off. And another pass needs something to change first: a
     * retry continues this generation and inherits its attempt count
     * ({@see \Celyes\RalphPhp\Tasks\GenerationStart::keepsAttemptCount()}),
     * so the two things that do work are a higher limit or a restated task,
     * which is new work with a generation of its own.
     */
    private function nothingLeftToTry(Task $task, ExecutionBudget $budget): string
    {
        return sprintf(
            'The agent\'s changes are left in the working tree, and nothing was checked off. The '
            . 'attempt limit of %d per task is spent, and a retry continues this pass rather than '
            . 'starting a new one: raise `limits.attempts_per_task`, or restate the task in %s, then '
            . 'run `ralph run` again. `ralph logs %s` has what the checks said.',
            $budget->attempts(),
            $this->configuration->tasksPath(),
            $task->id()->value(),
        );
    }

    /**
     * Give way, if a stop has been asked for.
     *
     * Called at the phase boundaries of PROJECT.md section H, item 4 and
     * nowhere inside one: a step that is halfway through writing a row or a
     * file finishes it, because an interruption is a reason to stop doing more
     * work and never a reason to leave less of a record.
     *
     * @param string $next what would happen next, for the message a user reads
     *
     * @throws InterruptionException when the run has been asked to stop
     */
    private function stopIfInterrupted(string $next): void
    {
        $interruption = $this->interruptions->requested();

        if ($interruption !== null) {
            throw InterruptionException::before($interruption, $next);
        }
    }

    /**
     * A pass the user stopped.
     *
     * `interrupted` and not `failed`, which is the whole reason this is not
     * {@see self::refused()}: nothing was wrong with the work, the attempt is
     * still retryable ({@see AttemptOutcome::Cancelled}), whatever the agent
     * wrote is left where it is, and `ralph resume` continues from the phase on
     * the row.
     *
     * The attempt is closed if one had been begun — a stop between the briefing
     * and the agent leaves none — and the evidence says what stopped
     * it rather than what was wrong with it, because the next attempt reads
     * this trail and being told about a Ctrl+C would teach it nothing about the
     * task.
     *
     * @throws RalphException when the interruption cannot itself be recorded,
     *         in which case there is nothing useful left to do with it
     */
    private function interrupted(
        Task $task,
        GenerationRecord $record,
        ?AttemptRecord $attempt,
        ?VerificationReport $verification,
        InterruptionException $stopped,
        AttemptLog $log,
    ): TaskResult {
        $log->note($stopped->getMessage());

        $current = $this->journal->generations()->find($record->generation()) ?? $record;
        $phase = $current->phase();

        if ($attempt !== null) {
            $open = $this->journal->attempts()->get($current, $attempt->number());

            if ($open !== null && !$open->isFinished()) {
                $attempt = $this->journal->attempts()->finish(
                    $open,
                    AttemptOutcome::Cancelled,
                    LifecycleState::Interrupted,
                    evidence: FailureEvidence::of(
                        sprintf(
                            'the run was stopped during %s',
                            $phase === null ? 'the pass' : $phase->value,
                        ),
                        $stopped->getMessage(),
                    ),
                );
            }
        }

        return $this->stopped(
            $task,
            $this->interrupting($current),
            $attempt,
            $verification,
            $stopped->getMessage(),
        );
    }

    /**
     * Record the pass as interrupted, where its row can still move there.
     *
     * The guard is the same one {@see self::failing()} needs and for the same
     * reason: a row a step has already closed keeps the state that step
     * decided, because the first reason a pass stopped is the true one.
     *
     * @throws RalphException when the row cannot be written
     */
    private function interrupting(GenerationRecord $record): GenerationRecord
    {
        return $record->state()->canTransitionTo(LifecycleState::Interrupted)
            ? $this->journal->generations()->interrupt($record)
            : $record;
    }

    /**
     * A step that refused.
     *
     * Everything the steps and the stores raise comes here: a context file
     * that cannot be read, a check command that is not installed, a row that
     * cannot be written. The pass fails with the refusal as the blocker's
     * reason and the phase it happened in left on the row, which together are
     * what `ralph logs` prints and what tells a reviewer where to look.
     *
     * @throws RalphException when the failure cannot itself be recorded, in
     *         which case there is nothing useful left to do with it
     */
    private function refused(
        Task $task,
        GenerationRecord $record,
        ?AttemptRecord $attempt,
        ?VerificationReport $verification,
        RalphException $refusal,
        AttemptLog $log,
    ): TaskResult {
        $log->note('stopped: ' . $refusal->getMessage());

        $current = $this->journal->generations()->find($record->generation()) ?? $record;

        $blocker = Blocker::raised(
            $refusal->getMessage(),
            $refusal->hints()[0] ?? sprintf('Run `ralph logs %s` for the whole attempt.', $task->id()->value()),
        );

        if ($attempt !== null) {
            $open = $this->journal->attempts()->get($current, $attempt->number());

            if ($open !== null && !$open->isFinished()) {
                $phase = $current->phase();

                $attempt = $this->journal->attempts()->finish(
                    $open,
                    AttemptOutcome::Error,
                    LifecycleState::Failed,
                    evidence: FailureEvidence::of(
                        sprintf('%s refused', $phase === null ? 'the pass' : $phase->value),
                        $refusal->getMessage(),
                    ),
                );
            }
        }

        return $this->stopped(
            $task,
            $this->failing($current, $blocker),
            $attempt,
            $verification,
            $refusal->getMessage(),
        );
    }

    /**
     * A task with nothing left to spend on it.
     *
     * Not a failure of this pass — it never started one — and not a new row:
     * the recorded pass keeps its history, and the loop reports why the task
     * was passed over. Which limit ran out is {@see ExecutionBudget::exhausted()},
     * and it is quoted rather than guessed at.
     */
    private function spent(Task $task, GenerationRecord $record, ExecutionBudget $budget): TaskResult
    {
        $blocker = Blocker::raised(
            sprintf('%s is spent, and the task was passed over', $budget->exhausted() ?? 'the budget for this task'),
            $budget->attemptsRemaining() < 1
                ? $this->nothingLeftToTry($task, $budget)
                : sprintf(
                    'The run\'s own time budget ran out rather than this task\'s attempts: run '
                    . '`ralph run` again to carry on with it, or read `ralph logs %s` first.',
                    $task->id()->value(),
                ),
        );

        return $this->stopped(
            $task,
            $this->failing($record, $blocker),
            null,
            null,
            $blocker->reason(),
        );
    }

    /**
     * Record the pass as failed, where the lifecycle has somewhere to go.
     *
     * `failed` is an open state — a failed task can be attempted again — but it
     * is not a state a pass can move to from itself, and a pass that ran out of
     * attempts after a failing check is exactly that: already failed, and now
     * being passed over. Its first blocker is the true one, so the row is left
     * saying what the checks said rather than that the runner declined to try
     * again; the reason the loop prints says the rest.
     *
     * @throws RalphException when the row cannot be written
     */
    private function failing(GenerationRecord $record, ?Blocker $blocker): GenerationRecord
    {
        return $record->state()->canTransitionTo(LifecycleState::Failed)
            ? $this->journal->generations()->fail($record, $blocker)
            : $record;
    }

    /**
     * A pass that ended without the box being ticked.
     */
    private function stopped(
        Task $task,
        GenerationRecord $record,
        ?AttemptRecord $attempt,
        ?VerificationReport $verification,
        string $reason,
        ?CompletionEvidence $completion = null,
    ): TaskResult {
        return TaskResult::of($task, $record, $attempt, $verification, false, $reason, $completion);
    }

    /**
     * Write the attempt up for the next one to read.
     *
     * The row is read back rather than taken from the variable, because this
     * runs in a `finally` and the finished row is the one worth summarising.
     * Nothing here treats the note as state: the agent's claim stays marked as
     * a claim, which is {@see AttemptSummary}'s job and PROJECT.md section D,
     * item 6's requirement.
     */
    private function remember(GenerationRecord $record, ?AttemptRecord $attempt): void
    {
        if ($attempt === null) {
            return;
        }

        try {
            $finished = $this->journal->attempts()->get($record, $attempt->number()) ?? $attempt;
            $this->workbench->memory()->record(AttemptSummary::of($record->generation(), $finished));
        } catch (RalphException $failure) {
            // A memory note is an aid to the next attempt, not a record of what
            // happened — the state store already has that. Losing one must not
            // turn a finished pass into a failed one.
            $this->terminal?->diagnosticLine(
                ($this->terminal?->diagnosticStyle() ?? Style::plain())->warn(
                    'note: the attempt summary could not be written — ' . $failure->getMessage(),
                ),
            );
        }
    }

    /**
     * Delete this pass's own logs, when the project has asked for that.
     *
     * PROJECT.md section K, item 11. The decision belongs to
     * {@see \Celyes\RalphPhp\Log\LogWiper} — which pass is eligible, which
     * files are, and when the deletion may be written down — and the only thing
     * decided here is *when it is asked*, which is the part the item makes a
     * precondition: after the attempt's log has been closed, and so after the
     * checks, the pass's row and the write to the user's checklist are all
     * durable. A pass that ended any other way is refused by the wiper, so this
     * is safe to call from the ordinary end of an attempt as well as from a
     * resumed finalization.
     *
     * The row is re-read rather than taken from the caller: whether a pass's
     * logs may go turns on the pass being completed, and the row is where that
     * became true.
     *
     * Nothing is noted on the attempt's log, which is closed by now and is
     * usually one of the files being deleted; the terminal is where a user sees
     * what went. A wipe that cannot be carried out is reported and changes
     * nothing else about the task — the work is earned and kept either way, and
     * the files that were not deleted are deleted by the next run that looks.
     *
     * @return LogWipe|null what was decided, or null when the pass's row could
     *         no longer be read or the wipe could not be carried out at all
     */
    private function wipeLogs(GenerationRecord $record): ?LogWipe
    {
        try {
            $final = $this->journal->generations()->find($record->generation());

            if ($final === null) {
                return null;
            }

            return $this->workbench->wiper()->wipe($final, AttemptLog::toTerminal($this->terminal));
        } catch (RalphException $failure) {
            $this->terminal?->line('the logs could not be wiped: ' . $failure->getMessage());

            return null;
        }
    }

    /**
     * How long the agent took, in whole milliseconds.
     */
    private function milliseconds(ExecutionResult $result): int
    {
        return (int) round($result->seconds() * 1000);
    }
}
