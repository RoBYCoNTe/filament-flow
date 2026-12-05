<?php

/** @noinspection PhpPossiblePolymorphicInvocationInspection */

namespace RoBYCoNTe\FilamentFlow\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;
use RoBYCoNTe\FilamentFlow\Events\WorkflowAssigned;
use RoBYCoNTe\FilamentFlow\Models\WorkflowAssignment;
use RoBYCoNTe\FilamentFlow\Support\Memo;

/**
 * Who holds a record: the assignments with the kind each one carries, and the questions and the
 * commands around them — is this person assigned, assign them, take them off, list them.
 */
trait HasWorkflowAssignments
{
    public function assignments(): MorphMany
    {
        return $this->morphMany(WorkflowAssignment::class, 'assignable');
    }

    public function isAssignedTo(int|Model $user, ?string $type = null): bool
    {
        $userId = $this->resolveUserId($user);

        return $this->heldAssignments()->contains(
            static fn (array $row): bool => $row['user_id'] === $userId
                && ($type === null || $row['assignment_type'] === $type),
        );
    }

    /**
     * Every assignment of this record, read once per request: the questions asked for each row of a
     * list ("is this person assigned?", "does an override grant or refuse it?") are answered from it.
     * It is forgotten when an assignment is saved or deleted through its model, and by the commands
     * of this trait that write in bulk, which the model does not see.
     *
     * @return Collection<int, array{user_id: int, assignment_type: string, override_view: ?bool, override_edit: ?bool, override_transition: ?bool}>
     */
    private function heldAssignments(): Collection
    {
        $read = fn (): Collection => $this->assignments()
            ->get(['user_id', 'assignment_type', 'override_view', 'override_edit', 'override_transition'])
            ->map(static fn (WorkflowAssignment $row): array => [
                'user_id' => (int) $row->user_id,
                'assignment_type' => (string) $row->assignment_type,
                'override_view' => $row->override_view,
                'override_edit' => $row->override_edit,
                'override_transition' => $row->override_transition,
            ]);

        if (! $this->exists) {
            return $read();
        }

        return Memo::instance()->remember(
            Memo::key('assignments-of', $this),
            [WorkflowAssignment::class],
            $read,
        );
    }

    /** What the commands that write in bulk call, since the model does not tell the memory about them. */
    private function afterBulkWrite(int $affected): int
    {
        Memo::instance()->invalidate(new WorkflowAssignment);

        return $affected;
    }

    /**
     * @noinspection PhpIncompatibleReturnTypeInspection
     */
    public function assignTo(int|Model $user, string $type = 'primary', ?Model $assignedBy = null): WorkflowAssignment
    {
        $userId = $this->resolveUserId($user);

        $existing = $this->assignments()
            ->where('user_id', $userId)
            ->where('assignment_type', $type)
            ->first();

        if ($existing) {
            return $existing;
        }

        /** @noinspection LaravelEloquentGuardedAttributeAssignmentInspection */
        $assignment = $this->assignments()->create([
            'user_id' => $userId,
            'assignment_type' => $type,
            'assigned_by' => $assignedBy?->id ?? auth()->id(),
        ]);

        $assigneeModel = $user instanceof Model ? $user : $assignment->user;
        WorkflowAssigned::dispatch($this, $assigneeModel, $assignedBy, $type);

        return $assignment;
    }

    public function unassignFrom(int|Model $user, ?string $type = null): int
    {
        $query = $this->assignments()->where('user_id', $this->resolveUserId($user));

        if ($type !== null) {
            $query->where('assignment_type', $type);
        }

        return $this->afterBulkWrite($query->delete());
    }

    public function getAssignedUsers(?array $types = null): Collection
    {
        $query = $this->assignments()->with('user');

        if ($types !== null) {
            $query->whereIn('assignment_type', $types);
        }

        return $query->get()->pluck('user');
    }

    public function getAssignedUserIds(?array $types = null): array
    {
        $query = $this->assignments();

        if ($types !== null) {
            $query->whereIn('assignment_type', $types);
        }

        return $query->pluck('user_id')->toArray();
    }

    public function getPrimaryAssignedUsers(): Collection
    {
        return $this->getAssignedUsers(['primary']);
    }

    public function getSecondaryAssignedUsers(): Collection
    {
        return $this->getAssignedUsers(['secondary']);
    }

    public function getViewerAssignedUsers(): Collection
    {
        return $this->getAssignedUsers(['viewer']);
    }

    public function reassign(int|Model $fromUser, int|Model $toUser, ?string $type = null): int
    {
        $query = $this->assignments()->where('user_id', $this->resolveUserId($fromUser));

        if ($type !== null) {
            $query->where('assignment_type', $type);
        }

        return $this->afterBulkWrite($query->update(['user_id' => $this->resolveUserId($toUser)]));
    }

    public function syncAssignments(array $userIds, string $type = 'primary', ?Model $assignedBy = null): void
    {
        $assignedById = $assignedBy?->id ?? auth()->id();

        $currentAssignments = $this->assignments()
            ->where('assignment_type', $type)
            ->pluck('user_id')
            ->toArray();

        foreach (array_diff($userIds, $currentAssignments) as $userId) {
            /** @noinspection LaravelEloquentGuardedAttributeAssignmentInspection */
            $this->assignments()->create([
                'user_id' => $userId,
                'assignment_type' => $type,
                'assigned_by' => $assignedById,
            ]);
        }

        $toRemove = array_diff($currentAssignments, $userIds);
        if (! empty($toRemove)) {
            $this->assignments()
                ->where('assignment_type', $type)
                ->whereIn('user_id', $toRemove)
                ->delete();
            $this->afterBulkWrite(0);
        }
    }

    public function clearAssignments(?string $type = null): int
    {
        $query = $this->assignments();

        if ($type !== null) {
            $query->where('assignment_type', $type);
        }

        return $this->afterBulkWrite($query->delete());
    }

    public function getAssignmentTypesForUser(int|Model $user): array
    {
        $userId = $this->resolveUserId($user);

        return $this->heldAssignments()
            ->filter(static fn (array $row): bool => $row['user_id'] === $userId)
            ->pluck('assignment_type')
            ->values()
            ->all();
    }

    public function hasAssignmentType(int|Model $user, string $type): bool
    {
        return $this->isAssignedTo($user, $type);
    }

    /**
     * @param  array{view?: bool, edit?: bool, transition?: bool}  $overrides
     * @param  array<string, mixed>|null  $metadata
     */
    public function assignWithOverrides(
        int|Model $user,
        array $overrides,
        string $type = 'primary',
        ?Model $assignedBy = null,
        ?array $metadata = null,
    ): WorkflowAssignment {
        $userId = $this->resolveUserId($user);

        $assignment = $this->assignments()
            ->where('user_id', $userId)
            ->where('assignment_type', $type)
            ->first();

        $overrideData = [
            'override_view' => $overrides['view'] ?? null,
            'override_edit' => $overrides['edit'] ?? null,
            'override_transition' => $overrides['transition'] ?? null,
        ];

        if ($assignment) {
            $updateData = $overrideData;
            if ($metadata !== null) {
                $updateData['metadata'] = array_merge($assignment->metadata ?? [], $metadata);
            }
            $assignment->update($updateData);

            return $assignment->refresh();
        }

        /** @noinspection LaravelEloquentGuardedAttributeAssignmentInspection */
        $assignment = $this->assignments()->create([
            'user_id' => $userId,
            'assignment_type' => $type,
            'assigned_by' => $assignedBy?->id ?? auth()->id(),
            'metadata' => $metadata,
            ...$overrideData,
        ]);

        $assigneeModel = $user instanceof Model ? $user : $assignment->user;
        WorkflowAssigned::dispatch($this, $assigneeModel, $assignedBy, $type);

        return $assignment;
    }

    public function changeAssignmentType(int $assignmentId, string $newType): bool
    {
        $assignment = $this->assignments()
            ->select(['id', 'user_id', 'assignment_type'])
            ->where('id', $assignmentId)
            ->first();

        if (! $assignment) {
            return false;
        }

        $conflict = $this->assignments()
            ->where('user_id', $assignment->user_id)
            ->where('assignment_type', $newType)
            ->where('id', '!=', $assignmentId)
            ->exists();

        if ($conflict) {
            return false;
        }

        return $assignment->update(['assignment_type' => $newType]);
    }

    /**
     * @param  array{view?: bool|null, edit?: bool|null, transition?: bool|null}  $overrides
     */
    public function updateAccessOverrides(int|Model $user, array $overrides, ?string $type = null): bool
    {
        $query = $this->assignments()->where('user_id', $this->resolveUserId($user));

        if ($type !== null) {
            $query->where('assignment_type', $type);
        }

        return $this->afterBulkWrite($query->update([
            'override_view' => array_key_exists('view', $overrides) ? $overrides['view'] : null,
            'override_edit' => array_key_exists('edit', $overrides) ? $overrides['edit'] : null,
            'override_transition' => array_key_exists('transition', $overrides) ? $overrides['transition'] : null,
        ])) > 0;
    }

    public function hasAccessOverride(int|Model $user, string $accessType): bool
    {
        return $this->hasOverrideSetTo($user, $accessType, true);
    }

    /**
     * The other half of the override: a row set to `false` is a refusal, and it wins
     * over every rule of the state — and over a grant — of the same kind.
     */
    public function hasAccessDenial(int|Model $user, string $accessType): bool
    {
        return $this->hasOverrideSetTo($user, $accessType, false);
    }

    private function hasOverrideSetTo(int|Model $user, string $accessType, bool $value): bool
    {
        $userId = $this->resolveUserId($user);

        return $this->heldAssignments()->contains(
            static fn (array $row): bool => $row['user_id'] === $userId
                && ($row['override_'.$accessType] ?? null) === $value,
        );
    }

    private function resolveUserId(int|Model $user): int
    {
        return $user instanceof Model ? $user->id : $user;
    }
}
