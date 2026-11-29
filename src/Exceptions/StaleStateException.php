<?php

namespace RoBYCoNTe\FilamentFlow\Exceptions;

/**
 * Thrown when a transition starts from a copy of the record read before another move: the state
 * stored is no longer the one the copy holds, so the move is refused instead of being made twice
 * (or from the wrong place). Read the record again to move it from where it is.
 */
class StaleStateException extends \RuntimeException
{
    public function __construct(
        public readonly string $modelClass,
        public readonly int|string $key,
        public readonly string $expected,
        public readonly string $to,
    ) {
        parent::__construct(sprintf(
            'The state of [%s #%s] is no longer [%s]: it changed after the record was read, so the move to [%s] is refused.',
            $modelClass,
            $key,
            $expected,
            $to,
        ));
    }
}
