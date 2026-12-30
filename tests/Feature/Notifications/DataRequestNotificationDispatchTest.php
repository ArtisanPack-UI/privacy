<?php

declare( strict_types=1 );

use ArtisanPackUI\Privacy\Livewire\Admin\DataRequestManager;
use ArtisanPackUI\Privacy\Livewire\DataRequestForm;
use ArtisanPackUI\Privacy\Models\DataRequest;
use ArtisanPackUI\Privacy\Notifications\DataRequestProcessing;
use ArtisanPackUI\Privacy\Notifications\DataRequestReceived;
use ArtisanPackUI\Privacy\Notifications\DataRequestRejected;
use ArtisanPackUI\Privacy\Notifications\DataRequestVerificationRequired;
use ArtisanPackUI\Privacy\Services\DataRequestService;
use ArtisanPackUI\Privacy\Services\VerificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Support\TestSubject;

beforeEach( function (): void {
	Schema::create( 'test_subjects', function ( Blueprint $table ): void {
		$table->id();
		$table->string( 'email' )->nullable();
	} );

	Schema::create( 'notifications', function ( Blueprint $table ): void {
		$table->uuid( 'id' )->primary();
		$table->string( 'type' );
		$table->morphs( 'notifiable' );
		$table->text( 'data' );
		$table->timestamp( 'read_at' )->nullable();
		$table->timestamps();
	} );

	Gate::define( 'manage-privacy', fn () => true );

	$this->subject = TestSubject::create( [ 'email' => 'ada@example.test' ] );
} );

afterEach( function (): void {
	Schema::dropIfExists( 'notifications' );
	Schema::dropIfExists( 'test_subjects' );
} );

it( 'sends one verification email per filed request', function ( string $method ): void {
	Notification::fake();

	app( DataRequestService::class )->{$method}( $this->subject );

	Notification::assertSentToTimes( $this->subject, DataRequestVerificationRequired::class, 1 );
	Notification::assertCount( 1 );
} )->with( [ 'createAccessRequest', 'createExportRequest', 'createDeletionRequest', 'createRectificationRequest' ] );

it( 'mails a link that verifies the request and stores it nowhere else', function (): void {
	config()->set( 'artisanpack.privacy.notifications.verification.channels', [ 'mail', 'database' ] );

	$request = app( DataRequestService::class )->createDeletionRequest( $this->subject );

	$messages = app( 'mailer' )->getSymfonyTransport()->messages();
	expect( $messages )->toHaveCount( 1 );

	$mail = $messages[0]->getOriginalMessage();
	expect( $mail->getTo()[0]->getAddress() )->toBe( 'ada@example.test' );
	expect( preg_match( '#https?://\S+/privacy/verify/\w+#', $mail->getTextBody(), $match ) )->toBe( 1 );

	$this->get( $match[0] )->assertOk();
	$this->post( $match[0] )->assertRedirect();
	expect( $request->fresh()->verified_at )->not->toBeNull();

	$stored = DB::table( 'notifications' )->pluck( 'data' )->implode( ' ' );
	expect( $stored )->toContain( '"verification"' )
		->not->toContain( $request->verification_token )
		->not->toContain( 'verify' );
} );

it( 'confirms receipt and processing once the request is verified', function (): void {
	Notification::fake();

	$request  = app( DataRequestService::class )->createDeletionRequest( $this->subject );
	$verifier = app( VerificationService::class );
	$stale    = $request->fresh();

	expect( $verifier->confirm( $request ) )->toBeTrue()
		->and( $verifier->confirm( $stale ) )->toBeFalse();

	Notification::assertSentToTimes( $this->subject, DataRequestReceived::class, 1 );
	Notification::assertSentToTimes( $this->subject, DataRequestProcessing::class, 1 );
} );

it( 'confirms receipt at once when no verification link goes out', function ( array $config ): void {
	Notification::fake();
	config()->set( $config );

	$request = app( DataRequestService::class )->createDeletionRequest( $this->subject );

	Notification::assertSentToTimes( $this->subject, DataRequestReceived::class, 1 );
	Notification::assertNotSentTo( $this->subject, DataRequestVerificationRequired::class );

	app( VerificationService::class )->manuallyVerify( $request, 1 );
	Notification::assertSentToTimes( $this->subject, DataRequestReceived::class, 1 );
} )->with( [
	'verification off'    => [ [ 'artisanpack.privacy.data_requests.require_verification' => false ] ],
	'manual verification' => [ [ 'artisanpack.privacy.data_requests.verification_method' => 'manual' ] ],
	'notification off'    => [ [ 'artisanpack.privacy.notifications.verification.enabled' => false ] ],
] );

it( 'announces processing once when verification is off', function (): void {
	Notification::fake();
	config()->set( 'artisanpack.privacy.data_requests.require_verification', false );

	app( DataRequestService::class )->createAccessRequest( $this->subject );
	$this->artisan( 'privacy:process-requests' )->assertExitCode( 0 );

	Notification::assertSentToTimes( $this->subject, DataRequestProcessing::class, 1 );
} );

it( 'tells the subject about a rejection without the internal note', function ( Closure $reject ): void {
	Notification::fake();

	$request = DataRequest::factory()->create( [
		'requestable_type' => $this->subject->getMorphClass(),
		'requestable_id'   => $this->subject->getKey(),
	] );

	$this->actingAs( $this->subject );
	$reject( $this, $request->id );

	expect( $request->fresh()->admin_notes )->toContain( 'Looks like fraud' );
	Notification::assertSentToTimes( $this->subject, DataRequestRejected::class, 1 );
	Notification::assertSentTo( $this->subject, DataRequestRejected::class, fn ( $sent ): bool => null === $sent->reason );
} )->with( [
	'api'      => [ fn ( $test, int $id ) => $test->postJson( "/api/privacy/admin/data-requests/{$id}/actions", [ 'action' => 'reject', 'note' => 'Looks like fraud' ] )->assertOk() ],
	'livewire' => [ fn ( $test, int $id ) => Livewire::test( DataRequestManager::class )->set( 'note', 'Looks like fraud' )->call( 'reject', $id ) ],
] );

it( 'files the request even when the subject cannot be notified', function (): void {
	Schema::drop( 'notifications' );
	config()->set( 'artisanpack.privacy.notifications.verification.channels', [ 'database' ] );

	$request = app( DataRequestService::class )->createAccessRequest( $this->subject );

	expect( $request->fresh()->status )->toBe( DataRequest::STATUS_PENDING );
} );

it( 'files the request for a subject without the Notifiable trait', function (): void {
	Notification::fake();

	$plain = new class() extends Model {
		public $timestamps = false;

		protected $table = 'test_subjects';

		protected $guarded = [];

		public function getMorphClass(): string
		{
			return 'plain_subject';
		}
	};
	Illuminate\Database\Eloquent\Relations\Relation::morphMap( [ 'plain_subject' => $plain::class ] );
	$plain->save();

	$request = app( DataRequestService::class )->createAccessRequest( $plain );

	expect( $request->exists )->toBeTrue();
	Notification::assertNothingSent();
} );

it( 'sends nothing when the surrounding transaction is rolled back', function (): void {
	Notification::fake();

	DB::beginTransaction();
	app( DataRequestService::class )->createAccessRequest( $this->subject );
	DB::rollBack();

	Notification::assertNothingSent();
} );

it( 'only claims a verification link was sent when one was', function (): void {
	Notification::fake();
	config()->set( 'artisanpack.privacy.data_requests.verification_method', 'manual' );
	$this->actingAs( $this->subject );

	$this->postJson( '/api/privacy/data-requests', [ 'type' => 'access' ] )
		->assertCreated()
		->assertJson( [ 'verification_sent' => false ] );

	Livewire::test( DataRequestForm::class )
		->set( 'type', 'access' )
		->call( 'submit' )
		->assertSet( 'submitted', true )
		->assertSet( 'verificationSent', false );
} );

it( 'states whole days until the deadline in the confirmation of receipt', function (): void {
	$request = DataRequest::factory()->make( [ 'type' => 'access', 'due_at' => now()->addDays( 30 )->subMinute() ] );

	expect( implode( ' ', ( new DataRequestReceived( $request ) )->toMail( $this->subject )->introLines ) )
		->toContain( 'within 30 days' );
} );

it( 'does not claim a link was sent when only the database channel is used', function (): void {
	Notification::fake();
	config()->set( 'artisanpack.privacy.notifications.verification.channels', [ 'database' ] );
	$this->actingAs( $this->subject );

	$this->postJson( '/api/privacy/data-requests', [ 'type' => 'access' ] )
		->assertCreated()
		->assertJson( [ 'verification_sent' => false ] );
} );
