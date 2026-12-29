<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

/**
 * A condition of the test bench that does not depend on a response of the
 * module, on its data or on the files that it changes. Examples: a missing
 * fixture file, a module that is not installed, an instance that refuses the
 * connection.
 *
 * Throw it only for such a condition. A mutant must never count as killed by
 * it: scripts/check-mutation-report.php refuses a batch with a mutant that this
 * error stopped, because the same error would stop the code of origin too.
 */
final class BenchError extends RuntimeException
{
}
