# SimpleQueue Dashboard

SimpleQueue installs its admin dashboard on a fresh install, but the queue works without it. Open **Setup > SimpleQueue** as a superuser. On an existing SimpleQueue installation without the dashboard, refresh the module list and use **Install dashboard** in SimpleQueue's module settings.

The dashboard shows the count and up to 50 jobs for each status: Pending, Processing, Completed and Failed. The database driver can count malformed records that the dashboard cannot display as jobs. The dashboard does not display job payloads. Completed jobs remain visible until they are pruned according to the queue's settings.

Expand **Job handlers** to see the handler files and when each file was last modified. With file or database storage, select a filename to filter all status tabs to that handler. Select **All handlers** to clear the filter. The queue controls stay above the list and always apply to the whole queue.

**Pause processing** prevents new worker runs. A worker that has already started is not interrupted, and new jobs can still be queued. **Resume processing** lets later runs pick up ready jobs; it does not start a worker itself. Neither action deletes jobs or changes the LazyCron settings.

**Run pending jobs** processes up to the configured **Jobs Per Run** limit, without waiting for LazyCron. It is unavailable while paused and does not run jobs scheduled for later. This is a real worker run and can send queued emails.

Run `php tests/dashboard.php` from this module's directory to test the controls and views without connecting to a live queue.
