# AI_USAGE.md

## Where AI helped

I used an AI coding assistant (Qwen4, locally hosted via Unsloth, driven
from the command line) as a pair programmer for most of this project.

- Design: the architecture in BLUEPRINT.md (staging table plus SQL diff,
  advisory-lock apply, streaming to fit the 128M memory budget) was drafted
  with the AI, then reviewed and edited by me. A couple of options were
  rejected along the way, for example doing the diff in PHP arrays instead of
  SQL, and running the MCP server as a separate Node service.
- Implementation: the AI wrote most of the code, one step at a time against
  the blueprint. Each step ended up as its own commit with tests.
- Tests: the test runner and most test cases were AI drafted. I decided which
  behaviours mattered most (idempotency, stale data losing, concurrency, the
  200k row memory budget) and reviewed the assertions.
- Debugging: when a test failed I pasted the output to the AI, it proposed a
  fix, and I re-ran the suite to verify.

What stayed mine: the requirements, every decision in DECISIONS.md, reviewing
the generated code, and running everything myself. I did not commit anything
I could not explain.

## Where the AI output was wrong

The clearest example is the 200k row memory test. For that step the AI had
`bin/sync --format=json` load all the classified rows with `fetchAll()` and
print them in one go. It looked reasonable and passed every smaller test, but
the brief requires a 200k row dry run under `memory_limit=128M`, and the new
test died with "Allowed memory size of 134217728 bytes exhausted". I only
noticed because I ran the tests. The code was plausible and self-consistent,
and review alone would not have caught it, so a failing test was the only
thing that proved it.

The fix was to stream the JSON out via keyset pagination (commit `0fb0169`),
after which the same test passes.

Two smaller ones, same pattern:

- The first version of the concurrency test queried `enrolments.first_name`,
  a column that does not exist because names live in the `people` table. It
  failed with `SQLSTATE[42703]: Undefined column`, and I fixed the test before
  trusting the concurrency result.
- The first version of the MCP test could hang the whole suite forever. The
  test read the server response with an untimed `fgets()`, and the server
  could block on a database lock at startup, so the suite just sat there with
  no output. I noticed it stalled, and the fix was a read timeout in the test
  plus a `lock_timeout` on migrations, so a stuck session now gives a clear
  error instead of a silent hang.

The takeaway for me: AI code that looks right proves nothing, only an executed
test does. That is why the test suite here is plain and focused on behaviour.
