<?php

namespace RoBYCoNTe\FilamentFlow\Definition;

use InvalidArgumentException;

/**
 * Who may walk one transition, on top of who may move the record out of its state.
 *
 * The access rules of a state say who may move a record out of it at all; a permission narrows
 * a single transition further — the step that closes a claim without review only for the senior
 * roles, the delivery only for the one the record is assigned to. A transition that declares no
 * permission is open to whoever the state lets through, exactly as before.
 *
 * Several permissions of one transition are alternatives: one is enough. A permission marked
 * `requireAll()` turns the whole set into a conjunction — every permission of the transition
 * must hold (the rule `ChecksTransitionPermissions` applies at run time).
 */
final class TransitionPermission
{
    public const TYPE_ROLE = 'role';

    public const TYPE_ASSIGNMENT = 'assignment';

    private bool $requireAll = false;

    /** @var array<string,mixed> */
    private array $metadata = [];

    private function __construct(
        private readonly string $type,
        private readonly ?string $value,
    ) {}

    /**
     * The user holds at least one of the roles, as the configured role resolver reads them.
     */
    public static function roles(string ...$roles): self
    {
        $roles = array_values(array_filter(array_map('trim', $roles), static fn (string $role): bool => $role !== ''));

        if ($roles === []) {
            throw new InvalidArgumentException('A role permission needs at least one role.');
        }

        foreach ($roles as $role) {
            if (str_contains($role, ',')) {
                throw new InvalidArgumentException("The role [{$role}] contains a comma: the roles of a permission are stored separated by commas.");
            }
        }

        return new self(self::TYPE_ROLE, implode(',', $roles));
    }

    /**
     * The user is one of the people the record is assigned to.
     */
    public static function assigned(): self
    {
        return new self(self::TYPE_ASSIGNMENT, null);
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        $type = (string) ($data['permission_type'] ?? '');

        $permission = match ($type) {
            self::TYPE_ROLE => self::roles(...explode(',', (string) ($data['permission_value'] ?? ''))),
            self::TYPE_ASSIGNMENT => self::assigned(),
            default => throw new InvalidArgumentException("Unknown transition permission type [{$type}]."),
        };

        return $permission
            ->requireAll((bool) ($data['require_all'] ?? false))
            ->metadata((array) ($data['metadata'] ?? []));
    }

    /**
     * Every permission of the transition must hold, not just one of them.
     */
    public function requireAll(bool $requireAll = true): self
    {
        $this->requireAll = $requireAll;

        return $this;
    }

    /** @param array<string,mixed> $metadata */
    public function metadata(array $metadata): self
    {
        $this->metadata = $metadata;

        return $this;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function value(): ?string
    {
        return $this->value;
    }

    /**
     * @return array{permission_type: string, permission_value: string|null, require_all: bool, metadata: array<string,mixed>}
     */
    public function toArray(): array
    {
        return [
            'permission_type' => $this->type,
            'permission_value' => $this->value,
            'require_all' => $this->requireAll,
            'metadata' => $this->metadata,
        ];
    }
}
