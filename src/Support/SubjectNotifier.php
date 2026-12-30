<?php

/**
 * SubjectNotifier — sends data-request notifications to the data subject.
 *
 * @package    ArtisanPack_UI
 * @subpackage Privacy
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.1.1
 */

declare( strict_types=1 );

namespace ArtisanPackUI\Privacy\Support;

use ArtisanPackUI\Privacy\Models\DataRequest;
use ArtisanPackUI\Privacy\Notifications\DataRequestNotification;
use ArtisanPackUI\Privacy\Notifications\DataRequestVerificationRequired;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Sends notifications without ever failing the request they are about.
 *
 * @since 1.1.1
 */
class SubjectNotifier
{
	/**
	 * Notifies the subject of a request once the current database
	 * transaction (if any) is committed. Problems are logged, not thrown.
	 *
	 * @since 1.1.1
	 *
	 * @param  DataRequest              $request      Request the notification is about.
	 * @param  DataRequestNotification  $notification Notification to send.
	 *
	 * @return void
	 */
	public function send( DataRequest $request, DataRequestNotification $notification ): void
	{
		$request->getConnection()->afterCommit( static function () use ( $request, $notification ): void {
			try {
				$subject = $request->requestable;

				if ( ! $subject instanceof Model || ! method_exists( $subject, 'notify' ) ) {
					Log::warning( 'privacy.data_request.subject_not_notifiable', [
						'request_id'   => $request->getKey(),
						'notification' => $notification::class,
					] );

					return;
				}

				app( Dispatcher::class )->send( $subject, $notification );
			} catch ( Throwable $e ) {
				Log::error( 'privacy.data_request.notification_failed', [
					'request_id'   => $request->getKey(),
					'notification' => $notification::class,
					'error'        => $e->getMessage(),
				] );
			}
		} );
	}

	/**
	 * Returns true when a new request of this subject gets a verification
	 * link: verification is required, is not done by hand, and the subject
	 * can be reached. The `database` and `broadcast` channels don't count,
	 * because the link is left out of what they store and send.
	 *
	 * @since 1.1.1
	 *
	 * @param  DataRequest  $request Request to check.
	 *
	 * @return bool
	 */
	public function sendsVerificationFor( DataRequest $request ): bool
	{
		$subject = $request->requestable;

		return true === (bool) config( 'artisanpack.privacy.data_requests.require_verification', true )
			&& 'manual' !== config( 'artisanpack.privacy.data_requests.verification_method', 'email' )
			&& Route::has( 'privacy.verification.show' )
			&& $subject instanceof Model
			&& method_exists( $subject, 'notify' )
			&& [] !== array_diff( ( new DataRequestVerificationRequired( $request ) )->via( $subject ), [ 'database', 'broadcast' ] );
	}
}
