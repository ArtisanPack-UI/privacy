<?php

declare( strict_types=1 );

use ArtisanPackUI\Privacy\Jobs\ProcessDataExportJob;
use ArtisanPackUI\Privacy\Livewire\PrivacyDashboard;
use ArtisanPackUI\Privacy\Models\DataRequest;
use ArtisanPackUI\Privacy\Models\DataRequestLog;
use ArtisanPackUI\Privacy\Notifications\DataRequestCompleted;
use ArtisanPackUI\Privacy\Services\DataExportService;
use ArtisanPackUI\Privacy\Services\DataRequestService;
use ArtisanPackUI\Privacy\Services\VerificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\TestSubject;

beforeEach( function (): void {
	Schema::create( 'test_subjects', function ( Blueprint $table ): void {
		$table->id();
		$table->string( 'name' )->nullable();
		$table->string( 'email' )->nullable();
	} );

	Storage::fake( 'local' );
	Notification::fake();

	$this->subject = TestSubject::create( [ 'email' => 'ada@example.test' ] );
} );

afterEach( function (): void {
	Schema::dropIfExists( 'test_subjects' );
} );

function fileVerifiedRequest( Model $subject, string $type = 'Export' ): DataRequest
{
	$request = app( DataRequestService::class )->{"create{$type}Request"}( $subject );

	expect( app( VerificationService::class )->confirm( $request, 'email' ) )->toBeTrue();

	return $request;
}

it( 'fulfils a verified export request and offers the file to the subject', function (): void {
	$request = fileVerifiedRequest( $this->subject );

	$this->artisan( 'privacy:process-requests' )->assertExitCode( 0 );

	$request->refresh();
	expect( $request->status )->toBe( DataRequest::STATUS_COMPLETED );
	expect( $request->data['download_url'] )->toContain( 'signature=' );
	Storage::disk( 'local' )->assertExists( $request->data['export_path'] );

	Notification::assertSentToTimes( $this->subject, DataRequestCompleted::class, 1 );

	$this->actingAs( $this->subject );

	$url = $this->getJson( '/api/privacy/data-requests' )->assertOk()->json( 'requests.0.download_url' );
	$this->get( $url )->assertOk();

	expect( Livewire::test( PrivacyDashboard::class )->instance()->downloadUrlFor( $request ) )->not->toBeNull();
} );

it( 'fulfils a verified access request', function (): void {
	$request = fileVerifiedRequest( $this->subject, 'Access' );

	$this->artisan( 'privacy:process-requests' )->assertExitCode( 0 );

	expect( $request->fresh()->status )->toBe( DataRequest::STATUS_COMPLETED );
} );

it( 'fulfils requests filed while verification is switched off', function (): void {
	config()->set( 'artisanpack.privacy.data_requests.require_verification', false );

	$export = app( DataRequestService::class )->createExportRequest( $this->subject );
	$access = app( DataRequestService::class )->createAccessRequest( $this->subject );

	$this->artisan( 'privacy:process-requests' )->assertExitCode( 0 );

	expect( $export->fresh()->status )->toBe( DataRequest::STATUS_COMPLETED );
	expect( $access->fresh()->status )->toBe( DataRequest::STATUS_COMPLETED );
} );

it( 'signs a new link while the file is kept and drops it once the file expired', function (): void {
	$request = fileVerifiedRequest( $this->subject );
	$this->artisan( 'privacy:process-requests' );
	$this->actingAs( $this->subject );

	$first = $request->fresh()->data['download_url'];

	$this->travel( 90 )->minutes();
	$this->get( $first )->assertForbidden();

	$url = $this->getJson( '/api/privacy/data-requests' )->json( 'requests.0.download_url' );
	$this->get( $url )->assertOk();

	$this->travel( 2 )->days();
	expect( $this->getJson( '/api/privacy/data-requests' )->json( 'requests.0.download_url' ) )->toBeNull();
	expect( app( DataExportService::class )->downloadUrlFor( $request->fresh() ) )->toBeNull();
} );

it( 'offers no link when the file is already gone', function (): void {
	$request = fileVerifiedRequest( $this->subject );
	$this->artisan( 'privacy:process-requests' );

	Storage::disk( 'local' )->delete( $request->fresh()->data['export_path'] );

	expect( app( DataExportService::class )->downloadUrlFor( $request->fresh() ) )->toBeNull();
} );

it( 'does not show the download link to admins', function (): void {
	Gate::define( 'manage-privacy', fn () => true );

	$request = fileVerifiedRequest( $this->subject );
	$this->artisan( 'privacy:process-requests' );

	$this->actingAs( $this->subject )
		->getJson( "/api/privacy/admin/data-requests/{$request->id}" )
		->assertOk()
		->assertJsonMissingPath( 'data.data.download_url' );
} );

it( 'leaves requests alone that an admin approved or rejected', function ( string $action, string $status ): void {
	Gate::define( 'manage-privacy', fn () => true );

	$request = fileVerifiedRequest( $this->subject );

	$this->actingAs( $this->subject )
		->postJson( "/api/privacy/admin/data-requests/{$request->id}/actions", [ 'action' => $action ] )
		->assertOk();

	// Admins with a non-numeric id leave `processed_by` empty.
	$request->fresh()->forceFill( [ 'processed_by' => null ] )->save();

	$this->artisan( 'privacy:process-requests' )->assertExitCode( 0 );
	$this->artisan( 'privacy:process-requests', [ '--include-stuck' => true ] )->assertExitCode( 0 );

	expect( $request->fresh()->status )->toBe( $status );
	Notification::assertNotSentTo( $this->subject, DataRequestCompleted::class );
} )->with( [
	[ 'approve', DataRequest::STATUS_PROCESSING ],
	[ 'reject', DataRequest::STATUS_REJECTED ],
] );

it( 'drops a queued job when an admin took the request over in the meantime', function (): void {
	$request = fileVerifiedRequest( $this->subject );
	$request->update( [ 'processed_by' => 7 ] );

	ProcessDataExportJob::dispatchSync( $request->id, true );

	expect( $request->fresh()->status )->toBe( DataRequest::STATUS_PROCESSING );
} );

it( 'does not process a request twice', function (): void {
	$request = fileVerifiedRequest( $this->subject );

	ProcessDataExportJob::dispatchSync( $request->id, true );
	ProcessDataExportJob::dispatchSync( $request->id, true );
	ProcessDataExportJob::dispatchSync( $request->id );

	Notification::assertSentToTimes( $this->subject, DataRequestCompleted::class, 1 );
	expect( DataRequestLog::query()->where( 'action', 'auto_processed' )->count() )->toBe( 1 );
	expect( Storage::disk( 'local' )->allFiles() )->toHaveCount( 2 );
} );

it( 'discards the export when the request is rejected while it is being built', function (): void {
	$request = fileVerifiedRequest( $this->subject );

	Event::listen(
		ArtisanPackUI\Privacy\Events\DataExportCollecting::class,
		fn () => DataRequest::query()->whereKey( $request->id )->update( [ 'status' => DataRequest::STATUS_REJECTED ] ),
	);

	ProcessDataExportJob::dispatchSync( $request->id, true );

	expect( $request->fresh()->status )->toBe( DataRequest::STATUS_REJECTED );
	expect( Storage::disk( 'local' )->allFiles() )->toBe( [] );
	Notification::assertNotSentTo( $this->subject, DataRequestCompleted::class );
} );

it( 'retries a request whose first run failed', function (): void {
	$request = fileVerifiedRequest( $this->subject );
	config()->set( 'artisanpack.privacy.data_requests.export_format', 'nope' );

	$this->artisan( 'privacy:process-requests' )->assertExitCode( 1 );
	expect( $request->fresh()->status )->toBe( DataRequest::STATUS_PROCESSING );

	config()->set( 'artisanpack.privacy.data_requests.export_format', 'json' );
	$this->artisan( 'privacy:process-requests' )->assertExitCode( 0 );
	expect( $request->fresh()->status )->toBe( DataRequest::STATUS_COMPLETED );
} );

it( 'never processes deletion or rectification requests', function ( string $type ): void {
	config()->set( 'artisanpack.privacy.data_requests.auto_process.deletion', true );
	config()->set( 'artisanpack.privacy.data_requests.auto_process.rectification', true );

	$request = fileVerifiedRequest( $this->subject, $type );

	$this->artisan( 'privacy:process-requests', [ '--include-stuck' => true ] )->assertExitCode( 0 );
	ProcessDataExportJob::dispatchSync( $request->id );

	expect( $request->fresh()->status )->toBe( DataRequest::STATUS_PROCESSING );
} )->with( [ 'Deletion', 'Rectification' ] );

it( 'reports requests stuck since before 1.1.1 and processes them only on request', function (): void {
	$stuck = DataRequest::factory()->create( [
		'requestable_type' => $this->subject->getMorphClass(),
		'requestable_id'   => $this->subject->getKey(),
		'type'             => DataRequest::TYPE_ACCESS,
		'status'           => DataRequest::STATUS_PROCESSING,
		'verified_at'      => now()->subMonths( 6 ),
	] );

	$this->artisan( 'privacy:process-requests' )
		->expectsOutputToContain( '1 request from before version 1.1.1' )
		->assertExitCode( 0 );

	expect( $stuck->fresh()->status )->toBe( DataRequest::STATUS_PROCESSING );
	Notification::assertNothingSent();

	$this->artisan( 'privacy:process-requests', [ '--include-stuck' => true ] )->assertExitCode( 0 );
	expect( $stuck->fresh()->status )->toBe( DataRequest::STATUS_COMPLETED );
} );

it( 'can run jobs that were queued before 1.1.1', function (): void {
	$class = ProcessDataExportJob::class;
	$job   = unserialize( sprintf( 'O:%d:"%s":1:{s:9:"requestId";i:1;}', strlen( $class ), $class ) );

	expect( $job->requestId )->toBe( 1 )
		->and( $job->automatic )->toBeFalse();
} );

it( 'hands the work to the queue when one is configured', function (): void {
	config()->set( 'queue.default', 'database' );
	Queue::fake();

	fileVerifiedRequest( $this->subject );
	$this->artisan( 'privacy:process-requests' )->assertExitCode( 0 );

	Queue::assertPushed( ProcessDataExportJob::class, fn ( ProcessDataExportJob $job ): bool => $job->automatic );
} );
