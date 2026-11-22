<?php

declare(strict_types=1);

namespace Celyes\RalphPhp\Tests\Git;

use Celyes\RalphPhp\Config\AgentDefinition;
use Celyes\RalphPhp\Config\VerificationCommand;
use Celyes\RalphPhp\Git\CommitMessage;
use Celyes\RalphPhp\State\AgentRecord;
use Celyes\RalphPhp\Tasks\TaskGeneration;
use Celyes\RalphPhp\Tasks\TaskId;
use Celyes\RalphPhp\Verification\CheckOutcome;
use Celyes\RalphPhp\Verification\CheckRun;
use Celyes\RalphPhp\Verification\VerificationReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The message `git.commit_on_success` writes, which is the whole reason the
 * setting is worth having.
 *
 * A commit per task is only an improvement on one commit for the night if the
 * commits can be read, so each case here is about something a reader or a
 * program later needs: the task's words in the subject, the identifier that is
 * never the part cut, the checks the work passed named rather than implied, and
 * trailers a `git log --format` can recover the task and the run from.
 */
#[CoversClass(CommitMessage::class)]
final class CommitMessageTest extends TestCase
{
    private const string TASK = 'TASK-1A2B3C4D';

    /**
     * The subject is the identifier and the task, in the project's own words.
     */
    #[Test]
    public function the_subject_names_the_task_and_quotes_its_description(): void
    {
        $message = $this->message('Add a --dry-run option to the import command');

        self::assertSame(
            self::TASK . ': Add a --dry-run option to the import command',
            $message->subject(),
        );

        // And the subject is the first line of the message, with a blank line
        // after it: the shape every Git tool assumes of a message.
        self::assertStringStartsWith($message->subject() . "\n\n", $message->text());
    }

    /**
     * A long task is cut to the width Git's own tooling assumes, at a word, and
     * is repeated in full in the body so that nothing the user wrote is lost to
     * a column limit.
     */
    #[Test]
    public function a_description_too_long_for_the_subject_is_cut_and_kept_in_the_body(): void
    {
        $description = 'Add a parameter called git.commit_on_success so that the loop commits each '
            . 'task it finishes with a message a reviewer can read';

        $message = $this->message($description);

        self::assertLessThanOrEqual(CommitMessage::SUBJECT_WIDTH, mb_strlen($message->subject()));
        self::assertStringStartsWith(self::TASK . ': Add a parameter called', $message->subject());
        self::assertStringEndsWith('…', $message->subject());

        // Cut at a word: what the subject quotes is a prefix of the description
        // that ends where a word ends, so the last word a reader sees is a
        // whole one.
        $quoted = rtrim(substr($message->subject(), strlen(self::TASK . ': ')), '…');

        self::assertSame($quoted, substr($description, 0, strlen($quoted)));
        self::assertSame(' ', $description[strlen($quoted)] ?? '');

        // And the whole of it is still in the message.
        self::assertStringContainsString($description, $message->text());
    }

    /**
     * The identifier is what the commit is looked up by, so it is never what
     * gets cut.
     */
    #[Test]
    public function the_identifier_survives_however_long_the_description_is(): void
    {
        $message = $this->message(str_repeat('a very long task indeed ', 20));

        self::assertStringStartsWith(self::TASK . ': ', $message->subject());
        self::assertLessThanOrEqual(CommitMessage::SUBJECT_WIDTH, mb_strlen($message->subject()));
    }

    /**
     * A checklist item is one line, and a subject has to be one line whatever
     * the item holds.
     */
    #[Test]
    public function whitespace_in_a_description_is_collapsed_into_one_line(): void
    {
        $message = $this->message("Add\ta --dry-run\noption");

        self::assertSame(self::TASK . ': Add a --dry-run option', $message->subject());
    }

    /**
     * The body says what the tick rested on, in the same terms the completion
     * record does: the agent, the attempt, and the checks by name.
     */
    #[Test]
    public function the_body_names_the_agent_the_attempt_and_the_checks(): void
    {
        $text = $this->message('Add a --dry-run option', 2, $this->passingChecks())->text();

        self::assertStringContainsString('on attempt 2', $text);
        self::assertStringContainsString('codex', $text);
        self::assertStringContainsString('Verified by the package, not by the agent', $text);
        self::assertStringContainsString('tests, analyse', $text);
    }

    /**
     * The one commit nothing stands behind says so. A project with no checks
     * configured commits the agent's own reported result, and a reader of `git
     * show` must not take it for a verified one.
     */
    #[Test]
    public function a_commit_no_check_decided_says_that_nothing_was_verified(): void
    {
        $text = $this->message('Add a --dry-run option', 1, VerificationReport::none())->text();

        self::assertStringContainsString('No verification command ran', $text);
        self::assertStringContainsString('the agent\'s own reported result', $text);
        self::assertStringNotContainsString('Verified by the package', $text);
    }

    /**
     * A pass finalised a run after the checks that earned it has no attempt of
     * this run's to claim, and says so without inventing a number.
     */
    #[Test]
    public function a_pass_with_no_attempt_of_its_own_names_no_attempt(): void
    {
        $text = $this->message('Add a --dry-run option', null)->text();

        self::assertStringContainsString('Carried out by', $text);
        self::assertStringNotContainsString('attempt', $text);
    }

    /**
     * The task and the run are recoverable from the commit alone, long after
     * the state database has gone — which is the case this setting exists for.
     */
    #[Test]
    public function the_trailers_name_the_task_and_the_run(): void
    {
        $text = $this->message('Add a --dry-run option')->text();

        self::assertStringContainsString(CommitMessage::TASK_TRAILER . ': ' . self::TASK, $text);
        self::assertStringContainsString(CommitMessage::RUN_TRAILER . ': RUN-0001', $text);

        // Last, and as their own paragraph: that is what makes them trailers
        // rather than prose `git interpret-trailers` cannot find.
        $paragraphs = explode("\n\n", rtrim($text, "\n"));
        $last = end($paragraphs);

        self::assertSame(
            [CommitMessage::TASK_TRAILER . ': ' . self::TASK, CommitMessage::RUN_TRAILER . ': RUN-0001'],
            explode("\n", (string) $last),
        );
    }

    /**
     * The message ends with exactly one newline, as a message written by hand
     * would.
     */
    #[Test]
    public function the_message_ends_with_a_single_newline(): void
    {
        $text = $this->message('Add a --dry-run option')->text();

        self::assertStringEndsWith("\n", $text);
        self::assertStringEndsNotWith("\n\n", $text);
    }

    private function message(
        string $description,
        ?int $attempt = 1,
        ?VerificationReport $verification = null,
    ): CommitMessage {
        return CommitMessage::forTask(
            TaskGeneration::first(TaskId::fromString(self::TASK)),
            $description,
            $attempt,
            AgentRecord::ofDefinition(AgentDefinition::builtIn('codex')),
            $verification ?? $this->passingChecks(),
            'RUN-0001',
        );
    }

    private function passingChecks(): VerificationReport
    {
        return VerificationReport::of(
            CheckRun::of(new VerificationCommand('tests', ['composer', 'test']), CheckOutcome::Passed, null, 0, 1.5),
            CheckRun::of(new VerificationCommand('analyse', ['composer', 'analyse']), CheckOutcome::Passed, null, 0, 0.5),
        );
    }
}
