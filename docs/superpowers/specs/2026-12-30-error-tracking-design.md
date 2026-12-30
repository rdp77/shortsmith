# Error tracking and fewer emails

Status: approved and built in 0.22.0.

## Why

The owner wants to find and fix every bug in the plugin, and wants email only for serious breaks.
Bugs go to a Sentry-compatible service. Email is for problems the owner has to act on. Logs keep everything.

## Approaches

1. **Fixed email rules in code (recommended).** No extra setting. Changing the list means changing code.
2. A "Serious only / Everything" setting. More flexible, but one more setting, and "Everything" brings the flood back.
3. Serious emails at once and a daily digest for the rest. Drafts are not overlooked, but it still sends routine email and needs the most code.

## Email

Sent, at most once per 24 hours for the same problem (now 1 hour):

- A channel or API key is missing or rejected, or its quota or credit is used up.
- A run crashed, or a job was removed because PHP died repeatedly.
- A video still fails after its third attempt.
- The monthly AI token limit was reached.
- Articles were created, but the Polylang integration has problems.

Logs only: run summaries, rate limits, failures that are retried, recovered stuck videos, changed or deleted videos,
quality gate drafts, similar articles, missing transcripts, failed languages, failed article updates, and failed checks
of published videos. If one of these fails because a key was rejected or credit ran out, the first email rule applies.

## Error tracking

- New switch "Send plugin errors to Sentry" (off by default) and `secret` field "Sentry DSN" in the notification tab.
  The switch is needed because an empty secret field keeps the stored value, so clearing it could not turn sending off.
- A "Send test event" button that works with the unsaved form value and shows the result, including the error.
- Sent through the WordPress HTTP API. No SDK: the plugin has no Composer, and a bundled SDK can clash with other plugins.
- Hooked in once, at the logger, not at every caller.
- Sent: crashes, unexpected failures, and invalid AI output.
- Not sent: rate limits, 5xx and network errors, rejected keys, used-up credit, and missing settings. These are not plugin bugs.
- PHP fatal errors are caught at shutdown when they come from a plugin file or happen during a plugin job.
  A process killed by the server cannot be caught; the existing "stuck" recovery still reports its effect.
- The same problem is sent at most once per hour, to save the Sentry quota.

### Data sent

Event name, message, exception class, file and line, stack trace without function arguments, video ID, site host,
and plugin, WordPress, and PHP versions. Stored secrets are masked. Transcripts, prompts, raw AI output,
and user data are not attached. An error message itself can quote a short part of a service's response.

### Failure behavior

Sending never breaks or noticeably slows a run: short timeout, no retry. After a 429 it waits as long as Sentry asks.
After another failure it pauses for a few minutes. A failed send is written to the PHP error log, not to the plugin
logger, so it cannot loop.

## Out of scope

Performance tracing, JavaScript errors, errors from other plugins or the theme, and a daily digest.

## Checks

- Tests for the email rules, the 24-hour limit, DSN parsing, the event filter, masking, and the fatal error filter.
- A test event against a real DSN, which the owner has to provide.
- Update `README.md` and `CHANGELOG.md`, and bump the version.

## Left to the builder

Class and function names, the exact timeout and pause, and how temporary network errors are recognized.
