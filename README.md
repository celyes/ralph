<p align="center">
  <img src="https://upload.wikimedia.org/wikipedia/en/1/14/Ralph_Wiggum.png?utm_source=en.wikipedia.org&utm_campaign=imageinfo&utm_content=thumbnail_unscaled" alt="Ralph PHP" width="140">
</p>

<h1 align="center">Ralph PHP</h1>

<p align="center">A Ralph-style development loop for PHP.</p>

<p align="center">
  <a href="https://packagist.org/packages/celyes/ralph-php"><img src="https://img.shields.io/packagist/v/celyes/ralph-php?label=packagist&color=blue" alt="Latest version on Packagist"></a>
  <a href="https://packagist.org/packages/celyes/ralph-php/stats"><img src="https://img.shields.io/packagist/dt/celyes/ralph-php?label=installs&color=blue" alt="Installs"></a>
  <a href="https://github.com/celyes/ralph/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/celyes/ralph/ci.yml?branch=main&label=CI" alt="CI status"></a>
  <img src="https://img.shields.io/badge/tests-2199%20passing-brightgreen" alt="2199 tests">
  <img src="https://img.shields.io/packagist/dependency-v/celyes/ralph-php/php?color=777bb4" alt="Required PHP version">
  <a href="LICENSE"><img src="https://img.shields.io/packagist/l/celyes/ralph-php?color=green" alt="MIT licensed"></a>
</p>

You keep a Markdown checklist of tasks. Ralph PHP works through it one task at a
time. For each task it hands the task to a coding agent — Codex or Claude Code —
which works in your checkout, on the branch you have checked out; then it runs
your verification commands itself, and only then ticks the box. When something
needs a person, it stops and says so.

**It does almost nothing to Git.** No branch, no stash, no push — one commit per
finished task, on the branch you are already on, with the task in the message.
Set [`git.commit_on_success`](#committing-each-task) to false and it does nothing
at all, leaving the work in your working tree for you to read and commit.

**The loop owns the work; the agent only implements it.** Task selection, state
and verification belong to Ralph PHP. That split is what makes a run bounded,
resumable and reviewable: nothing is checked off that your own checks did not
pass.

New here, read three things in order: [How it works](#how-it-works) for the
shape of a run, [Getting started](#getting-started) for the five minutes of
setup, and [Example project](#example-project) for a repository you can run it
on today. The rest is reference you can come back to.

## How it works

### The loop, one phase at a time

`ralph run` takes the checklist's pending tasks in file order. Each task goes
through four phases, and the run names each one as it enters it:

| Phase | What happens | Who does the work |
| --- | --- | --- |
| **preparing** | The briefing is assembled: the task, your context file, and notes from earlier attempts. | Ralph PHP |
| **executing** | The agent is started in your project directory with the briefing on its standard input. Its output goes to the task's log; your terminal is shown what it is doing as it does it, and the whole feed as well under `--verbose`. | the agent |
| **verifying** | Your `checks` commands are run in the same directory, by Ralph PHP rather than by the agent. Each command's output, exit code and duration are recorded. | Ralph PHP |
| **finalizing** | The task's checkbox is ticked in `.ralph/tasks.md`. | Ralph PHP |

The order matters: the box is ticked last, when the checks have already passed
over the work. Each phase is recorded as it begins, which is how `ralph resume`
can tell that an interrupted task needs only its checkbox written rather than
its agent run again.

### What stops a task, and what happens next

| Situation | What Ralph PHP does |
| --- | --- |
| A check failed | Attempts the task again with the failure evidence in the next briefing, until `limits.attempts_per_task` runs out. The box stays unticked and the agent's changes are left where they are. |
| The agent asked a question | Ends the run. The answer is yours to give, so no further task is started. |
| The task was reworded or removed while the agent worked | Stops that task without ticking anything, keeps your edit, and says what to look at. |
| The checklist could not be written | Keeps the work and the passing checks, and leaves the pass owing one line in a file. `ralph run` again writes it and nothing else. |
| You pressed Ctrl+C | Stops the agent, records the interruption, leaves the files as they are, exits 130. `ralph resume` picks it up. |
| A limit was reached | Stops at a task boundary and exits 124. Running `ralph run` again carries on. |

A task the loop gives up on does not take the rest of the run with it by
default: the next task is independent work, so it is taken on, and the failed
one is left for you to retry. `--bail` changes that — see [Bailing out of a
run](#bailing-out-of-a-run).

### Words this README uses

| Word | What it means here |
| --- | --- |
| **task** | One top-level `- [ ]` item in `.ralph/tasks.md`. Identified by a hash of its description, like `TASK-19E0214A`. |
| **run** | One invocation of `ralph run`, processing tasks until they run out or a limit stops it. |
| **pass** | One go at a single task, with its own attempts, logs and evidence. Unticking a completed task starts a second pass, whose names carry a `-g2` suffix. Also called a *generation*. |
| **attempt** | One invocation of the agent inside a pass. Failed checks buy another attempt; they do not start a new pass. |
| **check** | One verification command from `checks`, run by Ralph PHP in your project directory, never by the agent. |
| **workspace** | Your project directory. The agent works there, the checks run there, and nothing isolates one task from another. |
| **state** | Where a pass stands: `pending`, `running`, `completed`, `skipped`, `blocked`, `failed` or `interrupted`. |

### What it never does

- **It never touches Git beyond one commit per finished task.** Nothing of
  yours is branched, stashed, discarded or pushed. A task that passes its checks
  is committed on the branch you are already on, which is all
  [`git.commit_on_success`](#committing-each-task) does and all you have to turn
  off to be left with the agent's changes in your working tree exactly as it
  left them. The one file Ralph PHP writes itself is the checkbox of a task that
  passed.
- **It never merges, deploys, or opens a pull request.** It leaves changes for
  you to read, and at most commits them on the branch you are already on.
- **It never takes the agent's word for it.** A zero exit code, a confident
  summary, or a checkbox the agent ticked itself is not a completed task — only
  passing checks are.
- **It never silently switches agents.** A missing executable or an unsupported
  CLI version is an error, not a fallback.

### One task through the loop, abridged

Lines beginning `---` are Ralph PHP's own notes; everything else is the agent's
output or your test suite's. On a terminal this is in colour — see
[Colour](#colour).

```
$ ralph run
run-20261111-222204-dcc43e: codex (adapter "codex", selected by the project configuration), processing pending tasks
checks: tests (frozen aebd852638df)

[1/1] TASK-19E0214A Add a --dry-run option to the import command
--- workspace /srv/project
--- codex: TASK-19E0214A, attempt 1, agent codex: Add a --dry-run option to the import command (first of 3 attempts, up to 1800 seconds; context 1480 chars, 0 notes)
    … the agent's output, streamed as it arrives and copied to the task's log …
--- check tests: composer test (in /srv/project, timeout 600s)
    … your suite's output, run by Ralph PHP rather than by the agent …
--- check tests passed in 12.4s
--- verification: 1 of 1 checks passed in 12.4s
--- completed: verified, and committed as 1e03099
---   checklist: .ralph/tasks.md line 3, now checked
---   committed 2 files as 1e03099
TASK-19E0214A completed: verified, and committed as 1e03099

run-20261111-222204-dcc43e: 1 of 1 tasks completed with codex, 0 remaining — every pending task was completed (1 task)
  next: Review the commits with `git log` and `git show`, then add the next work to .ralph/tasks.md and run `ralph run`.
```

## Contents

**Start here**

- [How it works](#how-it-works)
- [Requirements](#requirements)
- [Installation](#installation)
- [Getting started](#getting-started)
- [Example project](#example-project)

**Daily use**

- [Commands](#commands)
- [Task checklist syntax](#task-checklist-syntax)
- [Configuration](#configuration)
- [Agent setup](#agent-setup)
- [Agent selection](#agent-selection)
- [Troubleshooting](#troubleshooting)

**Reference**

- [Custom adapters](#custom-adapters)
- [Your checkout](#your-checkout)
- [Context and memory](#context-and-memory)
- [Verification](#verification)
- [Limits](#limits)
- [Recovery](#recovery)
- [Logs and diagnostics](#logs-and-diagnostics)
- [How much is printed](#how-much-is-printed)
- [Console output](#console-output)
- [Colour](#colour)
- [Exit codes](#exit-codes)
- [Limitations](#limitations)
- [Why so few dependencies](#why-so-few-dependencies)
- [Development](#development)
- [Changelog](CHANGELOG.md)
- [License](#license)

## Requirements

| | |
| --- | --- |
| PHP | 8.3 or newer |
| Extensions | `json`, `mbstring`, `pdo`, `pdo_sqlite` (required); `pcntl`, `posix` (recommended — see below) |
| Git | required by default — Ralph PHP runs it to commit each finished task. Not needed if you set `git.commit_on_success` to false, though you will want it anyway, to read what a run produces |
| Platform | Linux and WSL are the supported and tested targets |
| An agent | the Codex CLI (0.40+) or the Claude Code CLI (2.0+), authenticated |

Laravel is not required, and neither is any framework. `ralph preflight` checks
every one of these against your project and tells you which is missing.

Without `pcntl` and `posix`, Ctrl+C cannot be handled cleanly: the run cannot
stop the agent, record the interruption and release its lock in order. Install
them if you intend to interrupt runs.

## Installation

> **Not on Packagist yet.** Until it is, add the repository to the
> `composer.json` of the project you are installing into, and the commands below
> will resolve:
>
> ```json
> {
>   "repositories": [
>     {"type": "vcs", "url": "https://github.com/celyes/ralph-php"}
>   ]
> }
> ```

There are two ways to install it, and both are tested.

**As a development dependency** of the project you want worked on:

```bash
composer require --dev celyes/ralph-php
vendor/bin/ralph --version
```

**As a global tool**, to use it in any repository:

```bash
composer global require celyes/ralph-php
ralph --version          # with ~/.composer/vendor/bin or ~/.config/composer/vendor/bin on PATH
```

The choice matters in exactly one place: a global installation runs under its
own autoloader and knows nothing of your project's classes, which affects
[custom adapters](#custom-adapters) and nothing else.

Examples below are written as `ralph`. Read them as `vendor/bin/ralph` if you
installed it into a project.

## Getting started

```bash
cd your-php-project          # whatever you have checked out is what gets worked on
ralph init                   # writes .ralph/ and appends ignore rules
$EDITOR .ralph/CONTEXT.md    # describe the project for the agent
$EDITOR .ralph/tasks.md      # write one task
$EDITOR .ralph/config.json   # add the command your project is verified with
ralph preflight              # check this machine can do the work
ralph run
git log                      # read what it did, one commit per finished task
```

The `config.json` step is optional and worth doing. `checks` starts empty —
Ralph PHP does not assume how your project is verified — and a run with no
checks completes a task on the agent's own reported result. See
[Verification](#verification).

Start from a clean working tree if you can. Nothing requires it, and it costs
nothing to arrange: a run commits the agent's changes along with whatever is
already uncommitted, and a task's commit is much easier to read when everything
in it is the run's.

`ralph init` creates:

| Path | What it is |
| --- | --- |
| `.ralph/config.json` | every setting, at its default value |
| `.ralph/tasks.md` | the checklist, with instructions and no tasks |
| `.ralph/CONTEXT.md` | project instructions passed to every attempt |
| `.ralph/runtime/` | state, logs and memory |

and appends ignore rules for `.ralph/runtime/`, `.ralph/tasks.md` and the `.bak`
files `--force` makes. Existing files are kept as they are; `ralph init
--force` resets the three generated files, backing up any whose content differs
first. Your ignore file is never rewritten in either mode — missing rules are
appended, and a rule you have negated with `!` is left negated, so tracking the
checklist yourself is a decision `ralph init` will not undo.

`ralph init` never runs `git` itself, so the ignore rules it appends are left
as an uncommitted change for you to commit or discard like any other.

## Example project

`examples/text-tools/` is a working PHP package — two classes, a PHPUnit suite,
`composer test` — shipped with three unfinished tasks in its `.ralph/tasks.md`.
Copy it out of this repository, give it a Git repository of its own and run the
loop on it:

```bash
cp -r examples/text-tools /tmp/text-tools && cd /tmp/text-tools
git init && git add --all && git commit -m "Import the example package"
composer install    # the checks run here, so the project has to be installed
ralph init          # keeps the three .ralph/ files the example ships
ralph preflight
ralph run           # three tasks, worked on in this directory
git diff            # everything the three tasks changed
```

[`examples/README.md`](examples/README.md) walks through it: what the three
tasks change, what to look at afterwards, how to run it with Claude Code
instead of Codex, and how to start over. A run calls a paid coding agent once
per task.

[`docs/demonstrations.md`](docs/demonstrations.md) is what happened when that
pass was actually run, twice: Claude Code 2.1.226 over all three tasks, with the
verification output, the elapsed time, and what a person had to do — three
interventions the first time, none the second. Those runs committed each task,
as a run does by default again today.

Copy it out rather than running it in place: the agent edits the project it is
pointed at, and pointing it at `examples/text-tools/` inside this checkout would
have it edit this repository.

## Commands

| Command | Use it to |
| --- | --- |
| [`ralph init`](#ralph-init---force) | Set the project up: configuration, checklist, context file, ignore rules. Run once. |
| [`ralph preflight`](#ralph-preflight---agent-name) | Ask whether a run could start, without starting one. Writes nothing. |
| [`ralph run`](#ralph-run---agent-name---bail--no-bail) | Work through the pending tasks. This is the loop. |
| [`ralph status`](#ralph-status---json) | See where every task stands, and how the last run ended. |
| [`ralph logs TASK-ID`](#ralph-logs-task-id) | Read what the agent and the checks actually produced for one task. |
| [`ralph resume`](#ralph-resume---agent-name---bail--no-bail) | Continue an interrupted run from the phase it stopped in. |
| [`ralph retry TASK-ID`](#ralph-retry-task-id) | Have another go at one failed or blocked task, keeping its history. |
| [`ralph help`](#ralph-help-command-ralph-version) | Read the usage for the application or one command. |

Every command takes `-h`/`--help` for its own usage, and `-v`/`--verbose` to
print everything it is doing rather than only what it did — the agent's output
as it arrives, a note for each step, and stack traces in error output
([How much is printed](#how-much-is-printed)). `ralph help COMMAND` prints the
same detail as `--help`. `--color` and `--no-color` decide the colour of what is
printed ([Colour](#colour)). `-V`/`--version` belongs to the application rather
than to a command, so it is `ralph --version`, not `ralph run --version`.

### `ralph init [--force]`

Creates the configuration, checklist, context file and runtime directories, and
appends the ignore rules. Preserves existing files unless `--force` is given.

### `ralph preflight [--agent NAME]`

Checks the PHP version, the required extensions, that the selected agent's
executable and credentials are present, that its CLI version is supported, and
that every configured verification command could run.

Writes nothing and starts no agent session: the check commands are resolved
rather than run, and the agent is only asked for its version. Safe at any time,
including while a run is interrupted. Exits 0 when a run could start — warnings
included — and 78 when a check failed. `run` and `resume` perform the same
checks before they start work.

### `ralph run [--agent NAME] [--bail|--no-bail]`

The loop itself: the checklist's pending tasks in file order, one at a time,
each through the four phases described in [How it works](#how-it-works). It is
the only command that starts an agent or ticks a box.

`--bail` stops the run at the first task it gives up on instead of carrying on,
and `--no-bail` carries on even when `limits.bail_on_failure` is set in the
project configuration. With neither, that setting decides; it is off by default.
See [Bailing out of a run](#bailing-out-of-a-run).

By default a run prints its own account of itself — a line for the run, a line
for each task taken on, the phases of each attempt as it enters them, what
happened to the task, and why the run ended — and, inside the `executing` phase,
what the agent is doing: that it is thinking, each tool it calls, each command
it runs, and its own messages. Add `--verbose` for the whole session as it
arrives instead. Nothing is lost by leaving it off:
[How much is printed](#how-much-is-printed).

### `ralph status [--json]`

Prints the configuration in force, the checklist it reads, the selected agent,
how many tasks are done and how many remain, the latest run with its state and
why it stopped, and then every task in checklist order with its identifier,
state, phase, attempt count and check results.

A box ticked by a verified run is reported as the runner's; one ticked by hand is
reported as yours, because a box with no checks behind it is not work this
package can vouch for.

`--json` prints the same report as one JSON document with a schema version,
unabbreviated SHAs and full task descriptions. Problems still go to standard
error, so standard output stays machine-readable.

Writes nothing and starts no agent, so it is safe to run while a run is going on
in another terminal. Its exit code reports what the project is holding *now*,
not how the last run ended.

### `ralph logs TASK-ID`

Prints what was recorded for one task: each pass, newest first, and within a
pass each attempt's worker output and the result of every check that ran. Files
beside it are named rather than printed — the record behind a ticked box. A log
that `logs.wipe_on_success` removed is reported as wiped, with the moment it
went, rather than as a file that is missing. See
[Logs and diagnostics](#logs-and-diagnostics).

### `ralph resume [--agent NAME] [--bail|--no-bail]`

Continues an interrupted run with the agent and settings recorded for it. A
task is picked up at the phase it stopped in, and nothing earlier is repeated.
See [Recovery](#recovery).

`--bail` and `--no-bail` work as they do for `run`, and are this resume's own
decision: they shape the tasks still to come rather than the work already done.
The agent, unlike bailing, cannot be changed by a resume.

### `ralph retry TASK-ID`

Starts a new attempt at one task, continuing the pass that stopped: its earlier
attempts, logs and blocker details are kept, and the new attempt is given the
recorded failure as evidence. The per-task attempt allowance starts again, so a
task that ran out of attempts can be tried. Only the named task is taken on.

For a task that is *interrupted*, use `resume` instead — it finishes the pass
from where it stopped rather than attempting it again. For a task that was
checked off, untick the item and run `ralph run`: the work is taken on as a new
pass, and the finished one keeps its attempts and its evidence.

### `ralph help [COMMAND]`, `ralph version`

Help for the application or one command; the version, the package name and the
PHP binary in use.

## Task checklist syntax

`.ralph/tasks.md` is ordinary Markdown. Top-level `- [ ]` items are pending
tasks; `- [x]` and `- [X]` are done.

```markdown
# Tasks

- [x] Extract the CSV reader into its own class
- [ ] Add a --dry-run option to the import command
  - It must print the planned changes and write nothing.
  - Cover it with a test in tests/Import/.
- [ ] Reject a negative --limit with a readable error
```

Indented ordinary bullets and paragraphs under an item are passed to the agent
as implementation details or acceptance criteria. Headings and prose are
ignored, as is anything inside a fenced code block — so a checklist in an
example is not picked up as a task.

Two things are errors rather than skipped, so no task you wrote is quietly left
out: a checkbox with nothing after it, and a checkbox indented under another
item. This release runs top-level items only — promote a nested item, or write
it as a plain `- ` bullet to keep it as a detail of the item above.

**Task identity.** A task's identifier is a hash of its description alone —
like `TASK-19E0214A` — with capitalisation and spacing normalised away. Neither
its checkbox nor its position in the file is part of it. In practice:

| You do this | And the task's history |
| --- | --- |
| Reorder the list | survives — position is not part of the identity |
| Tick or untick an item | survives — the checkbox is not part of the identity |
| Rewrite the indented notes under an item | survives — only the item's own line counts |
| Reword the item itself | is left behind: that is now a *different* task |

Because the comparison ignores case and spacing, two items that read the same
are one task. A repeated description is an error rather than work done twice.

**What makes a task work well here:** it describes one change small enough to
verify on its own; it says how the change is verified, not only what it should
do; and it names the files or areas involved when you know them. Every task of a
run works in the same checkout, in file order, so a later task sees what the
earlier ones did and may build on it — and, equally, inherits a mistake an
earlier one made.

Avoid editing the file while a run is in progress. The runner rewrites the
checkbox of the task it finishes, and it will notice a task that changed under
it and pause for reconciliation rather than apply old progress to changed work.

## Configuration

`.ralph/config.json`, written whole by `ralph init`. Every setting has a
default, so a key you delete falls back to the value below. Invalid types,
empty commands, nonpositive limits and unresolvable paths are rejected before
any work starts.

```json
{
  "tasks": ".ralph/tasks.md",
  "context": ".ralph/CONTEXT.md",
  "agent": "codex",
  "agents": {
    "codex":  {"adapter": "codex",  "executable": "codex",  "model": null, "arguments": [], "environment": []},
    "claude": {"adapter": "claude", "executable": "claude", "model": null, "arguments": [], "environment": []}
  },
  "checks": [],
  "limits": {
    "iterations": 10,
    "attempts_per_task": 3,
    "task_timeout": 1800,
    "run_timeout": 7200,
    "bail_on_failure": false
  },
  "logs": {
    "wipe_on_success": false
  },
  "git": {
    "commit_on_success": true
  }
}
```

| Setting | Default | Meaning |
| --- | --- | --- |
| `tasks` | `.ralph/tasks.md` | the Markdown checklist to read |
| `context` | `.ralph/CONTEXT.md` | project instructions passed to every attempt |
| `agent` | `codex` | which `agents` entry to use when `--agent` is not given |
| `agents.NAME.adapter` | — | the adapter that drives it: `codex`, `claude`, or one you registered |
| `agents.NAME.executable` | the agent name | path or command name of the CLI |
| `agents.NAME.model` | `null` | model passed to the CLI, when it takes one |
| `agents.NAME.arguments` | `[]` | extra arguments, appended after the adapter's own |
| `agents.NAME.environment` | `[]` | **names** of environment variables the agent authenticates with |
| `checks[]` | `[]` | verification commands, run in order, as argument arrays |
| `checks[].timeout` | `600` | seconds one check may run |
| `limits.*` | see above | see [Limits](#limits) |
| `logs.wipe_on_success` | `false` | whether a successful task's own log files are deleted once its completion is durable; see [Log retention](#logs-and-diagnostics) |
| `git.commit_on_success` | `true` | whether each task that passes is committed for you, with the task in the message; see [Committing each task](#committing-each-task) |

Commands are argument *arrays*, not shell strings: nothing is passed through a
shell, so a task description cannot become part of a command line.

Three paths are deliberately **not** configurable: `.ralph/runtime/state.sqlite`
(the file that says what has been done to which task),
`.ralph/runtime/events.jsonl`, and `.ralph/adapters.php` (code this package
executes). A configuration that could redirect any of them would be a
configuration that can lose a task's history or change which code a run loads.

The `git` section has one setting, `commit_on_success`, and there is no
`workspace` section. Earlier releases had far more of both: a base reference, a
branch prefix, a per-task or shared branch strategy, a push remote, and commands
to install dependencies into a fresh worktree. None of that exists any more —
the work happens in your checkout, so there is nothing to prepare and nothing to
publish — and a configuration file that still carries one of those settings is
refused by name, which is the quickest way to find out.

## Agent setup

Ralph PHP does not install or authenticate agents. It invokes the CLI you
already use and refuses to start if it cannot.

### Codex

Install the Codex CLI (0.40 or newer) and log in so that `codex` works in your
terminal. Each attempt is run as:

```
codex exec --cd WORKSPACE --sandbox workspace-write [--model M] [your arguments…] -
```

`exec` is the headless form of the CLI; the briefing goes in on standard input,
so a large context file cannot overflow an argument list; `--sandbox
workspace-write` keeps writes inside the project directory. Anything you put in
`agents.codex.arguments` is appended last, so a repeated flag's final
occurrence — yours — is the one Codex keeps.

### Claude Code

Install the Claude Code CLI (2.0 or newer) and log in so that `claude` works.
Each attempt is run as:

```
claude --print --output-format stream-json --verbose --include-partial-messages \
       --permission-mode bypassPermissions [--model M] [your arguments…]
```

`--print` is the non-interactive form; the briefing goes in on standard input.
`--output-format stream-json`, with the two flags this CLI requires alongside
it, is what makes the session watchable: it emits one JSON event per line as
the work happens, and Ralph PHP renders those events into readable output on
your terminal and in the attempt's log — the model and session id, each tool
call with its subject, each result in a line, the message as it is written, an
API error while it is being retried, and a closing summary with the turns, the
duration and the cost. `--print --output-format text` prints the final message
and nothing before it, which for an attempt that takes several minutes is a
terminal you cannot tell apart from a hung one.

Two consequences worth knowing. The attempt's log now holds the whole session
rather than just its last message — but the **result block is still read from
the final message only**, so a report printed in the middle of a session is
visible in the log and is not what the attempt is judged by. And if you put
`--output-format text` in `agents.claude.arguments`, your occurrence is the one
the CLI keeps: output with no events in it is passed through and read as it
came, so that still works — you simply stop seeing the session as it happens.


`--permission-mode bypassPermissions` is needed because in print mode there is
nobody to approve a tool call, and an agent that cannot run your test suite
cannot check its own work. Note the asymmetry with Codex: **Claude Code has no
sandbox flag**, so this adapter cannot make a write outside the workspace fail
— it can only make sure such a write is never staged, and is left behind in a
checkout the package has promised not to touch. If you want confinement, run
the loop inside a container. If you would rather give up running commands, put
`--permission-mode acceptEdits` in `agents.claude.arguments`.

The invocations above were exercised against Codex 0.4x and Claude Code
2.1.226. A CLI older than the adapter's floor is refused by preflight rather
than discovered from a usage message in an attempt's log.

### Credentials

List the *names* of the variables your authentication needs:

```json
{"agents": {"claude": {"adapter": "claude", "executable": "claude", "environment": ["ANTHROPIC_API_KEY"]}}}
```

Ralph PHP reads those variables from its own environment and passes them
through. It never stores a value, prints one, or writes one to configuration;
values of the named variables are replaced with the variable's name in
everything this package composes. Both built-in agents default to an empty list,
because an interactive login is a perfectly good way to be authenticated and
demanding an API key would fail preflight for a working setup.

## Agent selection

One agent per run. `agent` in the configuration is the default; `--agent NAME`
overrides it for that run:

```bash
ralph run                   # the configured default
ralph run --agent claude    # this run only
```

The resolved agent and its non-secret settings are persisted with the run and
with every attempt, and shown by `ralph status` and `ralph logs`. A missing
executable, an unknown adapter, an unsupported CLI version or unavailable
authentication is a clear error — Ralph PHP never silently falls back to another
agent.

`ralph resume` uses the agent the interrupted run recorded, and refuses to
change it; an edit to the agent settings since that run was opened is reported
and not applied. To switch agents, deal with the outstanding work and then start
a *new* run with `ralph run --agent NAME`. Completed tasks stay completed, and
their attempt history stays attributed to the agent that earned them.

## Custom adapters

Any agent with a command-line interface can be driven without editing the
package. Implement two small interfaces — `ExecutionAdapter`, which runs the
agent once against one task, and `AdapterProvider`, which names the adapter and
builds it — then register the provider.

```php
<?php // src/Ralph/AcmeAdapterProvider.php

use Celyes\RalphPhp\Agent\AdapterProvider;
use Celyes\RalphPhp\Agent\ExecutionAdapter;
use Celyes\RalphPhp\Config\AgentDefinition;

final class AcmeAdapterProvider implements AdapterProvider
{
    public function adapter(): string
    {
        return 'acme';
    }

    public function create(AgentDefinition $definition): ExecutionAdapter
    {
        return new AcmeAdapter($definition);
    }
}
```

Register it from `.ralph/adapters.php`, which returns an array of providers:

```php
<?php // .ralph/adapters.php

require __DIR__ . '/../vendor/autoload.php';

return [new AcmeAdapterProvider()];
```

and then the agent is an ordinary `agents` entry naming that adapter:

```json
{"agent": "acme", "agents": {"acme": {"adapter": "acme", "executable": "acme-cli"}}}
```

Notes worth having in advance:

- **The `require` is the file's job.** Under a project installation it is
  redundant and harmless; under a global installation it is what makes your
  classes loadable at all.
- **The path is fixed**, not a setting, because it is code this package executes
  in its own process — with the same trust your `phpunit.xml` bootstrap already
  has. `ralph init` does not create it; a project that does not extend the
  package should not acquire an executed PHP file by default.
- **Three obligations on an adapter**, all of them about the loop being able to
  trust what comes back:
  1. **Report one of the defined outcomes** — candidate implementation, request
     for human input, execution error, or timeout — and never guess at a
     candidate. These outcomes are what keep verification and the checklist
     behaving identically whichever agent ran.
  2. **Stop within the time budget it was given.**
  3. **Work only in the workspace it was handed**, launched with an argument
     array rather than a shell string.
- Extending `ProcessAdapter` gives you the executable resolution, working
  directory, streaming, budget enforcement, log notes and cancellation that both
  built-in adapters share, so a new CLI adapter is usually a flag list and a
  version floor.
- Used as a library rather than as a command, register straight into
  `AdapterRegistry`.

## Your checkout

**The work happens where you are.** The agent is started in your project
directory, on whatever branch you have checked out, and your `checks` are run in
the same place. There is no worktree, no branch and no push. The one thing Ralph
PHP does run `git` for is a commit per finished task, on the branch you are
already on — see [Committing each task](#committing-each-task) below, and set
`git.commit_on_success` to false if you would rather read the work before any of
it is recorded.

What a finished run leaves behind is therefore ordinary:

```console
$ git log --oneline -2
9f41c7a Document the import command in the README
1e03099 Add a --dry-run option to the import command

$ git status --short
```

The ticked boxes are Ralph PHP's; everything else in a commit is the agent's.
Reviewing a run is `git log` and `git show` — or, with the setting off, a
`git diff` of everything the run left in the working tree, which is then yours
to commit in one commit, in several, or not at all.

**What this buys.** Each task sees what the ones before it did, because they all
worked in the same files. Your editor, your IDE, your running test watcher and
your `vendor/` are the ones the agent is using, so nothing has to be installed
or copied for a task to be able to build the project. And a run that goes wrong
leaves the damage in front of you rather than in a directory you have to go
looking for.

**What it costs, and how to keep the cost down.**

- **A task can inherit an earlier task's mistake.** Nothing isolates them. The
  checks are what stand between a bad change and a ticked box, so configure
  `checks` and keep them meaningful.
- **Your own uncommitted work goes into the first task's commit.** Nothing of
  yours is stashed or reset, and nothing separates it from the agent's — a
  commit is made of everything the project directory holds. Start a run from a
  clean working tree when you can. With the setting off the same thing happens
  to the diff instead: three tasks in one run are one diff, with your work in
  it.
- **The undo is a revert.** `git revert` a task's commit undoes that task and
  nothing else, which is what the commits are for. With the setting off there
  is no undo but `git checkout -- .` and `git clean -fd`, and they take the
  whole run's work with them; either way, commit anything of your own you would
  hate to lose before you start.

**What is still protected.**

- **The only file Ralph PHP writes itself is the checkbox** of a task that
  passed, and it writes one marker on one line: the write is made against a hash
  of the file as it was read, so a save of yours that lands in the middle of a
  run is kept and the write is refused rather than applied over it
  ([Recovery](#recovery)).
- **A reworded or deleted task stops the pass** instead of ticking whatever is
  on that line now.
- **Nothing the agent reports is taken as done.** The checks decide, and they
  are run by Ralph PHP in the project, never by the agent.

**No remote is ever contacted.** Publication was an earlier release's feature and
is gone with the rest of the Git work. Pushing what a run produced is a `git
push` you make after reading it.

### Committing each task

A run left alone would otherwise leave three tasks in one diff, and "which of
these changes belongs to which task?" is a question your repository could not
answer the next morning. So it is answered by default, and one setting turns the
answer off:

```json
{"git": {"commit_on_success": false}}
```

With it on — which is how it comes — a task that passes is committed as soon as
its box is ticked:

```console
$ git log --oneline
a1b2c3d TASK-7F3A1C09: Document the import command in the README
9e8d7c6 TASK-19E0214A: Add a --dry-run option to the import command
3f1e0a2 Set up the project
```

Each message carries the task in its subject, what the work rested on in its
body, and trailers a program can read:

```
TASK-19E0214A: Add a --dry-run option to the import command

Carried out by codex on attempt 2, and committed by Ralph PHP because
git.commit_on_success is on.

Verified by the package, not by the agent: 2 of 2 checks passed in 31.4s
(tests, analyse).

Ralph-Task: TASK-19E0214A
Ralph-Run: RUN-20261122T093014Z
```

So `git log --format='%(trailers:key=Ralph-Task,valueonly)'` recovers which task
a commit belongs to long after `.ralph/runtime/` has been deleted, and
`git revert` undoes one task at a time.

**What it commits, and when.** Everything in the project directory that your
`.gitignore` does not cover — the agent's edits, the files it added, and the
ticked checkbox if you track `.ralph/tasks.md`. `.ralph/runtime/` is ignored by
`ralph init`, so the run's own logs and state stay out. The commit is made
*after* the checks have passed, the pass's row is written and the box is ticked,
which is why the commit holds the tick; nothing is committed for a task that
failed, blocked or was interrupted, and a task that changed nothing makes no
empty commit.

**What it does not change.** Not what completes a task: the checks decide that,
exactly as they do with the setting turned off. A commit Ralph PHP cannot make — no
author identity configured, a `pre-commit` hook that says no, `git` not
installed — costs the commit and nothing else. The task stays verified and
checked off, the changes stay in your checkout, and the run says so:

```console
not committed: git refused the commit — Author identity unknown
```

**Three things to know about it.**

- **Start from a clean working tree.** Nothing distinguishes the agent's changes
  from changes that were already there, so uncommitted work of your own goes
  into the task's commit with them.
- **Your hooks run.** No `--no-verify` is passed: a commit made here is one your
  repository would have accepted. A `pre-commit` hook that rewrites files will
  rewrite these, and one that rejects is a refusal reported as above.
- **The author is you.** The repository's own `user.name` and `user.email` are
  used; Ralph PHP passes no identity of its own, so these commits are attributed
  exactly as a commit you made by hand would be.

## Context and memory

Each attempt is briefed with the task and its criteria, your `.ralph/CONTEXT.md`
in full, bounded notes from earlier attempts at the same task, and the previous
attempt's failure evidence.

`.ralph/CONTEXT.md` is yours to maintain and is read on *every* attempt, so keep
it short and specific — what the project is, how it is run and verified, its
conventions, the files a change usually touches, and what is out of scope.
Anything useful for only one task belongs in that task. The template `ralph
init` writes has those headings.

Memory lives in `.ralph/runtime/memory/` as concise attempt summaries and
failure evidence. It is bounded, and deliberately not configurable: the context
file is capped at 20,000 characters, and at most 10 notes totalling 12,000
characters reach an attempt, newest first. Without a ceiling the prompt would
grow with every attempt until the agent refused it — or worse, quietly dropped
the end, which is the half holding the most recent failure. When something is
trimmed, Ralph PHP says so.

Notes an agent writes about its own work are kept as *claims*, not as state. A
model's summary is never treated as evidence that something was verified, and a
checkbox an agent ticks is not a completed task.

## Verification

`checks` are run by Ralph PHP, in your project directory, independently of the
agent. Each command's output, exit code and duration are captured and recorded.

A zero exit from the agent is not enough to complete a task: the checks have to
pass over what it changed. Only then is the box ticked.

**`checks` is empty by default, and an empty `checks` is allowed.** Only your
project knows how it is verified — `composer test`, `vendor/bin/phpunit`, `make
check`, several commands in order — so Ralph PHP asks instead of assuming, and
you do not have to invent a command to get your first run started. What you give
up is stated rather than hidden, in three places you will actually see it:
`ralph preflight` warns, `ralph run` says so before the first task, and each
completed task's record names it. A run with no checks decides a task on the
agent's own reported result, so **read what it committed before you build on
it**. Adding one command under `checks` is what turns the tick back into
evidence:

```json
{"checks": [{"name": "tests", "command": ["composer", "test"]}]}
```

- **The check configuration is snapshotted at run start**, so an agent that
  edits `.ralph/config.json` mid-run cannot replace the checks it will be
  judged by.
- **Failures feed forward.** Bounded failure evidence goes into the next
  attempt, and the task stays unchecked while verification fails.
- **A checkbox write that fails** leaves the work and the passing checks as they
  are and the task pending finalisation, so the next run writes only the
  checklist update.
- **A task that needed no change** completes if the checks pass: an agent that
  reports a candidate implementation over an unchanged project is taken at the
  checks' word rather than at its own, and no empty commit is made for it.

## Limits

| Limit | Default | What it bounds |
| --- | --- | --- |
| `limits.iterations` | 10 | tasks one run may process |
| `limits.attempts_per_task` | 3 | attempts before a task is left failed |
| `limits.task_timeout` | 1800s | seconds one task may spend in the agent |
| `limits.run_timeout` | 7200s | seconds of active run time before stopping at a task boundary |
| `limits.bail_on_failure` | `false` | whether the first task the loop gives up on ends the run |
| `checks[].timeout` | 600s | seconds one verification command may run |

A run that reaches the iteration limit or the run-time budget exits 124 with
accurate persisted status, and running `ralph run` again carries on from where it
stopped. Counters and elapsed time carry across a `resume`, so resuming finishes
the interrupted run's work rather than restarting its budget. A deliberately new
run starts with the limits whole and is identifiable as a new run, without losing
completed task history.

### Bailing out of a run

By default a task the loop gives up on does not take the rest of the run with
it: the task after it is independent work, so it is taken on, and the failed one
is left unchecked for you to retry. Set `limits.bail_on_failure` to `true` to
stop the run at the first task that does not pass instead:

```json
{"limits": {"bail_on_failure": true}}
```

`ralph run --bail` turns it on for one run, and `ralph run --no-bail` turns it
off for one run when the configuration has it on. Both options work on `resume`
too. Giving both at once is refused rather than guessed at.

What a bail changes is only what happens *next*. The task it stopped on is left
exactly as a failure the loop walks past would be — unchecked, retriable, with
its attempts, workspace and logs kept — and the tasks after it are never
started, so they stay pending and untouched and the next `ralph run` takes them
on. A bailed run exits 1 and names the task it stopped on, together with how
many tasks it left untouched.

Worth turning on when a checklist's later tasks build on its earlier ones, or
when you would rather look at a failure while it is the newest thing in the
project than find six of them in the morning. A task that stops to *ask a
question*, and an interrupted run, end the run whatever this setting says.

## Recovery

**One runner per repository.** A repository-level lock prevents overlapping
runs, and a resume confirms the old worker has actually stopped before taking
over.

**Ctrl+C** stops the managed agent and its process tree where the platform
supports it, records the interruption, leaves whatever the agent had written
exactly where it is, and releases ownership only once termination is confirmed.
The run exits 130.

**A stopped attempt is not a failed one.** It is recorded as `cancelled` and the
pass as `interrupted`, which is a different thing from both an error and a
timeout: nothing was wrong with the work and nothing about it passed, so the
attempt stays retryable, none of the task's attempt budget is spent on your
keystroke, and the next attempt is not handed your interruption as evidence of
anything. This holds however the agent goes. A keyboard interrupt reaches every
process in the terminal's foreground group, so the agent is usually killed by
the same keystroke that stops the run and leaves behind the exit status of a
signalled process — read as a verdict on its work, that would be a command that
failed, and it is not one. What stopped an attempt is decided by whether a stop
was asked for, not by which of the two noticed first.

**`ralph resume`** continues from the phase the pass stopped in, and nothing
earlier is repeated:

- a pass stopped while the agent was working is attempted again — a
  half-finished invocation is not a result;
- a pass stopped during its checks runs the checks again over the changes that
  are still there;
- a pass whose checkbox could not be written writes only the checkbox, without
  invoking the agent and without spending an attempt.

The last of those is the one case where work is already earned and unrecorded in
your checklist, and it is why the write is planned in the state store before the
file is touched: a `pending` plan is how the next run recognises a pass that owes
one line rather than a pass that failed.

**Checkbox writes are protected** by source-content checks and atomic
replacement. A concurrent edit to the task file is preserved and the conflicting
write is blocked rather than forced. A task whose wording changed between the
work and the write is not ticked at all — somebody has to decide whether the
work still answers it.

**A run stops on an unresolved decision or exhausted attempts**, with a readable
reason and the next action — on the last line of output, and on the run's record
for `ralph status`.

## Logs and diagnostics

Worker output is written to `.ralph/runtime/logs/TASK-ID/`, one file per
attempt, readable only by you (a reopened task's pass logs into `TASK-ID-g2/`,
beside the first pass's), and is streamed to your terminal as well when the run
was asked to be verbose ([How much is printed](#how-much-is-printed)). The
files are the same either way.
`ralph init` ignores the runtime directory, so nothing here is committed by
accident. Nothing trims or rotates them. Files stay until you delete them, or
until `logs.wipe_on_success` does.

**Log retention is off by default**, because a log is the only account of what
an agent did that outlives the agent, and a change that passed the checks and
still did the wrong thing is read backwards from the ticked box to the output
behind it. The cost of keeping everything is disk: a long checklist on a project
with a loud test suite leaves a runtime directory measured in hundreds of
megabytes, nearly all of it successful tasks nobody will open again.

```json
{"logs": {"wipe_on_success": true}}
```

turns the trade around — the passes that went wrong keep every byte, and the
rest are let go.

**What a wipe deletes.** Only that task's own log files, and only the ones this
package wrote: `attempt-NN-kind.log` inside that pass's log directory, which is
the agent's output and the output of each check that ran against it. A file with
a name Ralph PHP did not compose is left alone whatever it is, because a
directory it writes into is still somewhere a person may have put something.
Nothing a completion rests on is eligible: the state row, the check results and
the completion record (`attempt-NN-completed.md`) sit in the same directory
untouched. The setting trades output for disk, not the record of what a task
did.

**When it runs, and what is never wiped.** A pass is eligible only once it is
completed and owes no checklist write — its checks, its row in the state store
and the tick in your checklist all durable. A failed, blocked or interrupted
pass keeps everything it wrote whatever the setting says; so does one still
running, which owns an open handle on the log that would explain whatever
happens next; and so does a completion whose box is still owed, because the next
run still has work to do on it. A pass whose logs are kept prints nothing about
it: a run only says what it deleted, or what it could not.

**A stopped wipe is a retry, not a loss.** Deleting a log is idempotent and a
half-wiped directory is unambiguous, so the deletion is recorded only once
nothing eligible is left: a row with that timestamp has nothing of its own left
to delete, and a row without one is looked at again by the next `ralph run` or
`ralph resume`. A file that will not go away — a permission you changed, a file
another process holds — is a line in the run's output saying what was left and
why, and leaves the timestamp unwritten so the next pass over that generation
tries again. It never fails the task.

**A wiped log reads as wiped.** `ralph logs TASK-ID` reports an absent log with
the moment it went and the setting that took it, rather than as a file that is
missing — so a log this package removed on purpose cannot be mistaken for one
that was lost.

`.ralph/runtime/events.jsonl` is an append-only stream, one JSON object per
line, for a supervising process to follow: `schema`, `id`, `seq`, `at`, `run`,
`task`, `event`, `outcome` and `data`. Event IDs are stable, so a consumer can
deduplicate, and a completion event is emitted only after the work is durably
finalised.

**On secrets.** Values of the variables named in `agents.*.environment` are
replaced with the variable's name in everything Ralph PHP composes: terminal
output, its notes in the logs, the event stream, the state store and the
excerpts `ralph logs` prints. They are **not** removed from the raw worker
output in the log files, which is a verbatim copy of another process's bytes. A
secret Ralph PHP was never told about cannot be redacted at all — a credential
an agent read from a file, a key printed by your own test suite. Treat these logs as you would the agent's terminal, and read one
before pasting it into an issue.

Lines beginning `--- ` in a log are Ralph PHP's own notes about the invocation;
everything else is the agent's.

**One exception, for Claude Code.** That CLI's session arrives as a machine
format, so what reaches your terminal and the log is Ralph PHP's rendering of
its events rather than the bytes it printed — the glyph lines (`⏺`, `  ⎿`, `✻`,
`✓ done`) and the `-`/`+` lines under an edit are composed by this package out
of what each event said. The agent's
own words inside them are the agent's, verbatim and unredacted as above, and a
line the CLI printed as plain text is passed through untouched, which is how a
usage limit reached before the session started stays visible. The underlying
events are not kept: the log holds the readable session, not the feed.

**A terminal that goes away does not stop a run.** `ralph run | head`, or a
pager quit on the first screen, closes the thing the command was writing to.
The remaining output is dropped — the logs and the event stream are unaffected,
because they are files — and the run carries on to its last task and exits on
its own terms.

## How much is printed

**By default, a run prints its own account of its own work, and what the agent
is doing while it does it.** One line saying which run this is, which agent it
chose and where the choice came from; a line over each task it takes on; the
four phases of the attempt as it enters them; what the agent is doing inside the
`executing` phase; a line saying what happened to that task, with the next
action under it when there is one; and a line at the end saying why the run
stopped. Plus every warning and every failure, which are printed however quietly
a run was asked to go — a warning withheld is a warning that arrives after the
damage. A two-task run is a screen you can read.

```
$ ralph run
run-20261120-143012-6dbf6f: claude (adapter "claude", selected by the project configuration), processing pending tasks

[1/2] TASK-8CA4A94A Add a --dry-run option to the import command

  preparing the context
  waiting for the agent
  claude claude-sonnet-4-5 · session 1a2b3c4d
  ✻ thinking…
  The command builds its own writer, so a dry run has to be decided there
  rather than at the call site.
  I'll start by reading the import command and the tests around it.

  ╭─ Read ─────────────────────────────────────────────────────────────────╮
  │ src/Console/Command/ImportCommand.php                                  │
  ╰────────────────────────────────────────────────────────────────────────╯
    ⎿ 1→<?php declare(strict_types=1); namespace App\Console\Command; use …
  ╭─ Edit ─────────────────────────────────────────────────────────────────╮
  │ src/Console/Command/ImportCommand.php                                  │
  ╰────────────────────────────────────────────────────────────────────────╯
    │ -         $this->writer()->save($order);
    │ +         if (! $this->option('dry-run')) {
    │ +             $this->writer()->save($order);
    │ +         }
    ⎿ The file has been updated.
  ╭─ Bash ─────────────────────────────────────────────────────────────────╮
  │ make test ARGS='--filter=ImportCommandTest'                            │
  ╰────────────────────────────────────────────────────────────────────────╯
    ⎿ PASS Tests\Feature\Console\ImportCommandTest
  The option is wired through and the tests pass.

  ⏹ done · 7 turns · 42.1s · $0.1831

  running the configured checks
  checking the task off
  committed 2 files as 1e03099

TASK-8CA4A94A completed: verified, and committed as 1e03099

[2/2] TASK-F3257FFD Document the import command in the README

  preparing the context
  waiting for the agent
  still working: 30s, 31 lines of output
  running the configured checks
  checking the task off
  committed 2 files as 9f41c7a

TASK-F3257FFD completed: verified, and committed as 9f41c7a

run-20261120-143012-6dbf6f: 2 of 2 tasks completed with claude, 0 remaining — every pending task was completed (2 tasks)
  next: Review the commits with `git log` and `git show`, then add the next work to .ralph/tasks.md and run `ralph run`.
```

**Quiet is not silent.** Between a task's heading and its result there is an
agent running for twenty minutes, and a terminal that said nothing over that
stretch would be indistinguishable from a run that had hung. So a quiet run
names the phase it is in — the same words `ralph status` uses — and then says
what the agent is doing as it does it: the session it opened, that it is
thinking and what it thought, each tool it calls and what came back, the code
each edit changes, each message it writes, and how the session ended.

**What it shows is the shape of the session, not its transcript.** A modern
coding CLI reports itself as a machine format — one JSON object per line — and
none of that reaches your terminal: the events are read, and what is printed is
a box per tool call, the diff of each edit, the agent's own messages as it
writes them, and a one-line excerpt of what each call returned. The whole feed
is still in the attempt's log either way.

**Every call the agent makes is drawn in a box**, with the tool on the rim and
what the call is about inside it — the file a `Read` is reading, the pattern a
`Grep` is looking for, the command a `Bash` is running against your checkout:

```
  ╭─ Read ─────────────────────────────────────────────────────────────────╮
  │ src/Console/Command/ImportCommand.php                                  │
  ╰────────────────────────────────────────────────────────────────────────╯
  ╭─ Bash ─────────────────────────────────────────────────────────────────╮
  │ php artisan migrate --database=testing                                 │
  ╰────────────────────────────────────────────────────────────────────────╯
```

The calls are the work, and one shape for all of them is what lets you find them
in the scrollback without reading the prose around them. A command of several
lines keeps the breaks it came with, because a heredoc re-flowed is no longer
the thing that is about to run, and a line too long for the box is wrapped into
it rather than hanging out of it; any other call's subject is cut to the box,
since which file is what you want off it. Nothing that is not a call is boxed.

**An edit shows the code it changes.** A call's box says which file and nothing
about what happened to it, so the call's own input is read back into the two
halves of a diff and printed under it — the lines that went in red, the lines
that came in green, each with the indentation the agent wrote:

```
  ╭─ Edit ─────────────────────────────────────────────────────────────────╮
  │ src/Console/Command/ImportCommand.php                                  │
  ╰────────────────────────────────────────────────────────────────────────╯
    │ -         $this->writer()->save($order);
    │ +         if (! $this->option('dry-run')) {
    │ +             $this->writer()->save($order);
    │ +         }
```

A rule down the left rather than a box, because code padded to a box's width is
code whose `-` and `+` no longer line up. A long change is cut short with an `…`
and a long line is cut to the width of the terminal's first eighty columns or
so; the attempt's log holds the session in full. A call that is not changing
code — a read, a search, a command — gets no diff at all, which is most calls:
what earns one is the shape of the call's input rather than the name of its
tool, so a CLI whose edit tool is called something else is read the same way.

**Thinking is shown, and shown quietly.** A block of reasoning is announced as
it opens — `✻ thinking…`, before any of the words exist — and the words follow
in light grey once the message carrying them arrives, up to a dozen lines of
them. That is deliberately the lightest thing on your screen: it is worth
seeing what the agent is weighing, and it is not what you are waiting for.

**An agent whose output cannot be read still gets a heartbeat.** The reading
above is per adapter, and an agent that prints prose rather than events — Codex,
as shipped — has no session shape to show. For those, a quiet run adds a line
every half-minute saying how long the attempt has been going and how much has
arrived. Both numbers move while the work is healthy, which is what you are
watching for; neither moves when it is not. The beats stop as soon as something
better is being said about an attempt, so you never get "still working: 184
lines of output" in the middle of an account of the work. A worker that has gone
completely silent gets no such line, and that silence under `waiting for the
agent` is the honest account of it — a verbose run has nothing more to say about
such a worker either.

**`-v`/`--verbose` prints everything else as well**: the whole session as it
arrives rather than the account of it above — every line of it, in order — the
`--- ` note for each step the package takes — the workspace, the invocation,
each check and its verdict, the evidence behind a ticked box — the checks the
run froze at its start, what a resumed run inherited, and a stack trace when a
command fails unexpectedly. The curated account is not repeated under it: the
feed is already on the screen, and the same session told twice is harder to read
than either telling. This is what you want when an agent seems to have hung,
when you are deciding whether to stop a run, or when you are learning what the
loop does. It is thousands of lines for a task that takes twenty minutes.

The flag is read off the command line before anything is dispatched, so a
usage error is reported in the form you asked for, and it works in a bundle:
`ralph run -vn` and `ralph run -nv` both ask for it. It belongs to every
command, not only to `run`.

**Nothing durable depends on it.** The attempt's log, the event stream, the
state store and your checklist are written identically either way. A quiet run
is a run whose terminal said less, not a run that kept less:

```
$ ralph run                 # a dozen lines
$ ralph logs TASK-8CA4A94A  # everything --verbose would have shown, afterwards
```

So the question the flag answers is only whether you are watching this run
happen or reading about it afterwards. If you are not sure, leave it off.

## Console output

**Every line this package writes ends with exactly one newline.** A status
table, a run's heading over each task, a progress note, an error, the JSON of
`status --json` — each is ended where a line should end, whether or not the text
handed over already carried an ending. So output stays line-oriented for `grep`,
`tee` and `head`, and no path through the package can produce a line with no
ending.

**And everything it prints is followed by a blank line.** Whatever Ralph PHP has
just said, the next thing on the screen is a blank line: between the run's
heading and the first task, between a task and its result, between the sections
of `ralph status`, after an error message and its hints, and at the end of every
command — so your shell prompt is never sitting against the last word of a run.

A blank line goes after each *thing said*, not after each line, so the lines of
one report stay together:

```
$ ralph run
run-20261121-115857-780640: claude (adapter "claude", selected by the project configuration), processing pending tasks

[1/2] TASK-044E1915 Add a --dry-run option to the import command

  preparing the context
  waiting for the agent
  still working: 30s, 31 lines of output
  running the configured checks
  checking the task off
  committed 2 files as 1e03099

TASK-044E1915 completed: verified, and committed as 1e03099

[2/2] TASK-65F1FC3F Document the import command in the README

  preparing the context
  waiting for the agent
  running the configured checks
  checking the task off
  committed 2 files as 9f41c7a

TASK-65F1FC3F completed: verified, and committed as 9f41c7a

run-20261121-115857-780640: 2 of 2 tasks completed with claude, 0 remaining — every pending task was completed (2 tasks)
  next: Review the commits with `git log` and `git show`, then add the next work to .ralph/tasks.md and run `ralph run`.

$
```

The figures of the run and the action they leave you with are one piece of
output and are not split up; neither are the phases of an attempt and the lines
that arrive between them, nor the rows of a table under their heading, nor the
notes of a `--verbose` run, which is the same transcript it was before. The blank line is never doubled, however many of the parts that make it
up ask for one: there are no two blank lines anywhere in the package's output,
and `status --json` is one document with one blank line after it, which `jq`,
`json_decode` and a shell `$(...)` all ignore.

**A worker's bytes are passed through as they came.** A chunk off a pipe begins
and ends wherever the agent happened to be, so nothing is appended to it: an
ending added there would insert a line break into the middle of the agent's own
line, and would make your terminal disagree with the log it is a copy of.
Chunks are written in the order they arrive, to the terminal and to the
attempt's log, so output split across chunks is neither reordered nor broken up.

**The newline such a chunk is owed is deferred, not lost.** The cursor is
remembered, so the next line Ralph PHP composes closes the open line first
instead of landing on the end of a half-printed progress indicator, and the last
thing a command does before exiting closes one still open and leaves the blank
line after it — which is why a worker whose final chunk had no newline, or a
stored log that ends without one, never shares a row with your shell prompt.

**The cursor belongs to the destination, not to the handle.** `ralph run 2>&1`
sends both streams to one place and one cursor is tracked for it, so a note on
standard output closes a half-written line from standard error.
`ralph run > out.log 2> err.log` is two files with two cursors, and neither is
given a newline the other one owed.

## Colour

Ralph PHP colours the lines it writes itself: the heading over each task a run
takes on, the outcome of a task and of the run, the verdict of each preflight
check, the state column of `ralph status`, the subject of each `--- ` note
in a run's progress output, and the lines that say what the agent is doing.
Labels are dimmed so values stand out, and a blank line goes after everything
the package says, so an agent's last line of output and the loop's next step
never read as one block of text.

**In a session, the weight of a line says how much it is asking of you.** A run
is minutes of somebody else's work around a few lines that are the point of it,
so the account of an attempt is written as a hierarchy rather than as a wall of
one colour:

| What | How it reads | Why |
| --- | --- | --- |
| The model's reasoning | light grey | Good to see, and not what you are waiting for. |
| The agent's own words, what a call came back with, the command inside a box | white | The answers, and the one thing about to touch your checkout. |
| Glyphs, box rims, the subject of a call, the session and outcome lines | dimmed | Scaffolding that holds the rest in place. |
| A line of code being removed, a line being added | red, green | The diff's own convention, which you already read. |
| A warning or an error inside the session | yellow | It wants you, now or later. |

A coloured line is the same line with sequences around its fields: removing
them gives the plain output byte for byte, so nothing is said in colour alone.

**It is decided per stream, and per invocation.** Standard output and standard
error are asked separately, so `ralph status > status.txt` writes a plain file
while the problems it reports stay marked on the terminal, and
`ralph status --json` is never coloured at all. In order:

| Setting | Effect |
| --- | --- |
| `--no-color` | Never colour this invocation. `--no-colour` also works. |
| `--color` | Colour this invocation even when it is a pipe or a file — for `less -R`, `tee`, or a CI log viewer that renders sequences. |
| `NO_COLOR` set to anything but the empty string | Never colour, for every invocation ([no-color.org](https://no-color.org/)). Wins over `FORCE_COLOR`. |
| `FORCE_COLOR` set to anything but `0` | Colour even through a pipe. |
| `TERM=dumb` | Never colour. |
| nothing of the above | Colour when the stream is a terminal. |

`--color` and `--no-color` together is a usage error rather than a precedence
rule: there is no reading of it more likely than a typo.

**The files stay plain.** Attempt logs, the event stream, the state store, the
preserved diffs and the completion records are written without any of this, so
`grep` and `jq` see what they always saw and `ralph logs` prints a verbatim copy
of what the agent wrote. Colour is added where a line is put on a terminal and
nowhere nearer the work.

## Exit codes

| Code | Meaning |
| --- | --- |
| 0 | the command did what it was asked |
| 1 | work was attempted and did not succeed |
| 64 | the command line was wrong; nothing ran |
| 69 | the command is not implemented in this build |
| 70 | an unexpected internal error, which is a bug in Ralph PHP |
| 75 | stopped with something waiting for a person; the work is preserved |
| 78 | the project or its environment is not in a state to run in |
| 124 | a configured limit stopped the run before the work ran out |
| 130 | the run was stopped from outside; `ralph resume` continues it |

Three of them mean "a person has to act", and they are told apart on purpose:
**75** is work that exists and is waiting on a decision, **130** is work that
exists and is waiting on `ralph resume`, and **78** is work that never started.
The values follow convention — 64–78 is BSD `sysexits`, 124 is what `timeout`
reports, 130 is 128 + SIGINT — so a shell or CI reads them as it already does.

A code reports what the command found, not history: a run that spent its
iteration budget exits 124, and `ralph status` afterwards exits 0, because the
tasks it left are indistinguishable from the pending tasks of a project nobody
has run yet.

## Troubleshooting

Where to look first when a run does not do what you expected. Every command also
prints a `next:` line naming the action to take, and `ralph status` is always
safe to run.

| What you see | What it means | What to do |
| --- | --- | --- |
| Exit 78 from `ralph preflight` | Something about the machine or project is missing: a PHP extension, the agent's executable, its credentials, a check command that cannot be resolved. | The report names each failing check and what it expected. Fix those and run `preflight` again — it writes nothing and starts no agent. |
| A configuration file is refused for an unknown setting in `git`, or for a `workspace` section | Most of that configuration was removed with the package's Git work; `git.commit_on_success` is all that is left of it. | Delete the rest. Base references, branch prefixes, pushes and worktree preparation are gone; see [Your checkout](#your-checkout). |
| A run says `waiting for the agent` and the lines under it keep arriving | The agent is working, and a quiet run shows what it is doing — thinking, the tools it calls, the commands it runs, its own messages — rather than its whole output. | Nothing is wrong: the task's result arrives when the agent finishes. Run with `--verbose` for the whole session instead, or read `ralph logs TASK-ID` afterwards. |
| A run says `waiting for the agent` and then nothing at all for a long time | The agent has printed nothing since it started, so there is nothing to report about it. It may be thinking, or it may be stuck. | `ralph logs TASK-ID` from another terminal shows whatever did arrive. The attempt's own timeout (`limits.task_timeout`) ends it either way; Ctrl+C stops it now — the attempt is recorded as cancelled rather than failed — and `ralph resume` picks the task up. |
| A run says another runner holds the repository | A `ralph run` is in progress elsewhere, or one died without releasing the lock. | Look for the other process. Once it is gone, `ralph resume` confirms it has stopped and takes over. |
| A task is left unchecked and the run carried on | Its checks kept failing, or its attempt allowance ran out. | `ralph logs TASK-ID` shows each attempt and each check. Fix the task's wording or your check, then `ralph retry TASK-ID`. |
| Exit 75, "waiting for a person" | The agent asked a question, or the task changed under the pass that was working on it. | Read the last line of output and `ralph logs TASK-ID`. Resolve the question — usually by rewriting the task to answer it — then `ralph retry TASK-ID`. |
| Exit 130 | The run was interrupted. The work is preserved. | `ralph resume`. It continues from the phase the task stopped in and never repeats earlier phases. |
| Exit 124 | A configured limit stopped the run while tasks remained. | Nothing is wrong. Run `ralph run` again, or raise `limits.iterations` / `limits.run_timeout`. |
| A task is done but nothing is committed | Either `git.commit_on_success` is set to false, in which case the package leaves its work in the working tree, or the commit was refused and the run said so on the line after the tick. | `git diff` to read the work, then commit it yourself; a refusal names its own cause — most often an unset `user.email` or a `pre-commit` hook. |
| A task is done and the commit was refused | Git would not make it: usually no `user.name`/`user.email` configured, or a `pre-commit` hook that rejected it. | The line names what Git said. The task is verified and checked off and its changes are still in the checkout, so fix the cause and commit by hand; the work is never repeated. |
| A run's changes are mixed with your own | Everything happens in one checkout, so the first task's commit holds both — as one diff would with `git.commit_on_success` off. | Start runs from a clean working tree, and commit your own work first. |
| The run pauses saying a task changed | The task file was edited while the run was working on it. | Leave `.ralph/tasks.md` alone during a run. Reconcile the edit, then run again. |
| A box is ticked but `ralph status` calls it yours, not the runner's | The box was ticked by hand or by an agent, with no passing checks behind it. | Nothing to fix, but nothing is vouched for either. Untick it to have the loop do the work and earn the tick. |

## Limitations

Worth knowing before you rely on it.

- **Read every change.** Passing checks are evidence for review, not proof that
  a natural-language requirement was satisfied. Nothing here merges or publishes
  anything, and nothing commits unless you asked it to.
- **Nothing is isolated.** One task at a time, all of them in your checkout: a
  later task sees what the earlier ones did and inherits their mistakes just as
  readily, and a run's changes arrive as one diff mixed with whatever was
  already uncommitted. There is no parallel execution and no per-task
  separation to fall back on.
- **There is usually no undo.** By default the package writes no commit, so
  there is no commit to revert: `git checkout -- .` is the only way back and it
  takes the run's work with it. Commit anything you would hate to lose before a
  run — or turn `git.commit_on_success` on, which makes `git revert` the undo,
  one task at a time.
- **No branches, pushes, merges, deployments or pull requests**, no commit
  beyond the opt-in one per finished task on the branch you are already on, and
  no generating a task list from a product idea.
- **Agent CLIs move.** The invocations were exercised against Codex 0.4x and
  Claude Code 2.1.226. A newer CLI that renames a flag is a problem preflight
  will catch at the version floor, not one it can adapt to.
- **Claude Code attempts are not confined** to the workspace — see
  [Agent setup](#agent-setup).
- **Raw worker logs are not fully redactable**, as described above.
- **Wiped logs do not come back.** With `logs.wipe_on_success` enabled, a
  successful task's agent and check output is deleted once its completion is
  durable. The check results and the completion evidence stay, but the output
  behind them is gone and no later run can reproduce it. Logs of stopped passes
  are never wiped.
- **Linux and WSL are the tested platforms.** macOS is likely to work and is not
  verified; Windows outside WSL is not supported.
- **Without `pcntl`/`posix`, Ctrl+C handling is degraded.**
- **Agent cost is not metered** by this package.

## Why so few dependencies

Installing Ralph PHP pulls in one package, and that is on purpose. This section
is the reasoning, for anyone auditing the dependency tree or wondering why a
familiar library is missing.

The one package:

| Package | What it does here |
| --- | --- |
| [symfony/process](https://github.com/symfony/process) | Starts and supervises every command the loop runs — the coding agent and each verification command. The argument-array launch with no shell, both output pipes drained while a briefing is written to standard input, and the exit status read back. |

The rest the package does itself, and each of those is a decision rather than
something nobody got round to:

- **Git** is not a dependency at all any more. Earlier releases ran the `git`
  binary through the component above for worktrees, branches, commits and
  pushes; the package now works in your checkout and leaves Git to you, so
  neither a library nor the binary is needed.
- **Stopping a worker** is this package's own (see [Recovery](#recovery)). A
  process library stops the process it started; an agent's test runner and
  language server are its children, and leaving those running in the project a
  run has just given up on is the failure the repository lock exists to make
  impossible. So the process tree is read from `/proc` and signalled deepest
  first here.
- **The task checklist** is parsed and edited by the package. A Markdown
  library (`league/commonmark`) would read it, but what is written back is one
  checkbox character in a file the user also edits by hand: every other byte,
  including the ones no parser preserves — trailing spaces, tab indentation,
  the exact blank lines — has to survive, and a concurrent edit has to be
  detected by comparing the source that was read. That is a byte-level job, not
  an abstract-syntax-tree one.
- **The command line** is the package's own small parser and help text. A
  console framework would replace them with its own conventions and its own
  error messages; `ralph` prefers to say `Unknown option "--jason" for "ralph
  status".` and name the command to run next, which is a difference you see on
  every mistake. The same goes for the colour of the output
  ([Colour](#colour)): the implementation is a handful of SGR codes and one
  per-stream decision, and `symfony/console` would earn its place as a *command
  framework* rather than as a replacement for that — which means taking its
  argument parsing and its help layout with it.
- **State** is SQLite through PDO, which is the maintained database layer PHP
  ships. There is no schema a query builder or an ORM would help with: eight
  tables, written by one process holding a lock.

## Development

```bash
composer install
composer test              # the whole suite
composer test:installation # install as a dev dependency and as a global tool
composer test:example      # the shipped example project, and a run inside a copy of it
vendor/bin/phpstan analyse src bin tests --level=9
```

PHPStan at level 9 currently reports 44 errors, all of one kind: casts of
values PDO types as `mixed` when a SQLite row is read, plus the same in the
tests that read one. They are known and tracked, and they are why CI runs the
test suite and `composer validate` rather than static analysis.

The suite needs no model credentials and no paid external service: agents are
replaced by a deterministic fixture worker with modes for success, failure,
blocking, slow execution and interruption, and what a run leaves in a checkout
is asserted against temporary Git repositories. CI runs it on every supported
PHP version.

It does use Composer and a network in two places, both of which skip themselves
when Composer is absent: the installation group, which resolves the package's
runtime dependency the way a real `composer require` does, and the
example-project test that runs a task through the loop in a copy of
`examples/text-tools/` — that copy is installed with `composer install` first,
exactly as a reader's would be.

## License

MIT. See [LICENSE](LICENSE).

The loop is named after the Ralph technique, which is itself named after Ralph
Wiggum. The drawing at the top of this file is an original illustration in that
spirit; it is not artwork from the television series, and this package is not
affiliated with or endorsed by its rightsholders.
