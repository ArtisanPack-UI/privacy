# Upgrade Guide

## Upgrading to 1.1.1 (from 1.1.0)

No code or configuration changes are required. Check these points:

- **Data subjects now get emails.** The package sends the verification link when a request is filed, and tells the subject when a request is received, processed or rejected. If your application already sends its own, remove that code or set `'enabled' => false` under `notifications.verification`, `notifications.received`, `notifications.processing` or `notifications.rejected`. The user model needs the `Notifiable` trait, and the `database` channel needs the `notifications` table. The emails go through the queue in `notifications.queue`, so check that a worker runs it before you remove your own.
- **Old verified requests wait for you.** Access and export requests that were verified before the upgrade were never fulfilled. `php artisan privacy:process-requests` reports how many there are. Review them, then run it with `--include-stuck`. One run takes at most 100 (`--limit=N`), so let the queue finish and repeat it until none are waiting.
- **Scheduled deletions need a decision.** Deletions planned with `scheduleForDeletion()` were never carried out, and still are not by default. List the overdue ones with `php artisan privacy:process-deletions --dry-run` (add `--limit=N` if it says there are more), cancel any that should not happen, then run the command or switch on `scheduling.process_deletions.enabled`.
- **Old export files are deleted.** The daily `privacy:purge-expired` run now removes export files that are past their retention period.
- **Breach dates may be wrong.** Earlier versions marked a breach as notified even when no email was sent. Look for breaches whose notification history has `"dispatched": false` or `"recipient_count": 0`.
- **Policies without a publication date** have no page at `/privacy/policy/{version}`. An active one is still shown at `/privacy/policy`.

## Upgrading to 1.0 (from pre-release)

### React / Vue components are now first-class

The package now ships React and Vue equivalents of every Livewire component (cookie banner, consent preferences, data-request form, verification view, privacy dashboard, policy re-consent banner, and all admin managers). They live under `resources/js/react/` and `resources/js/vue/` and are exported as subpath imports from `@artisanpack-ui/privacy`.

If you were previously importing the root entrypoint, switch to a subpath import:

```ts
// Before
import { CookieBanner } from '@artisanpack-ui/privacy'

// After
import { CookieBanner } from '@artisanpack-ui/privacy/react'
```

### `privacy:install` does more

The install command now publishes views, runs migrations (with confirmation), seeds default consent categories, and clears caches. Re-running it is safe — seeding is skipped when categories already exist, and publishes can be re-applied with `--force`.

New flags: `--skip-views`, `--skip-seed`, `--skip-migrate`.

### New scheduled commands

- `privacy:process-requests` — processes pending verified access + export requests
- `privacy:report` — generates compliance reports in JSON or CSV, optionally emailed

Wire them in `bootstrap/app.php`:

```php
->withSchedule(function (Schedule $schedule): void {
    $schedule->command('privacy:process-requests')->daily();
    $schedule->command('privacy:report --period=month --email=dpo@example.com')
        ->monthlyOn(1, '08:00');
})
```

No breaking changes — existing installs keep working.
