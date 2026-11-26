<?php

declare(strict_types=1);

namespace App\Loans;

use RuntimeException;

/** A loan action the chama's rules do not allow. The message is safe to show to the user. */
final class LoanRuleViolation extends RuntimeException {}
