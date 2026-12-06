<?php

namespace App\Services\ShiftTransfer;

use RuntimeException;

/** A shift split, an orders move or an undo was refused; the message is shown to the vendor. */
class ShiftTransferException extends RuntimeException {}
