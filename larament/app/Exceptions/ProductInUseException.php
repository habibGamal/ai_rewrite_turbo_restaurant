<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A product with sales, purchase or stock history cannot be deleted: the
 * database would delete that history with it (or refuse the delete).
 */
class ProductInUseException extends RuntimeException {}
