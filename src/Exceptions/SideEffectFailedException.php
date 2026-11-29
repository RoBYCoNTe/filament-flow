<?php

namespace RoBYCoNTe\FilamentFlow\Exceptions;

use Throwable;

/**
 * A required side effect failed (see `RequiredSideEffect`): the transition fails with it. The
 * failure of the effect itself is the previous exception.
 */
class SideEffectFailedException extends \RuntimeException
{
    public function __construct(public readonly string $effect, Throwable $previous)
    {
        parent::__construct("The required side effect [{$effect}] failed: {$previous->getMessage()}", 0, $previous);
    }
}
