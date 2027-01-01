<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * Failure whose message is safe to show to the user.
 */
class AiException extends RuntimeException {}
