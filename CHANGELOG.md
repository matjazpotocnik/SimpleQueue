# Changelog

## 0.2.2 - 2026-12-27

- The dashboard now lists handlers with their last modified dates, and can filter jobs by handler. Queue controls still apply to all jobs.
- Clearer dashboard messages for failed runs and jobs that can't be shown.
- Jobs with an invalid `at` date are now rejected.
- Uninstalling now clears the pause setting.

## 0.2.1 - 2026-12-25

- Fixed an upgrade error where ProcessWire could not find the database driver. SimpleQueue now registers its class loader before the upgrade uses the driver, even if the module has not initialized yet.
- Added `ProcessSimpleQueue`, an admin dashboard for superusers to view job counts, list pending, processing, completed and failed jobs, and pause or resume the queue. Fresh installs include it, but SimpleQueue works without it.

## 0.2.0 - 2026-12-24 (local reliability update)

- Job data and handler names are checked before queuing. If the data can't be saved as JSON, adding the job returns `false`.
- Job files are written safely: the old file stays until the replacement is saved.
- Retries update the existing job instead of deleting and re-adding it. If saving a result fails, the job is kept.
- A job's status and attempt count are saved as soon as a worker picks it up, including on the last attempt.
- Only one worker runs per queue at a time. Interrupted jobs are retried if they have attempts left; otherwise they're marked failed. If the previous attempt sent an email before it could record success, a retry may send it again.
- Broken job files are set aside so they don't block other jobs.
- The worker catches PHP errors as well as exceptions. Pausing the queue now uses the correct `WireCache` reference.
- The file driver uses less memory when choosing the next jobs. It still scans the pending files and keeps the same priority and scheduling rules.
- New database queues support larger job data. The module upgrade widens the job data column in existing queue tables without creating a table for file-only installs.
- Code that adds a job can use `deferLazyCron()` to skip automatic queue processing for that request. Job schedules and later runs aren't affected.
- The settings form shows the actual checkbox defaults and explains when LazyCron is needed. Blank job limits and pruning ages use their defaults.
- Invalid UTF-8 and oversized error messages no longer prevent the worker from saving a retry or failure.
- The email example uses the built-in queue helper and standard mail methods.
- Uninstall no longer creates a database queue table just to drop it.
- Added tests for file storage, multiple workers, MySQL upgrades, and database locking.

**Custom storage drivers:** Implement the new methods for saving jobs, locking workers, and recovering interrupted jobs before upgrading.

## 0.1.0 

- Original from WireCodex
