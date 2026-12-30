<?php

/**
 * ProcessDataExportJob — queues the data-export-to-file flow.
 *
 * Extracts the inline export processing previously embedded in
 * `ProcessDataRequests::processRequest()` so very large exports do not
 * block the scheduler loop and can fail / retry independently.
 *
 * @package    ArtisanPack_UI
 * @subpackage Privacy
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\Privacy\Jobs;

use ArtisanPackUI\Privacy\Models\DataRequest;
use ArtisanPackUI\Privacy\Models\DataRequestLog;
use ArtisanPackUI\Privacy\Notifications\DataRequestCompleted;
use ArtisanPackUI\Privacy\Notifications\DataRequestProcessing;
use ArtisanPackUI\Privacy\Services\DataExportService;
use ArtisanPackUI\Privacy\Support\SubjectNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes a single data subject request end-to-end on the queue.
 *
 * @since 1.0.0
 */
class ProcessDataExportJob implements ShouldQueue
{
	use Dispatchable;
	use InteractsWithQueue;
	use Queueable;
	use SerializesModels;

	/**
	 * Data-request primary key to process.
	 *
	 * @var int
	 */
	public int $requestId;

	/**
	 * Whether the job leaves the request alone when an admin has taken it
	 * over, or when it is not verified. Set by `privacy:process-requests`.
	 *
	 * Has a default so jobs queued before 1.1.1 still unserialize.
	 *
	 * @since 1.1.1
	 *
	 * @var bool
	 */
	public bool $automatic = false;

	/**
	 * @param int  $requestId Data-request primary key to process.
	 * @param bool $automatic Whether no person asked for this run.
	 */
	public function __construct( int $requestId, bool $automatic = false )
	{
		$this->requestId = $requestId;
		$this->automatic = $automatic;
	}

	/**
	 * Run the export, mark the request completed, write the audit log, and
	 * notify the subject.
	 *
	 * Requests that are finished, or of a type that needs an admin, are left
	 * alone.
	 *
	 * @since 1.0.0
	 *
	 * @param  DataExportService       $exporter      Export service used for export requests.
	 * @param  NotificationDispatcher  $notifications Notification dispatcher for completion emails.
	 *
	 * @return void
	 */
	public function handle( DataExportService $exporter, NotificationDispatcher $notifications ): void
	{
		$request = $this->start();

		if ( null === $request ) {
			return;
		}

		$subject = $request->requestable;

		// Refuse to silently complete a request whose subject is gone — the
		// audit log would say "fulfilled" while no data was actually
		// delivered. Reject it explicitly so an admin sees the dangling row.
		if ( ! $subject instanceof Model ) {
			$this->finish(
				$request,
				[
					'status'      => DataRequest::STATUS_REJECTED,
					'admin_notes' => __( 'Subject record could not be resolved (deleted or stale morph reference); request rejected without processing.' ),
				],
				[
					'action'      => 'auto_rejected',
					'description' => sprintf( 'Auto-rejected %s request — subject record missing', $request->type ),
					'metadata'    => [
						'requestable_type' => $request->requestable_type,
						'requestable_id'   => $request->requestable_id,
					],
				],
			);

			return;
		}

		$downloadUrl = null;
		$metadata    = [];
		$attributes  = [
			'status'       => DataRequest::STATUS_COMPLETED,
			'completed_at' => Carbon::now(),
		];

		if ( DataRequest::TYPE_EXPORT === $request->type ) {
			$format = (string) config( 'artisanpack.privacy.data_requests.export_format', 'json' );
			$result = $exporter->exportToFile( $subject, $format );

			$downloadUrl = $result['url'] ?? null;
			$metadata    = [
				'export_path' => $result['path'] ?? null,
				'expires_at'  => $result['expires_at'] ?? null,
			];

			$attributes['data'] = array_merge( is_array( $request->data ) ? $request->data : [], [
				'download_url'      => $downloadUrl,
				'export_path'       => $metadata['export_path'],
				'export_expires_at' => $metadata['expires_at'],
			] );
		}

		$finished = $this->finish( $request, $attributes, [
			'action'      => 'auto_processed',
			'description' => sprintf( 'Auto-processed %s request', $request->type ),
			'metadata'    => $metadata,
		] );

		if ( ! $finished ) {
			// Someone else finished or took over the request meanwhile, so
			// this copy of the data must not be left behind.
			if ( isset( $metadata['export_path'] ) ) {
				$exporter->deleteExport( $metadata['export_path'] );
			}

			return;
		}

		if ( ! method_exists( $subject, 'notify' ) ) {
			return;
		}

		try {
			$notifications->send( $subject, new DataRequestCompleted( $request, $downloadUrl ) );
		} catch ( Throwable $e ) {
			// The request is complete and the file is offered on the privacy
			// dashboard, so a mail problem must not fail the job.
			Log::error( 'privacy.data_request.completed_notification_failed', [
				'request_id' => $request->getKey(),
				'error'      => $e->getMessage(),
			] );
		}
	}

	/**
	 * Loads the request and moves it to `processing`.
	 *
	 * @since 1.1.1
	 *
	 * @return DataRequest|null Null when the request must not be processed.
	 */
	protected function start(): ?DataRequest
	{
		return ( new DataRequest() )->getConnection()->transaction( function (): ?DataRequest {
			$request = DataRequest::query()->lockForUpdate()->find( $this->requestId );

			if ( null === $request || ! $this->mayProcess( $request ) ) {
				return null;
			}

			if ( DataRequest::STATUS_PENDING === $request->status ) {
				$request->update( [ 'status' => DataRequest::STATUS_PROCESSING ] );

				// Lets the next run of the command retry when this one fails.
				$request->queueForAutoProcessing();

				app( SubjectNotifier::class )->send( $request, new DataRequestProcessing( $request ) );
			}

			return $request;
		} );
	}

	/**
	 * Writes the outcome, unless the request changed hands since
	 * {@see start()}. The row lock means that only one of two concurrent jobs
	 * can finish a request.
	 *
	 * @since 1.1.1
	 *
	 * @param  DataRequest           $request    Request being processed.
	 * @param  array<string, mixed>  $attributes Attributes to save.
	 * @param  array<string, mixed>  $log        Audit-log entry to write.
	 *
	 * @return bool True when the outcome was written.
	 */
	protected function finish( DataRequest $request, array $attributes, array $log ): bool
	{
		return $request->getConnection()->transaction( function () use ( $request, $attributes, $log ): bool {
			$current = DataRequest::query()->lockForUpdate()->find( $request->getKey() );

			if ( null === $current || ! $this->mayProcess( $current ) ) {
				return false;
			}

			$request->update( $attributes );

			DataRequestLog::query()->create( array_merge( [ 'data_request_id' => $request->getKey() ], $log ) );

			return true;
		} );
	}

	/**
	 * Returns true when this job is allowed to process the request.
	 *
	 * @since 1.1.1
	 *
	 * @param  DataRequest  $request Request, freshly loaded.
	 *
	 * @return bool
	 */
	protected function mayProcess( DataRequest $request ): bool
	{
		if ( ! in_array( $request->type, DataRequest::AUTO_PROCESSABLE_TYPES, true ) ) {
			return false;
		}

		if ( ! in_array( $request->status, [ DataRequest::STATUS_PENDING, DataRequest::STATUS_PROCESSING ], true ) ) {
			return false;
		}

		if ( ! $this->automatic ) {
			return true;
		}

		if ( null === $request->verified_at
			&& true === (bool) config( 'artisanpack.privacy.data_requests.require_verification', true ) ) {
			return false;
		}

		return ! $request->isHandledByAdmin();
	}
}
