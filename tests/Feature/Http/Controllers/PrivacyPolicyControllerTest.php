<?php

declare( strict_types=1 );

use ArtisanPackUI\Privacy\Models\PrivacyPolicy;
use ArtisanPackUI\Privacy\Services\PrivacyPolicyGenerator;
use ArtisanPackUI\Privacy\Services\ReconsentService;

it( 'returns 404 when no active policy exists', function (): void {
	$this->get( '/privacy/policy' )->assertNotFound();
} );

it( 'renders the active policy at GET /privacy/policy', function (): void {
	$policy = PrivacyPolicy::factory()->active()->create( [
		'version' => '1.0.0',
		'content' => "# Acme Privacy Policy\n\nWelcome.",
	] );

	$this->get( '/privacy/policy' )
		->assertOk()
		->assertSee( 'Acme Privacy Policy' )
		->assertSee( '1.0.0' );
} );

it( 'renders a specific policy version at GET /privacy/policy/{version}', function (): void {
	PrivacyPolicy::factory()->create( [
		'version'      => '1.0.0',
		'content'      => '# Version One',
		'published_at' => now()->subWeek(),
	] );
	PrivacyPolicy::factory()->active()->create( [
		'version' => '1.1.0',
		'content' => '# Version Two',
	] );

	$this->get( '/privacy/policy/1.0.0' )
		->assertOk()
		->assertSee( 'Version One' );
} );

it( 'returns 404 for unknown policy versions', function (): void {
	PrivacyPolicy::factory()->active()->create( [ 'version' => '1.0.0' ] );

	$this->get( '/privacy/policy/9.9.9' )->assertNotFound();
} );

it( 'prefers the regulation-specific policy when requested', function (): void {
	PrivacyPolicy::factory()->active()->create( [
		'regulation' => null,
		'content'    => '# General',
	] );
	PrivacyPolicy::factory()->active()->create( [
		'regulation' => 'gdpr',
		'content'    => '# GDPR Specific',
	] );

	$this->get( '/privacy/policy?regulation=gdpr' )
		->assertOk()
		->assertSee( 'GDPR Specific' );
} );

it( 'answers for an unpublished version exactly as it does for a missing one', function ( mixed $publishedAt ): void {
	PrivacyPolicy::factory()->create( [
		'version'      => '2.0.0',
		'content'      => '# Unreleased wording',
		'active'       => false,
		'published_at' => $publishedAt,
	] );

	$draft   = $this->getJson( '/privacy/policy/2.0.0' )->assertNotFound()->json( 'message' );
	$missing = $this->getJson( '/privacy/policy/9.9.9' )->assertNotFound()->json( 'message' );

	expect( str_replace( '2.0.0', '9.9.9', $draft ) )->toBe( $missing );

	$this->get( '/privacy/policy/2.0.0?locale=fr' )
		->assertNotFound()
		->assertDontSee( 'Unreleased wording' );
} )->with( [
	'never published' => [ null ],
	'dated ahead'     => [ fn () => now()->addDay() ],
] );

it( 'does not serve a draft created by the policy generator', function (): void {
	$draft = app( PrivacyPolicyGenerator::class )->generate( [ 'version' => '3.0.0' ] );

	$this->get( '/privacy/policy/' . $draft->version )->assertNotFound();

	$draft->publish();

	$this->get( '/privacy/policy/' . $draft->version )->assertOk();
} );

it( 'serves the published translation when the requested locale is still a draft', function (): void {
	PrivacyPolicy::factory()->active()->create( [
		'version' => '1.0.0',
		'content' => '# English text',
	] );
	PrivacyPolicy::factory()->create( [
		'version' => '1.0.0',
		'locale'  => 'fr',
		'content' => '# Brouillon',
	] );

	$this->get( '/privacy/policy/1.0.0?locale=fr' )
		->assertOk()
		->assertSee( 'English text' )
		->assertDontSee( 'Brouillon' );
} );

it( 'leaves post-dated versions out of the history and the locale list', function (): void {
	PrivacyPolicy::factory()->create( [ 'version' => '1.0.0', 'published_at' => now()->subWeek() ] );
	PrivacyPolicy::factory()->active()->create( [ 'version' => '1.1.0' ] );
	PrivacyPolicy::factory()->create( [ 'version' => '7.7.7', 'published_at' => now()->addWeek() ] );
	PrivacyPolicy::factory()->create( [ 'version' => '7.7.7', 'locale' => 'fr', 'published_at' => now()->addWeek() ] );

	$response = $this->get( '/privacy/policy' )->assertOk()->assertSee( '1.0.0' )->assertDontSee( '7.7.7' );

	expect( $response->viewData( 'availableLocales' ) )->toBe( [ 'en' ] );
} );

it( 'keeps showing an active policy that has no publication date', function (): void {
	PrivacyPolicy::factory()->create( [
		'content'      => '# Set live by hand',
		'active'       => true,
		'published_at' => null,
	] );

	$this->get( '/privacy/policy' )->assertOk()->assertSee( 'Set live by hand' );
} );

it( 'prefers the policy in force over an active one dated ahead', function (): void {
	PrivacyPolicy::factory()->active()->create( [ 'version' => '1.0.0', 'content' => '# In force' ] );
	PrivacyPolicy::factory()->create( [
		'version'      => '2.0.0',
		'content'      => '# Next year',
		'active'       => true,
		'published_at' => now()->addYear(),
	] );

	$this->get( '/privacy/policy' )->assertOk()->assertSee( 'In force' )->assertDontSee( 'Next year' );

	expect( app( ReconsentService::class )->currentPolicy()?->version )->toBe( '1.0.0' );
} );
