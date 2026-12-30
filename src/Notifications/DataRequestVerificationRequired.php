<?php

/**
 * DataRequestVerificationRequired — sends the subject the verification link.
 *
 * @package    ArtisanPack_UI
 * @subpackage Privacy
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\Privacy\Notifications;

use ArtisanPackUI\Privacy\Services\VerificationService;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The verification link is only part of the mail. It is left out of the array
 * form on purpose, because that is what the `database` channel stores.
 *
 * @since 1.0.0
 */
class DataRequestVerificationRequired extends DataRequestNotification
{
	public function toMail( object $notifiable ): MailMessage
	{
		$url = app( VerificationService::class )->verificationUrl( $this->request ) ?? '#';

		return ( new MailMessage() )
			->subject( __( 'Verify your data request' ) )
			->line( __( 'Confirm that you submitted the :type request (#:id) by visiting the link below.', [
				'type' => $this->request->type,
				'id'   => $this->request->id,
			] ) )
			->action( __( 'Verify Request' ), $url )
			->line( __( 'This link expires in :minutes minutes.', [
				'minutes' => (int) config( 'artisanpack.privacy.verification.token_ttl_minutes', 60 ),
			] ) );
	}

	protected function notificationKey(): string
	{
		return 'verification';
	}
}
