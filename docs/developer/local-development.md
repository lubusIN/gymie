# Local Development

## Starting the App

Run the full local stack (Laravel server, queue listener, and Vite dev server) with one command:

```bash
composer run dev
```

Or start services individually:

```bash
php artisan serve   # or use `herd` with Laravel Herd
npm run dev         # Vite asset watcher
```

## Queue Worker & Scheduler

Background jobs (imports, exports, queued notifications) require a running queue worker:

```bash
php artisan queue:work
```

Time-based tasks require the Laravel scheduler:

```bash
php artisan schedule:work
```

::: info
The scheduler must run continuously to trigger daily tasks. When those tasks dispatch queued jobs, a queue worker must also be running to process them.
:::

### Scheduled Tasks

Defined in `routes/console.php` (controlled by `gymie.schedule_default_commands`):

| Command | Schedule | Purpose |
| :--- | :--- | :--- |
| `gymie:subscriptions` | Daily at `00:00` | Mark expired subscriptions |
| `gymie:invoices --mark-overdue` | Daily at `00:00` | Mark overdue invoices |
| `gymie:expenses` | Daily at `00:00` | Mark overdue expenses |
| `gymie:inactive-members` | Daily at `09:00` | Send inactive member reminders |
