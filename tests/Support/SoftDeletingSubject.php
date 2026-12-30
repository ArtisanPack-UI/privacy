<?php

declare( strict_types=1 );

namespace Tests\Support;

use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Test subject that uses soft deletes.
 *
 * @since 1.1.1
 */
class SoftDeletingSubject extends TestSubject
{
	use SoftDeletes;
}
