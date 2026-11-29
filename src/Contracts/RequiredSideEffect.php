<?php

namespace RoBYCoNTe\FilamentFlow\Contracts;

/**
 * A side effect the transition cannot do without — a protocol number, a copy of the record: when
 * it fails, the transition fails with it, and the record stays where it was. Any other effect
 * that fails is reported and the transition goes on.
 *
 * A marker: the custom class that implements it is required wherever it is declared.
 */
interface RequiredSideEffect {}
