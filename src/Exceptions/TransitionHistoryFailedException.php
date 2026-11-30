<?php

namespace RoBYCoNTe\FilamentFlow\Exceptions;

use Throwable;

/**
 * The history of a transition — its row, its metadata, its snapshots — could not be written: the
 * transition fails with it, because a move nobody can trace did not happen. The failure of the
 * write itself is the previous exception.
 */
class TransitionHistoryFailedException extends \RuntimeException
{
    public function __construct(public readonly string $from, public readonly string $to, Throwable $previous)
    {
        parent::__construct("The history of the transition from [{$from}] to [{$to}] could not be written: {$previous->getMessage()}", 0, $previous);
    }
}
