<?php

declare(strict_types=1);

namespace Tabula\Actions;

/**
 * Bulk selection action placement wrapper with cohort, eligibility, chunking, and queue controls.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Action<TRow>
 */
class BulkAction extends Action {}
