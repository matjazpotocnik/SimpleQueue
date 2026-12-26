# SimpleQueue

A background job queue for ProcessWire. Add a job from a template or hook, and LazyCron runs it later. It supports priorities, delayed jobs, automatic retries, and file or database storage.

## Features

- File storage (JSON, no setup) or MySQL/MariaDB storage
- `high`, `normal` and `low` priority, oldest first within each level
- Delayed and scheduled jobs
- Automatic retries with increasing delays
- Failed jobs are kept with their error message, and can be retried
- Pause and resume
- Automatic removal of old completed jobs
- Admin dashboard
- No external libraries or services

## Requirements

- ProcessWire 3.0.200 or newer
- PHP 8.1 or newer
- The core **LazyCron** module, for automatic processing and pruning

## Installation

1. Copy the `SimpleQueue` folder to `/site/modules/`.
2. Go to **Modules > Refresh**.
3. Install **LazyCron**, if it isn't installed yet.
4. Install **SimpleQueue**.

A fresh install also installs the dashboard. Superusers can open it from **Setup > SimpleQueue**. See [Dashboard](DASHBOARD.md).

The module creates these folders:

- `/site/jobs/` for your job files
- `/site/assets/cache/SimpleWire/Queue/` for file storage

Uninstalling removes the saved pause state, the storage folder and the database table, including any queued jobs. Files in `/site/jobs/` are kept.

## Upgrading

1. In the module settings, uncheck **Process via LazyCron** and save. Also disable any cron script of your own that processes the queue.
2. Wait until no jobs are running: `count(queue()->processing())` should return `0`.
3. Replace all the module files.
4. Go to **Modules > Refresh**.
5. Check **Process via LazyCron** again, save, and enable your cron script.

Your queued jobs and settings are kept. The dashboard is not installed automatically on an existing installation. Use the dashboard button in the module settings.

If a job stays in `processing` for a long time, it was probably interrupted. It will run again if it has attempts left, so check that this is safe (for example, that an email wasn't already sent).

**Custom storage drivers (from 0.1.0):** add the `save()`, `acquireWorkerLock()`, `releaseWorkerLock()` and `recoverProcessing()` methods before upgrading.

## Quick start

Create a job file:

```php
<?php namespace ProcessWire;
// /site/jobs/SendWelcomeEmailJob.php

class SendWelcomeEmailJob
{
    public function handle(array $data): void
    {
        $mail = wireMail();
        $mail->to($data['to']);
        $mail->subject($data['subject']);
        $mail->body($data['body'] ?? '');
        if (!$mail->send()) throw new WireException('Mail was not accepted.');
    }
}
```

Add a job to the queue:

```php
queue()->push('SendWelcomeEmailJob', [
    'to'      => 'jane@example.com',
    'subject' => 'Welcome!',
    'body'    => 'Thanks for signing up.',
]);
```

`queue()`, `simplequeue()` and `wire()->simplequeue` all return the same object.

## Job files

- The file goes in `/site/jobs/`, and its name must match the class name exactly.
- The class needs a `handle(array $data)` method.
- Use the `ProcessWire` namespace or no namespace.
- Throw an exception to report failure. PHP errors are caught too.
- A job can run more than once, so make sure repeating it is safe.

## Adding jobs

```php
$jobId = queue()->push(string $handler, array $data = [], array $options = []);
```

It returns the job ID, or `false` if the job couldn't be added. With database storage, a database error throws an exception.

| Option | Type | Default | Description |
| --- | --- | --- | --- |
| `priority` | string | `'normal'` | `'high'`, `'normal'` or `'low'` |
| `delay` | int | `0` | Seconds to wait |
| `at` | int or string | none | Timestamp or date string. Ignored if `delay` is set |
| `max_attempts` | int | `3` | Attempts before the job is marked failed |

```php
queue()->push('SendWelcomeEmailJob', $data, [
    'priority'     => 'high',
    'at'           => '2027-06-01 09:00',
    'max_attempts' => 5,
]);
```

Priorities are also available as `\SimpleWire\Queue\Job::PRIORITY_HIGH`, `PRIORITY_NORMAL` and `PRIORITY_LOW`.

## Processing

LazyCron processes the queue automatically. You can also run it yourself:

```php
$results = queue()->process();    // up to 10 jobs
$results = queue()->process(50);  // up to 50 jobs
```

It returns:

```php
[
    'processed' => 10,  // jobs started
    'succeeded' => 8,
    'failed'    => 1,   // permanent failures and storage errors
    'errors'    => [
        ['job_id' => 'job_...', 'handler' => 'SendWelcomeEmailJob', 'error' => 'Connection refused'],
    ],
]
```

Jobs waiting for a retry are not counted in `failed`. If the queue is paused or another worker is running, the result also has a `message` key.

### Retries

A failed job waits `2^attempts × 60` seconds (at most one hour) before it can run again. With the default of 3 attempts:

| Failed attempt | What happens |
| --- | --- |
| 1 | Retried after 2 minutes or later |
| 2 | Retried after 4 minutes or later |
| 3 | Marked as failed |

### Running without LazyCron

LazyCron only runs when someone visits the site. For a guaranteed schedule, call a template from your server's cron, and protect it with a secret:

```php
<?php namespace ProcessWire;
// /site/templates/queue-run.php

$secret = 'change-this-to-a-long-random-string';
if (!hash_equals($secret, (string) $input->get('key'))) throw new Wire404Exception();

header('Content-Type: application/json');
echo json_encode(queue()->process(100));
```

### Skip LazyCron for one request

LazyCron can run at the end of the request that adds a job. To keep that request from waiting:

```php
if (queue()->push('SendWelcomeEmailJob', $data) !== false) {
    queue()->deferLazyCron();
}
```

This skips automatic processing of all jobs for the current request only. It doesn't pause the queue or block a direct `process()` call.

## Managing jobs

```php
$stats = queue()->stats();  // pending, processing, completed, failed, total

$pending    = queue()->pending(20);   // newest first
$processing = queue()->processing();
$completed  = queue()->completed(50);
$failed     = queue()->failed(10);
$job        = queue()->get($jobId);

queue()->retry($jobId);     // retry a failed job, attempts start again
queue()->delete($jobId);    // delete one job
queue()->clear('failed');   // delete all jobs with this status
queue()->prune(86400);      // delete completed jobs older than 24 hours
```

### Pause and resume

The pause applies to all requests until you resume. A job that is already running is not stopped, and new jobs can still be added.

```php
queue()->pause();
queue()->isPaused();  // true
queue()->resume();
```

### Job properties

| Property | Type | Description |
| --- | --- | --- |
| `id` | string | Unique job ID |
| `handler` | string | Class name |
| `data` | array | Data passed to `handle()` |
| `priority` | string | `high`, `normal` or `low` |
| `status` | string | `pending`, `processing`, `completed` or `failed` |
| `attempts` | int | Attempts so far |
| `max_attempts` | int | Maximum attempts |
| `created_at` | int | When the job was added |
| `execute_at` | int | When the job can run |
| `processed_at` | int or null | When the job was last started or finished |
| `last_error` | string or null | Last error message |

Helper methods: `isReady()`, `isDelayed()`, `canRetry()`, `getDelay()`, `getAge()`, `getPriorityLabel()` and `getStatusLabel()`.

Retry all failed email jobs:

```php
foreach (queue()->failed(50) as $job) {
    if ($job->handler === 'SendWelcomeEmailJob') queue()->retry($job->id);
}
```

## Settings

| Setting | Default | Description |
| --- | --- | --- |
| Queue Driver | File Driver | JSON files or the ProcessWire database |
| Jobs Per Run | 10 | Maximum jobs per LazyCron or dashboard run |
| Process via LazyCron | on | Process the queue automatically |
| LazyCron Interval | every minute | From 30 seconds to 1 hour |
| Auto-Prune Completed Jobs | on | Remove old completed jobs once a day |
| Keep Completed Jobs | 1 week | From 1 day to 90 days |

## Storage

### File driver (default)

One JSON file per job, in `pending`, `processing`, `completed` and `failed` folders. It suits small and medium queues on a single server with a local disk.

**Do not delete `/site/assets/cache/SimpleWire/Queue/` during cache cleanup.** Deleting this directory also deletes pending jobs, including scheduled jobs. Use database storage for jobs that must survive cache cleanup.

Broken job files are moved to `quarantine` and logged. They are not counted or removed automatically.

### Database driver

Jobs are stored in the `simple_queue_jobs` table, which is created on first use. It suits larger queues. Invalid rows are marked as failed and kept in the table. They are counted, but can't be listed.

**Changing drivers does not move existing jobs.** Let the queue empty first.

## Good to know

- Only one worker runs per queue at a time.
- The next worker recovers up to 100 interrupted jobs. A job with attempts left may run again even if its previous attempt already sent an email or made another change. Jobs with no attempts left are marked failed.
- Jobs run inside a PHP request, not in a separate process. Keep **Jobs Per Run** low for slow tasks.
- Job data may contain private content. Block web access to `/site/assets/cache/`, and check this on IIS and other servers that don't use `.htaccess`.

## Troubleshooting

**Jobs are not running**

- Check that LazyCron is installed and **Process via LazyCron** is on.
- Check that the queue isn't paused.
- The site needs visitors, or your own cron job.
- Check the `queue` log.

**Handler not found**

- Check that `/site/jobs/YourJob.php` exists and the class name matches, including upper and lower case.

**A job keeps failing**

- Read `queue()->get($jobId)->last_error`, fix the job file, then call `queue()->retry($jobId)`.

## Development checks

Run these from the module folder:

| Command | What it does |
| --- | --- |
| `php tests/reliability.php` | Tests the queue with temporary file storage. No site or mail needed. |
| `php tests/dashboard.php` | Tests the dashboard without a live queue. |
| `node tests/tabs.cjs` | Tests the dashboard tabs in a browser. Needs Playwright and the module inside a ProcessWire site. |
| `php tests/database.php` | For the local `feri` database only. Creates and removes a temporary database. |

## License

MIT
