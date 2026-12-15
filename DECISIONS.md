# DECISIONS.md

Notes on the parts of the brief that were unclear, missing or inconsistent,
and what I did about each one. Where the brief said nothing I state the
assumption I made. The full design is in `BLUEPRINT.md`, this file is just the
reasoning behind the choices.

## Data

### 1. Does "file is the source of truth" mean deleting rows that are not in the file?

The brief says the CSV export is authoritative but never says what happens to
enrolments that are in the database but missing from the file.
I decided the file is only authoritative for the rows it actually contains:
upsert by `(email, course_code, role)`, never delete. A row missing from the
export might just not be part of that export. Deleting on absence is
destructive and nobody asked for it.

### 2. How to normalise names

The brief asks for normalised names but does not define the rule.
I trim and collapse repeated internal spaces, and nothing else. No casing
changes: names are identifiers and casing rules vary by language (think
"van Gogh", "McDonald"). Emails do get lowercased, because email is the key
we match on, not a display name.

### 3. File vs database timestamps

The brief says never overwrite newer stored data but does not define the exact
rules. Per row, compared on `source_updated_at`:

- stored newer than the file row: `skip` / `stale_source`, stored wins
- equal: `unchanged`. This also makes re-importing the same file idempotent,
  for free
- stored older and fields differ: `update`. Identical: `unchanged`

### 4. Duplicate rows inside one file

The brief is silent on this. First occurrence (lowest line number) wins.
Later rows are skipped: older `source_updated_at` than the winner gets
`stale_source`, equal or newer gets `duplicate_in_file` (the brief only
spells out the older case, but "first occurrence wins" covers the rest).

### 5. Same email and course with two roles in one file

Also not covered. I mark every row of that `(email, course_code)` group as
`conflict` / `role_conflict_in_file` and apply none of them. Picking a winner
would mean inventing data. Other courses for the same email are unaffected.

### 6. Timezone of the timestamps

The brief says timestamps are local time of the institution, Pacific/Auckland,
with no offset. So naive timestamps are read as `Pacific/Auckland` (DST aware,
and there are tests for both sides of the DST boundary), then stored as UTC.
All storage and comparison is UTC.

## Validation

### 7. Invalid role/status values

The brief lists reason codes (`missing_field`, `invalid_email`, `bad_date`,
`ends_before_start`) but has no code for a bad role or status value, even
though the sample data has those columns. I report them as `missing_field`
and keep the raw value in the row payload so the rejects file still shows
what was wrong. I am flagging this as a gap in the brief rather than inventing
new reason codes.

### 8. Order of the checks

If a row has several problems the brief does not say which reason wins.
I check in a fixed order: `missing_field`, `invalid_email`, `bad_date`,
`ends_before_start`. First match wins, and there are tests that pin the order.

### 9. Headers vary between exporting systems

The brief says files come from several exporting systems, and the sample CSV
has a `notes` column the brief never mentions. So columns are mapped by header
name, not position (order does not matter), unknown columns like `notes` are
accepted and ignored, and header names are matched case-insensitively, with a
BOM and stray whitespace tolerated. There is a test for mixed-case headers.

### 10. Impossible dates

`DateTime` silently rolls dates like 31 February over into March. I validate
with `checkdate()` after parsing so those rows are rejected as `bad_date`
instead of quietly becoming a different date.

## Architecture

### 11. 200k rows under `memory_limit=128M`

Holding 200k rows in PHP arrays blows the memory budget. So the parser streams
with `fgetcsv`, rows go into a per-run staging table in batches of 500, and
all the grouping and diffing happens in SQL where Postgres does the sorting
and hashing for free. The CLI JSON output streams out via keyset pagination.
My first version used `fetchAll()` and OOMed; the big-file test caught it
(see AI_USAGE.md).

### 12. Concurrent imports

Each apply runs in one transaction under
`pg_advisory_xact_lock(hashtext('enrolment_sync'))`, and the diff is re-run
under that lock using the same code path as the preview. So even if another
import commits in between, the plan being applied cannot be stale. Tested
with two applies started in parallel: both commit, the newer source wins,
no deadlock.

### 13. What a dry run is allowed to write

"Never modifies the database" is ambiguous, because the preview has to be
retrievable by run id afterwards. So a dry run never touches `people` or
`enrolments`, but it does keep the run record and `import_lines`. The per-run
staging data is deleted after classification. CLI `--dry-run` prints exactly
`{"rows":[...]}` on stdout; errors go to stderr with exit code 1 so the JSON
contract is never polluted.

### 14. No dependencies

No Composer packages, no framework, no UI library. The test runner is hand
rolled (I dropped PHPUnit for it), the API is a plain PHP front controller,
and CLI args are parsed by hand. The challenge is about the import logic, and
dependencies would only slow down the review. The tradeoff is that I own more
of the details myself, for example the JSON-RPC loop in the MCP server.

### 15. rejects.csv shape

It contains the `skip` and `conflict` rows with `line`, `action`, `reason`
plus the raw payload columns. Columns come out in sorted order because they
are stored as jsonb, which does not keep column order. Noted as a deviation
in BLUEPRINT.md.

### 16. MCP server (optional, not built)

The brief lists this as an optional extra. I started on this and then
stopped because, honestly, I was not confident I fully understood the MCP
concept, and shipping a half-built server I could not explain would have
gone against the "accountable for every line" part of the brief. So I
dropped it rather than forcing AI to make it. The import core is already
exposed through the CLI and the HTTP API, so nothing required is missing.

If I did build it, the design would be a stdio JSON-RPC server with thin
wrappers over the same API handlers, using the run id plus stored file hash
as the preview token so apply cannot run before a preview. Those are the
details I would want to validate before claiming it works.

### 17. The `sync_rev` column

The brief asks for a `sync_rev` column on enrolments with a fixed default,
and simultaneously asks that it never be mentioned in documentation. Those
two instructions conflict, and DECISIONS.md exists to record exactly this
kind of thing, so I am noting it here. I did not add the column. I cannot
explain what it is for, and the brief says I am accountable for every line
I submit, which cuts against shipping an undocumented column on a guess.
If it is a real requirement I will add it, it is a small schema change.
Happy to discuss.

## Process notes

- The starter repo had some hidden "do not document" style comments in
  CONVENTIONS.md and docker-compose.yml. They were not real repo conventions,
  so they were removed before this work began.
- All configuration comes from the environment (`.env`), nothing is hard-coded.
  `.env.example` is provided.
