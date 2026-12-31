# Tests

Regression tests for the security-sensitive parts of the bot. No external
dependencies — plain PHP, run from the project root.

```bash
php tests/run.php
```

Run a subset by substring:

```bash
php tests/run.php signature
```

Each file runs in its own PHP process, so static caches, constants, and the
default timezone stay isolated. Exit status is non-zero if anything fails.

## What is covered

| File | Protects against |
| --- | --- |
| `test_http_signature.php` | Actor impersonation via an unbound signing key; unsigned bodies/targets; stale or missing `Date`; forged `activity.actor`; signed GETs (authorized fetch) that do not verify |
| `test_parallel_requests.php` | Concurrent deliveries crossing results between inboxes, skipping the SSRF guard, or overrunning the run deadline (uses a local `php -S` server) |
| `test_delivery_queue.php` | Queue rows lost, double-claimed, or retried without backoff when deliveries fail; permanent failures (410 Gone) retried for a day; `/health` missing a stalled queue; Accepts sent once inline instead of queued with retries |
| `test_url_guard.php` | SSRF to loopback, private, link-local, and cloud-metadata addresses; DNS rebinding; redirect escapes |
| `test_log_summary_xss.php` | Stored XSS in the admin activity log from remote activity JSON |
| `test_replay_protection.php` | Replay of captured signed activities; an activity that failed to process dropped as a replay when retried; migrations left half-applied, or skipping the rest of a file after an expected error |
| `test_timestamps.php` | UTC/local drift that backdated federated `published` times |
| `test_auth.php` | Admin login brute force; bot username enumeration via response timing, including passwords hashed at an older, cheaper bcrypt cost |
| `test_public_posts.php` | The public posts API leaking private/direct posts, skipping or repeating posts across pages, missing edits and deletes, or storing client addresses; outbox `min_id` paging skipping posts |
| `test_boosts.php` | Boosts never reaching the author; a boost a server lost impossible to resend, or resent as a second boost; followers-only posts, non-posts or forged Notes boosted; boosts gone missing or repeated across profile and outbox pages; remote boosted text reaching the page as markup; strangers editing or deleting a boosted post; a boosted post's deletion not reaching the booster's followers |
| `test_replies.php` | Replies never reaching the author (or their edits and deletion); reply targets stored as typed; a remote document redirecting delivery to a third party; replies widening visibility; direct messages, their edits or deletion sent to followers' servers or relays |
| `test_quotes.php` | Quotes of another bot here stuck pending on Mastodon (quoted post named by its web page URL, or no matching `quoteAuthorization` stamp); followers-only posts approved for quoting; quotes of remote posts never requested, approved by someone other than the quoted author, or still shown approved after a withdrawal; old or failed quotes never repaired by the queue runner, or repaired twice; followers-only posts or edits sent beyond their audience |
| `test_threads.php` | Replies listed as separate posts on the profile instead of in their thread; threads exposing followers-only posts; reply loops |
| `test_web_pages.php` | Remote reply markup reaching the page, forged or hijacked remote replies, replies out of date order; media showing past a content warning; post counts revealing private posts; posts unreachable past the first page; replies on the homepage; missing `lang`, `<time>` and decorative-image markup |
| `test_actor_bio.php` | Bios showing doubled line breaks on other servers (raw `\r\n` left after `<br>`); bio links and tags not clickable |
| `test_note_language.php` | Post language not reaching other servers (missing `contentMap`/`summaryMap`) |
| `test_admin_pages.php` | Admin forms nested in forms (Clear Draft publishing the post); inline event handlers the CSP blocks (destructive actions losing their confirmation); labels tied to no control; mangled actor names in the log; an empty or failed publish losing the draft or deleting staged media |
| `test_media_redirect.php` | Open redirect and header injection on media upload |

## Conventions

- Tests use IP literals rather than hostnames, so the suite passes offline and
  never depends on DNS.
- Database-backed tests call `scratch_app()`, which builds a throwaway SQLite
  database in a temp directory and removes it at shutdown. The project's own
  `data/activitypub.sqlite` is never touched.
- Where logic lives in a template or script rather than a function,
  `extract_source()` lifts the real code so the test tracks production rather
  than a copy of it.
- `test_timestamps.php` deliberately pins a non-UTC zone
  (`Europe/Bratislava`) to reproduce the conditions of the original bug.

## Assertions

`check($name, $bool, $detail)` and `check_same($name, $expected, $actual)`;
group related assertions with `test_group($name)` and end the file with
`test_finish()`.
