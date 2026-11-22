<?php

namespace App\Services\Assistant;

use RuntimeException;

/** A destructive tool call was approved without typing its confirmation text exactly. */
final class ConfirmationMismatchException extends RuntimeException {}
