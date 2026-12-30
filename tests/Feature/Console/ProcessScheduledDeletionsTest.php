<?php

declare( strict_types=1 );

use ArtisanPackUI\Privacy\Models\ScheduledDeletion;
use ArtisanPackUI\Privacy\PrivacyServiceProvider;
use ArtisanPackUI\Privacy\Services\DataDeletionService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SoftDeletingSubject;
use Tests\Support\TestSubject;

const PROCESS_DELETIONS = 'privacy:process-deletions';

beforeEach( function (): void {
	Schema::create( 'test_subjects', function ( Blueprint $table ): void {
		$table->id();
		$table->string( 'email' )->nullable();
		$table->string( 'colour' )->nullable();
	} );

	$this->subject = TestSubject::create( [ 'email' => 'ada@example.test' ] );

	$this->plan = fn ( int $days, string $strategy = 'delete' ): ScheduledDeletion => app( DataDeletionService::class )
		->scheduleForDeletion( $this->subject, $days, [ 'strategy' => $strategy ] );
} );

afterEach( function (): void {
	Schema::dropIfExists( 'test_subjects' );
} );

function scheduledCommands(): string
{
	return collect( app( Schedule::class )->events() )->pluck( 'command' )->implode( "\n" );
}

it( 'carries out due deletions and leaves later ones alone', function (): void {
	$due   = ( $this->plan )( -1 );
	$other = TestSubject::create( [ 'email' => 'grace@example.test' ] );
	$later = app( DataDeletionService::class )->scheduleForDeletion( $other, 5, [ 'strategy' => 'delete' ] );

	$this->artisan( PROCESS_DELETIONS, [ '--force' => true ] )->assertExitCode( 0 );

	expect( TestSubject::query()->pluck( 'id' )->all() )->toBe( [ $other->id ] );
	expect( $due->fresh()->processed_at )->not->toBeNull();
	expect( $later->fresh()->isPending() )->toBeTrue();
} );

it( 'anonymizes when that is the planned strategy', function (): void {
	( $this->plan )( -1, 'anonymize' );

	$this->artisan( PROCESS_DELETIONS, [ '--force' => true ] )->assertExitCode( 0 );

	expect( $this->subject->fresh()->email )->not->toBe( 'ada@example.test' );
} );

it( 'changes nothing on a dry run', function (): void {
	$row = ( $this->plan )( -1 );

	$this->artisan( PROCESS_DELETIONS, [ '--dry-run' => true, '--force' => true ] )
		->expectsOutputToContain( "test_subject#{$this->subject->id}" )
		->assertExitCode( 0 );

	expect( $this->subject->fresh() )->not->toBeNull();
	expect( $row->fresh()->isPending() )->toBeTrue();
} );

it( 'changes nothing without a confirmation', function (): void {
	( $this->plan )( -1 );

	$this->artisan( PROCESS_DELETIONS )
		->expectsConfirmation( 'Delete or anonymize these records? This cannot be undone.', 'no' )
		->assertExitCode( 1 );

	expect( $this->subject->fresh() )->not->toBeNull();
} );

it( 'changes nothing when nobody can confirm', function (): void {
	( $this->plan )( -1 );

	expect( $this->withoutMockingConsoleOutput()->artisan( PROCESS_DELETIONS, [ '--no-interaction' => true ] ) )->toBe( 1 );

	expect( $this->subject->fresh() )->not->toBeNull();
} );

it( 'spares a person who cancelled while an earlier plan was still open', function (): void {
	$first = ( $this->plan )( -1 );
	( $this->plan )( -1 );
	app( DataDeletionService::class )->cancelScheduledDeletion( $this->subject );

	$this->artisan( PROCESS_DELETIONS, [ '--force' => true ] )
		->expectsOutputToContain( "#{$first->id}" )
		->assertExitCode( 0 );

	expect( $this->subject->fresh() )->not->toBeNull();
	expect( $first->fresh()->isPending() )->toBeTrue();
} );

it( 'keeps a deletion open when it failed or changed nothing', function ( string $strategy ): void {
	$this->subject->update( [ 'email' => null, 'colour' => 'green' ] );
	$row = ( $this->plan )( -1, $strategy );

	$this->artisan( PROCESS_DELETIONS, [ '--force' => true ] )->assertExitCode( 1 );

	expect( $row->fresh()->isPending() )->toBeTrue();
} )->with( [ 'anonymize', 'shred' ] );

it( 'closes a deletion whose record is already gone', function (): void {
	$row = ( $this->plan )( -1 );
	$this->subject->delete();

	$this->artisan( PROCESS_DELETIONS, [ '--force' => true ] )->assertExitCode( 0 );

	expect( $row->fresh()->processed_at )->not->toBeNull();
} );

it( 'is not scheduled unless the application opts in', function (): void {
	expect( scheduledCommands() )->toContain( 'privacy:purge-expired' )
		->not->toContain( PROCESS_DELETIONS );

	config()->set( 'artisanpack.privacy.scheduling.process_deletions.enabled', true );
	( new PrivacyServiceProvider( $this->app ) )->boot();

	expect( scheduledCommands() )->toContain( PROCESS_DELETIONS . ' --force' );
} );

it( 'says when the list is not complete', function (): void {
	( $this->plan )( -2 );
	( $this->plan )( -1 );

	$this->artisan( PROCESS_DELETIONS, [ '--dry-run' => true, '--limit' => 1 ] )
		->expectsOutputToContain( 'This is 1 of the 2 deletions that are due.' )
		->assertExitCode( 0 );
} );

it( 'reaches a newer deletion when an older one keeps failing', function (): void {
	( $this->plan )( -2, 'shred' );
	$this->travel( 1 )->minutes();
	$other = TestSubject::create( [ 'email' => 'grace@example.test' ] );
	$newer = app( DataDeletionService::class )->scheduleForDeletion( $other, -1, [ 'strategy' => 'delete' ] );
	$this->travel( 1 )->minutes();

	$this->artisan( PROCESS_DELETIONS, [ '--force' => true, '--limit' => 1 ] )->assertExitCode( 1 );
	$this->artisan( PROCESS_DELETIONS, [ '--force' => true, '--limit' => 1 ] )->assertExitCode( 0 );

	expect( $newer->fresh()->processed_at )->not->toBeNull();
} );

it( 'does not take a soft-deleted record for one that is gone', function ( string $strategy, int $exitCode ): void {
	Relation::morphMap( [ 'soft_deleting_subject' => SoftDeletingSubject::class ] );
	Schema::table( 'test_subjects', fn ( Blueprint $table ) => $table->softDeletes() );
	$subject = SoftDeletingSubject::create( [ 'email' => 'ada@example.test' ] );
	$row     = app( DataDeletionService::class )->scheduleForDeletion( $subject, -1, [ 'strategy' => $strategy ] );
	$subject->delete();

	$this->artisan( PROCESS_DELETIONS, [ '--force' => true ] )->assertExitCode( $exitCode );

	$anonymized = 0 === $exitCode;
	expect( 'ada@example.test' !== SoftDeletingSubject::withTrashed()->find( $subject->id )->email )->toBe( $anonymized );
	expect( $row->fresh()->isPending() )->toBe( ! $anonymized );
} )->with( [
	'anonymize' => [ 'anonymize', 0 ],
	'delete'    => [ 'delete', 1 ],
] );
