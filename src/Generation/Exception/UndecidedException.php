<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Exception;

/**
 * Thrown when nothing is established only because the solver gave no answer, so that another run might establish it.
 */
final class UndecidedException extends UnestablishedException {}
