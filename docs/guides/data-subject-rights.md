# Data subject rights

The package supports four rights out of the box: **access**, **export**, **deletion**, **rectification**. Disable any of them via `data_requests.allowed_types`.

## End-user flow

1. User submits a request via the `<DataRequestForm />` / `<livewire:privacy-data-request-form />` component
2. The package emails a verification link (when `require_verification = true` and `verification_method` is not `manual`)
3. User confirms the link → the request moves to `processing` and the user is told it was received. Access and export requests are queued for `privacy:process-requests`
4. `privacy:process-requests` fulfils the queued requests. Deletion and rectification requests wait for an admin
5. On completion, `DataRequestCompleted` is sent with a download URL when applicable. The export is also offered on the user's privacy dashboard until the file expires (`export.file_retention_minutes`)

The user model needs Laravel's `Notifiable` trait to get these emails. See [Notifications](../../CONFIGURATION.md#notifications) for the channels and for switching one off.

## Auto-processing

Configure per-type in `config/artisanpack/privacy.php`:

```php
'data_requests' => [
    'auto_process' => [
        'access'   => true,   // fulfil verified access requests
        'export'   => true,   // generate the export file and email a download link
        'deletion' => false,  // ALWAYS manual — never auto-delete
    ],
],
```

Requests are fulfilled by an Artisan command, which the package does not schedule for you. Add it to your scheduler:

```php
$schedule->command('privacy:process-requests')->daily();
```

The command skips requests that an admin has approved, completed or rejected, so approving a request means you fulfil it by hand.

### Requests from before 1.1.1

Before 1.1.1, verified requests were never picked up. The command reports how many of those are still waiting but does not touch them, because they can be months old. Look at them first, then process them:

```bash
php artisan privacy:process-requests --include-stuck --dry-run
php artisan privacy:process-requests --include-stuck
```

One run takes at most 100 requests (`--limit=N`). Let the queue finish, then repeat this until a normal run no longer reports waiting requests.

## Deadlines

`due_at` is set from `data_requests.response_days` keyed by regulation (`gdpr` defaults to 30 days; `ccpa` to 45). The compliance report tracks deadline compliance — see `privacy:report`.

## Programmatic API

```php
use ArtisanPackUI\Privacy\Facades\Privacy;

$request = Privacy::dataRequests()->createAccessRequest($user, 'Reviewing my data');
$request = Privacy::dataRequests()->createExportRequest($user);
$request = Privacy::dataRequests()->createDeletionRequest($user);
$request = Privacy::dataRequests()->createRectificationRequest($user);
```

## Deletion strategy

`Privacy::deletion()` proxies the `DataDeletionService`. By default it anonymizes via `AnonymizationService` (preserves referential integrity) rather than hard-deleting. Override on a per-model basis with a `deletePersonalData()` method on the model.

### Scheduled deletions

`Privacy::deletion()->scheduleForDeletion($user)` plans a deletion after the grace period (`deletion.grace_period_days`). Nothing is deleted until you run:

```bash
php artisan privacy:process-deletions --dry-run   # list what is due
php artisan privacy:process-deletions             # asks for confirmation
```

This can't be undone, so the package does not schedule the command. To run it daily, first check every overdue deletion, because all of them will be carried out, up to 100 in each run. The `--dry-run` list also stops at 100 and says so; `--limit=N` shows more. Then set `scheduling.process_deletions.enabled` to `true`. To run it from your own scheduler, add `--force`.

A model that uses soft deletes can't be deleted by this command, because its data would stay in the database. The deletion is reported as failed and stays scheduled. Plan it with the `anonymize` strategy, or delete the record for good yourself.

## Audit log

Every state change writes a row to `privacy_data_request_logs` (`pending → processing → completed`, plus `auto_processed` for the scheduler). The admin's `DataRequestManager` surfaces this log inline.
