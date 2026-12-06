<?php

namespace App\Services\ShiftTransfer;

use RuntimeException;

/** Thrown inside a preview to roll its transaction back. */
class DryRunRollback extends RuntimeException {}
