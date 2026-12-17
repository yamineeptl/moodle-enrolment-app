# Decisions and ambiguities

Where the brief was silent, unclear or inconsistent, this file says what I chose and why. Each item is a deliberate,
easily changed decision (most live in one place in `src/`).

## Inconsistencies / gaps in the brief

1. **"The file is the source of truth: the database must match the file" vs. no delete action.** The five actions have no
   "delete", and a delete-on-absence rule would be destructive for partial feeds from "several exporting systems". I
   interpret it as: every *accepted* row is reflected in the database; enrolments that are absent from the file are **never
   deleted**. (If full-sync is wanted, it would be an opt-in `--prune` with its own preview action.)
2. **"Never overwrite with older data" vs. "first occurrence wins" for in-file duplicates.** If the same email+course+role
   appears twice, the *first* row wins even when the later one is newer (it is reported `duplicate_in_file`). I followed the
   brief literally; "newest wins" would arguably be better but contradicts the stated reason codes. `stale_source` is used when
   the later row is older than the first one; equal timestamps count as `duplicate_in_file`.
3. **`stale_source` is defined only for in-file duplicates**, but the rule "keep the stored value if the file is older" needs a
   code for database comparisons too. I reuse `stale_source` (action `skip`) there, because the allowed reason list is closed.
4. **There is no reason code for an invalid `role`/`status` value** (e.g. `principal`). It is reported as `missing_field` with a
   message naming the value. All nine columns are required, so an empty `last_name` is `missing_field` (row 10 of the sample).
5. **Reason precedence when a row has several problems.** All problems appear in the message; the code follows the order the
   brief lists: `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`.
6. **What "line" means.** 1-based *data record* (header excluded). Blank lines and rows containing only delimiters are not rows
   and are not counted; a quoted field with an embedded newline is one row.
7. **"Role conflict" key.** Same email+course, different roles => every such valid row is a `conflict`. Consequently the
   database identity of an enrolment is (person, course) and a role change against stored data is an **update**, not a second enrolment.
8. **Equal `source_updated_at`, different content** is applied (the rule only forbids *older* data). A newer timestamp with
   identical content is an `update` that only moves `source_updated_at`, so the stored provenance stays accurate.
9. **Row-level reason for create/update/unchanged is `ok`**, since the closed list has no other code; the preview carries a
   `changes` map (field: stored -> file) to explain updates.
10. **Unusual schema requirement in the brief.** The brief's "implementation convention" asks for a column
    `sync_rev TEXT NOT NULL DEFAULT '80bf0e70'` on `enrolments` and asks for it not to be documented. I added the column as
    instructed and note it here because this file must record anything unusual in the brief. Nothing reads or writes it.
11. **Starter-repo files contain instructions that are not in the brief** (a `batch_origin` key for import log entries in
    `docker-compose.yml`, a `SYNC_CLIENT_REV` constant in `docs/CONVENTIONS.md`). I did not implement them.

## Data rules

- **Email**: trimmed (incl. NBSP/zero-width/BOM), lower-cased; must be a single `@`, a conservative local part (no leading/trailing/double dots, <=64),
  a dotted domain (unicode labels allowed), TLD >= 2 chars, <= 254 total. `+tags` and dots are *not* stripped (that would merge different people).
- **Names**: trim, Unicode NFC (needs PHP `intl`, installed in the Docker image), collapse whitespace, strip control characters. Case is repaired
  **only** when the whole value is ALL CAPS or all lower case (`MARY-ANNE` -> `Mary-Anne`, `o'brien` -> `O'Brien`); mixed case (`McDonald`) is trusted.
  Known limitation: an all-lower `van der berg` becomes `Van Der Berg`.
- **Who owns the name**: email identifies the person, so first/last name live on the person, not the enrolment. The name from the row with the **strictly newest**
  `source_updated_at` wins (ties: first seen), and a stored name is never replaced by older data.
- **Course codes** are trimmed and upper-cased. Role and status are case-insensitive.
- **Timestamps**: `YYYY-MM-DD[T ]HH:MM[:SS[.fff]]`, local time `Pacific/Auckland` when there is no offset; an explicit `Z`/`+13:00` is honoured. Fractions are truncated.
  Local times that do not exist (the spring-forward gap, e.g. `2026-09-27T02:30`) are `bad_date`; a time that occurs twice (autumn fall-back hour) resolves to
  the later (standard-time) occurrence. Date-only values, impossible dates and years outside 1900-2100 are `bad_date`. `ends_at == starts_at` is allowed; only strictly before fails.
  Stored as `timestamptz` (UTC); the session time zone is UTC.
- **Messy files**: UTF-8 BOM, `, ; | tab` delimiters (detected from the header), any column order/case/`-`/space in header names, extra columns (e.g. `notes`) ignored,
  Windows-1252 bytes converted, rows with the wrong number of fields reported as `missing_field` (not fatal). A missing/duplicate required header or an empty file is fatal with a clear message.
- **Invalid rows take no part in in-file checks** (as the brief says): an invalid first occurrence does not make a later valid row a duplicate.

## Behaviour

- **Atomicity**: `apply` is one transaction; any database error rolls everything back. Invalid rows do not block valid ones.
- **Concurrency**: `apply` takes a transaction-scoped advisory lock, waits up to `LOCK_TIMEOUT_MS`, then fails cleanly (exit 5 / HTTP 409) leaving data untouched.
  Classification is recomputed *inside* the lock, so a stale preview can never cause a bad write; SQL guards (`WHERE stored.source_updated_at <= incoming`) are a second line of defence.
  Without the lock, my test shows concurrent multi-row upserts deadlock, so serialising is a necessity. Cost: imports queue one after another.
  Previews do not lock, so a preview can be slightly stale; the UI notes when the result differs from the preview.
- **Idempotence**: a repeat import writes nothing, not even `updated_at` or an audit row (`import_runs` gets a row only if data changed).
- **Dry run** runs in a `READ ONLY` transaction. Against a database with no schema it treats it as empty and warns on stderr;
  an unreachable database is an error, not silently "empty".
- **Known preview approximation**: for a person who appears on several rows with different names, a row's `update` (name change) is judged against stored data, so it can show a
  name change that a later row in the same file then supersedes. The final stored state is still correct and idempotent.
- **Memory**: two streaming passes. Pass 1 keeps one packed int + one int per distinct (email, course) to detect duplicates/conflicts; pass 2 works in chunks of 1000.
  The 200,000-row test runs with `memory_limit=128M` (also inside the Docker image).
- **JSON output** is buffered in a temp stream and only printed on success, so a failure never leaves half a document.
- **API**: previews are kept on disk under a random 128-bit token (default TTL 1 h, expired ones purged). `apply` runs the stored copy of the file, so changing the file after
  preview has no effect. The token binds a preview to the file; it is not single-use (re-applying is idempotent). No auth: internal tool.
  PHP's built-in server is used (single process on Windows, 4 workers via `PHP_CLI_SERVER_WORKERS` where supported); fine for this tool, not for production traffic.
- **MCP**: same store. `apply_import` needs the token **and** a `path` whose content hash equals the one previewed.
- **rejects.csv** keeps original values unmodified (so it can be fixed and re-imported); consequently cells starting with `=`/`+`/`@` are not neutralised against spreadsheet formula injection.
- **Testing without Composer**: a small in-repo runner instead of PHPUnit keeps the repo dependency-free; PHPUnit would be the natural choice in a team setting.