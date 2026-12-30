<?php

/**
 * ProcessScheduledDeletions — `privacy:process-deletions` Artisan command.
 *
 * Carries out the deletions planned with
 * `DataDeletionService::scheduleForDeletion()` whose grace period is over.
 * This can't be undone, so the package never schedules the command unless
 * `artisanpack.privacy.scheduling.process_deletions.enabled` is true.
 *
 * @package    ArtisanPack_UI
 * @subpackage Privacy
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.1.1
 */

declare( strict_types=1 );

namespace ArtisanPackUI\Privacy\Console\Commands;

use ArtisanPackUI\Privacy\Models\ScheduledDeletion;
use ArtisanPackUI\Privacy\Services\DataDeletionService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Processes due rows of the `privacy_scheduled_deletions` table.
 *
 * @since 1.1.1
 */
class ProcessScheduledDeletions extends Command
{
	/**
	 * The console command signature.
	 *
	 * @since 1.1.1
	 *
	 * @var string
	 */
	protected $signature = 'privacy:process-deletions
		{--dry-run : List the due deletions without changing anything.}
		{--force : Do not ask for confirmation. Needed when no one can answer, such as in a scheduled run.}
		{--limit=100 : Maximum number of deletions to process in one run.}';

	/**
	 * The console command description.
	 *
	 * @since 1.1.1
	 *
	 * @var string
	 */
	protected $description = 'Delete or anonymize the people whose scheduled deletion is due. This cannot be undone.';

	/**
	 * Executes the command.
	 *
	 * @since 1.1.1
	 *
	 * @param  DataDeletionService  $deletions Deletion service.
	 *
	 * @return int
	 */
	public function handle( DataDeletionService $deletions ): int
	{
		$this->reportCancelled();

		$total = $this->dueRows()->count();

		// A row that fails is touched, so it goes to the back of the line and
		// can't keep newer rows out of every run.
		$rows = $this->dueRows()
			->orderBy( 'updated_at' )
			->orderBy( 'id' )
			->limit( max( 1, (int) $this->option( 'limit' ) ) )
			->get();

		if ( $rows->isEmpty() ) {
			$this->info( __( 'No scheduled deletions are due.' ) );

			return self::SUCCESS;
		}

		$this->table(
			[ __( 'ID' ), __( 'Record' ), __( 'Strategy' ), __( 'Due since' ) ],
			$rows->map( static fn ( ScheduledDeletion $row ): array => [
				$row->id,
				"{$row->deletable_type}#{$row->deletable_id}",
				$row->strategy,
				$row->scheduled_for->toDateTimeString(),
			] )->all(),
		);

		if ( $total > $rows->count() ) {
			$this->warn( __( 'This is :shown of the :total deletions that are due. Use --limit=:total to include them all.', [
				'shown' => $rows->count(),
				'total' => $total,
			] ) );
		}

		if ( $this->option( 'dry-run' ) ) {
			$this->info( __( 'Dry run: nothing was changed.' ) );

			return self::SUCCESS;
		}

		if ( ! $this->option( 'force' )
			&& ! $this->confirm( __( 'Delete or anonymize these records? This cannot be undone.' ), false ) ) {
			$this->comment( __( 'Nothing was changed. Use --force to run without confirmation.' ) );

			return self::FAILURE;
		}

		$failed = 0;

		foreach ( $rows as $row ) {
			try {
				$this->process( $row, $deletions );
			} catch ( Throwable $e ) {
				++$failed;

				ScheduledDeletion::query()->whereKey( $row->getKey() )->touch();

				Log::error( 'privacy:process-deletions failed', [
					'scheduled_deletion_id' => $row->id,
					'error'                 => $e->getMessage(),
				] );

				$this->warn( __( 'Deletion #:id failed and stays scheduled: :error', [ 'id' => $row->id, 'error' => $e->getMessage() ] ) );
			}
		}

		return $failed > 0 ? self::FAILURE : self::SUCCESS;
	}

	/**
	 * Processes one row. The row is locked and read again first, because it
	 * may have been cancelled or processed since the list was made. The other
	 * open rows of the same record are locked too, because cancelling one of
	 * those holds back this one.
	 *
	 * @since 1.1.1
	 *
	 * @param  ScheduledDeletion    $row       Row to process.
	 * @param  DataDeletionService  $deletions Deletion service.
	 *
	 * @throws RuntimeException When the data would stay or nothing changed. The row stays pending.
	 *
	 * @return void
	 */
	protected function process( ScheduledDeletion $row, DataDeletionService $deletions ): void
	{
		$message = $row->getConnection()->transaction( function () use ( $row, $deletions ): string {
			ScheduledDeletion::query()
				->pending()
				->where( 'deletable_type', $row->deletable_type )
				->where( 'deletable_id', $row->deletable_id )
				->orderBy( 'id' )
				->lockForUpdate()
				->get( [ 'id' ] );

			$current = $this->dueRows()->whereKey( $row->getKey() )->lockForUpdate()->first();

			if ( ! $current instanceof ScheduledDeletion ) {
				return __( 'Deletion #:id was cancelled or processed in the meantime.', [ 'id' => $row->id ] );
			}

			$subject = $current->resolveSubject();

			if ( DataDeletionService::STRATEGY_DELETE === $current->strategy
				&& $subject instanceof Model
				&& in_array( SoftDeletes::class, class_uses_recursive( $subject ), true ) ) {
				throw new RuntimeException( __( 'this record uses soft deletes, so its data would stay in the database. Anonymize it, or delete it for good yourself.' ) );
			}

			if ( $deletions->processScheduled( $current ) ) {
				return __( 'Deletion #:id is done.', [ 'id' => $row->id ] );
			}

			if ( ! $subject instanceof Model ) {
				return __( 'Deletion #:id is closed: the record no longer exists.', [ 'id' => $row->id ] );
			}

			// Rolls back `processed_at`, so the row is not taken for done.
			throw new RuntimeException( __( 'no personal data was changed.' ) );
		} );

		$this->line( $message );
	}

	/**
	 * Rows that are due, except those of someone who cancelled afterwards.
	 *
	 * `cancelScheduledDeletion()` only cancels the latest row, so an earlier
	 * row for the same record can still be open.
	 *
	 * @since 1.1.1
	 *
	 * @return Builder
	 */
	protected function dueRows(): Builder
	{
		return ScheduledDeletion::query()->due()->whereNotExists( $this->laterCancellation( ... ) );
	}

	/**
	 * Reports due rows that are held back by {@see dueRows()}.
	 *
	 * @since 1.1.1
	 *
	 * @return void
	 */
	protected function reportCancelled(): void
	{
		$ids = ScheduledDeletion::query()->due()
			->whereExists( $this->laterCancellation( ... ) )
			->orderBy( 'id' )
			->pluck( 'id' );

		if ( $ids->isNotEmpty() ) {
			$this->warn( __( 'Skipped, because a deletion of the same record was cancelled later: :ids. Check these by hand.', [
				'ids' => $ids->map( static fn ( int $id ): string => "#{$id}" )->implode( ', ' ),
			] ) );
		}
	}

	/**
	 * Subquery: a cancellation for the same record, made after the row was created.
	 *
	 * @since 1.1.1
	 *
	 * @param  QueryBuilder  $query Subquery builder.
	 *
	 * @return void
	 */
	protected function laterCancellation( QueryBuilder $query ): void
	{
		$table = ( new ScheduledDeletion() )->getTable();

		$query->selectRaw( '1' )
			->from( $table, 'cancelled' )
			->whereColumn( 'cancelled.deletable_type', "{$table}.deletable_type" )
			->whereColumn( 'cancelled.deletable_id', "{$table}.deletable_id" )
			->whereColumn( 'cancelled.cancelled_at', '>=', "{$table}.created_at" );
	}
}
