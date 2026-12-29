<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use RuntimeException;

/**
 * Raised instead of reading a file for which the memory PHP may use does not suffice.
 */
final class MemoryLimitException extends RuntimeException {}
