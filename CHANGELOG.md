# Changelog

Every released version of Ralph PHP, newest first, and what changed in it.

A release is a Git tag named `v` + its number — `v0.1.1` — and the same number
is what `ralph version` prints, so a bug report and a tag always name the same
code. Numbering follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
While the major version is 0 the minor number carries breaking changes, which
for this package means the shape of `.ralph/config.json`, the task checklist
syntax, the exit codes, the JSONL event schema and the adapter interface.

Changes not in a release yet are collected under **Unreleased** and move into a
version's section when it is tagged.

## Unreleased

### Changed

- `git.commit_on_success` is **on by default**. A finished task is committed on
  the branch you already had checked out, with the task in the message, so `git
  log` is the account of a run and `git revert` undoes a task at a time. The
  case this package is for is the run nobody watches, and ten tasks in one
  undifferentiated diff is not an account of one. Set it to false for the
  previous behaviour: the work left in the working tree, for you to read with
  `git diff` and commit yourself. Nothing else about it changed — the commit is
  still made only after the checks have passed and the box is ticked, a commit
  that cannot be made still costs nothing but the commit, and nothing is
  branched or pushed either way. Git is therefore required for a default run.

- Every tool call a quiet run shows is drawn in a box, the way a command
  already was: the tool on the rim, the file, pattern or command inside it. A
  `Read` and a `Bash` are both the agent at work on your checkout, and one
  shape for all of them is easier to find in the scrollback than a line of
  `⏺ Read(…)` among the agent's prose. The diff under an edit keeps its rule
  down the left — code padded to a box's width no longer lines up.

### Fixed

- A box holding a non-Latin path could be wrapped a column early, or broken in
  the middle of a character. The wrapping is measured in characters now, as the
  padding that squares the box always was.

## 0.1.1 — 2026-11-22

Housekeeping only: no behaviour changed, and no configuration or command
changed with it.

### Added

- New setting called `git.commit_on_success` which, when set to true, commits the changes in the work tree after a task is successful.

### Added

- This changelog, so what changed between two versions can be read without
  reading the Git history.

### Fixed

- `ralph version` reported `0.1.4`, a version that was never tagged and never
  released. It reports `0.1.1` again, which is the release it belongs to. The
  number in `Ralph::VERSION` had been moved ahead of the tags; the two agree
  from here on.

### Changed

- The illustration at the top of the README is narrower, so the badges below it
  are the first thing read.

## 0.1.0 — 2026-11-21

First release: the loop, both agents, and the recovery around them.

### Added

- **The loop.** `ralph run` takes the pending `- [ ]` items of
  `.ralph/tasks.md` in file order, one at a time: it assembles the briefing,
  runs the agent in your checkout, runs your `checks` commands itself, and only
  then ticks the box. A zero exit code from an agent is never enough on its own.
- **Both agents.** Codex and Claude Code, each as its own adapter with its own
  tested invocation, streamed output and normalized result. The agent is chosen
  by the `agent` setting or `run --agent NAME`, and a missing executable or
  unusable credential is a readable preflight error rather than a silent
  substitution of the other one. Further agents register through the adapter
  interface without touching the runner.
- **Commands.** `init`, `preflight`, `run`, `status`, `logs`, `resume`, `retry`,
  `help` and `version`, with `status --json` and JSONL events for anything
  reading a run as a program rather than as a person.
- **Three outcomes per attempt.** A candidate implementation, a question only a
  person can answer, or an execution error — the same three whichever agent ran,
  so verification does not depend on which one it was.
- **Verification you own.** The `checks` commands are snapshotted at run start,
  so an agent editing them mid-run cannot replace what it is judged by. A
  failure's output becomes evidence in the next attempt's briefing, up to
  `limits.attempts_per_task`, and the box stays unticked throughout.
- **Limits.** Iterations per run, attempts per task, a per-task timeout and a
  total run-time budget, all preserved across a resume. `--bail` ends a run at
  the first task it gives up on.
- **Recovery.** A repository lock keeps one runner per checkout. Ctrl+C stops
  the agent's process tree where `pcntl` and `posix` allow it, records the
  interruption and leaves every file alone. `ralph resume` reconciles what it
  finds, including a pass that earned its checkbox but was interrupted before
  writing it — that one only writes the box.
- **Almost nothing done to Git.** A run leaves changes in your working tree and
  ticked boxes in your checklist; no branch, no stash, no push and no commit
  unless `git.commit_on_success` asks for one.
- **State and memory.** Runs, tasks, generations, attempts, verification
  results and blockers in SQLite under `.ralph/runtime/`, with bounded notes
  from earlier attempts carried into later briefings.
- **Logs.** Per-task agent and verification output, with declared credentials
  redacted from everything the package writes, and an optional retention switch
  that deletes a successful task's own logs.
- **An example project.** `examples/text-tools/` is a small package with its
  own suite and checklist, which the test suite runs a real task through in a
  copy of itself.
