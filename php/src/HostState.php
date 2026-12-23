<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Per-call state for Host::bind (§4.2). @internal
 *
 * Cycle detection tracks the *current path*, not a global visited set: the same
 * object/array in several places is allowed, only a value that contains itself
 * is an error. A depth limit alone is not enough — with two references back to
 * itself there are 2^depth paths to explore before any limit is reached.
 *
 * - objectIds: spl_object_id of the objects on the current path.
 * - markers:   the temporary keys planted in the arrays on the current path.
 *              PHP arrays have no identity, so an array is marked through a
 *              reference while it is being bound; an alias of an ancestor then
 *              carries that ancestor's marker and is recognised as a cycle.
 *              Markers are removed again (finally), so host data is unchanged.
 * - memo:      the bound value of each finished object, so a shared object binds
 *              once (keeps a shared acyclic graph linear, not exponential).
 * - objects:   every object keyed by spl_object_id above, held for the whole
 *              conversion. PHP reuses an object's id as soon as it is freed (the
 *              temporary object a jsonSerialize() returns is freed right after it
 *              is bound), so without this a later object could be handed a
 *              finished object's id — and its memoized value, or its place on the
 *              path. Holding the objects keeps every id unique for the whole bind.
 */
final class HostState
{
    /** @var array<int, true> */
    public array $objectIds = [];

    /** @var list<string> */
    public array $markers = [];

    /** @var array<int, mixed> */
    public array $memo = [];

    /** @var array<int, object> */
    public array $objects = [];

    public int $markerSeq = 0;
}
