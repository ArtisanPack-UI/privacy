<?php

declare( strict_types=1 );

use ArtisanPackUI\Privacy\Models\Consent;
use Illuminate\Support\Facades\Storage;

beforeEach( function (): void {
	$this->disk = Storage::fake( 'local' );

	$this->export = function ( string $path, ?string $expires ): void {
		$this->disk->put( $path, 'personal data' );

		if ( null !== $expires ) {
			$this->disk->put( $path . '.expires', $expires );
		}
	};
} );

it( 'deletes expired exports with their marker and nothing else', function ( array $options ): void {
	$past = now()->subHour()->toIso8601String();

	( $this->export )( 'privacy-exports/old.json', $past );

	( $this->export )( 'privacy-exports/fresh.json', now()->addHour()->toIso8601String() );
	( $this->export )( 'privacy-exports/unmarked.json', null );
	( $this->export )( 'privacy-exports/empty-marker.json', '' );
	( $this->export )( 'privacy-exports/odd-marker.json', 'yesterday' );
	( $this->export )( 'privacy-exports/nested/other.json', $past );
	( $this->export )( 'privacy-exports-other/file.json', $past );
	( $this->export )( 'invoice.pdf', $past );

	$before = $this->disk->allFiles();

	$this->artisan( 'privacy:purge-expired', $options )->assertExitCode( 0 );

	expect( array_values( array_diff( $before, $this->disk->allFiles() ) ) )
		->toBe( [ 'privacy-exports/old.json', 'privacy-exports/old.json.expires' ] );
} )->with( [
	'default' => [ [] ],
	'prune'   => [ [ '--prune' => true ] ],
] );

it( 'only counts on a dry run', function (): void {
	( $this->export )( 'privacy-exports/old.json', now()->subHour()->toIso8601String() );

	$this->artisan( 'privacy:purge-expired', [ '--dry-run' => true ] )
		->expectsOutputToContain( '1 expired export file(s) would be deleted' )
		->assertExitCode( 0 );

	$this->disk->assertExists( 'privacy-exports/old.json' );
} );

it( 'never goes through the root of the disk', function (): void {
	config()->set( 'artisanpack.privacy.export.directory', '/' );
	( $this->export )( 'invoice.pdf', now()->subHour()->toIso8601String() );

	$this->artisan( 'privacy:purge-expired' )->assertExitCode( 0 );

	$this->disk->assertExists( 'invoice.pdf' );
} );

it( 'still purges consents when the export disk is not available', function (): void {
	config()->set( 'artisanpack.privacy.export.disk', 'missing-disk' );
	$consent = Consent::factory()->create( [ 'expires_at' => now()->subDay(), 'withdrawn_at' => null ] );

	$this->artisan( 'privacy:purge-expired' )->assertExitCode( 1 );

	expect( $consent->fresh()->withdrawn_at )->not->toBeNull();
} );

it( 'fails when an expired export could not be deleted', function (): void {
	$disk = Mockery::mock( Illuminate\Contracts\Filesystem\Filesystem::class );
	$disk->shouldReceive( 'files' )->andReturn( [ 'privacy-exports/old.json.expires' ] );
	$disk->shouldReceive( 'get' )->andReturn( now()->subHour()->toIso8601String() );
	$disk->shouldReceive( 'delete' )->andReturnFalse();
	Storage::shouldReceive( 'disk' )->andReturn( $disk );

	$this->artisan( 'privacy:purge-expired' )->assertExitCode( 1 );
} );
