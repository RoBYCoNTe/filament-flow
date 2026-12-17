<?php

namespace RoBYCoNTe\FilamentFlow\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * What a host implements so that a request opens, with the fields the requester picked, the fields a change of them
 * can bring into view: a field shown only while a toggle is off, a section shown only for one answer of a radio.
 *
 * The requester picks among the fields the record shows when the request is made, so a field hidden by the data is
 * not on offer. Without this, the answering side changes the picked field, sees the hidden ones appear, and finds them
 * read-only. The pick in the history stays what the requester chose: the dependents are opened when the scope is
 * read, never written there.
 *
 * Optional: when nothing is bound a request opens exactly what was picked.
 */
interface ProvidesRequestScopeDependents
{
    /**
     * The paths that open together with the given ones. A path the request does not allow is not opened, whatever
     * this returns.
     *
     * @param  list<string>  $paths  the paths the request opened
     * @return list<string>
     */
    public function dependentsOf(Model $record, array $paths): array;
}
