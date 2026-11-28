<?php

namespace RoBYCoNTe\FilamentFlow\Support;

use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * One exchange between the sides of a workflow: a transition that asked something (who, when,
 * with which note and which term) and the transition that answered it, when it has one.
 *
 * It is a reading of the history, not a row of its own: nothing is stored for it, and it
 * exists only while a component asks.
 *
 * `$scope` is what the requester picked when it opened the request — the fields the respondent may
 * change and the files it attached — as the history kept it (see `RequestScopeRecorder`).
 */
final readonly class OpenRequest
{
    /** A request: the workflow waits for an answer. */
    public const KIND_REQUEST = 'request';

    /** A message: the workflow said something, and waits for nothing. */
    public const KIND_MESSAGE = 'message';

    public function __construct(
        public string $transitionName,
        public ?string $label,
        public ?string $fromState,
        public ?string $toState,
        public ?string $toStateLabel,
        public ?string $note,
        public ?Carbon $deadline,
        public ?Carbon $requestedAt,
        public ?string $requestedBy,
        public ?Carbon $answeredAt = null,
        public ?string $answeredBy = null,
        public ?string $answeredByTransition = null,
        public string $kind = self::KIND_REQUEST,
        public ?string $color = null,
        public ?array $scope = null,
        /** What the transition that opened it left on its row of history (`annotateTransition()`). */
        public array $annotations = [],
        /** What the transition that answered it left on its row of history. */
        public array $answerAnnotations = [],
    ) {}

    /** Whether the workflow said something and walks away: a decision, a closing note. */
    public function isMessage(): bool
    {
        return $this->kind === self::KIND_MESSAGE;
    }

    /** Whether the requester opened any field to the answering side. */
    public function hasScope(): bool
    {
        return ($this->scope['paths'] ?? []) !== [];
    }

    /**
     * The files the requester attached to the request, by id.
     *
     * @return list<int|string>
     */
    public function attachmentIds(): array
    {
        return array_values((array) ($this->scope['attachments'] ?? []));
    }

    /** Whether the requester wants the answer to carry a change in at least one of the fields it opened. */
    public function requiresChange(): bool
    {
        return $this->hasScope() && ($this->scope['require_change'] ?? false) === true;
    }

    /**
     * The fields the requester opened that still hold what they held when it asked, given the
     * values as they stand now. A field never filled and a field cleared are the same value.
     *
     * @param  array<array-key,mixed>  $values  the record's values, by path
     * @return list<string>
     */
    public function unchangedPaths(array $values): array
    {
        $snapshot = (array) ($this->scope['snapshot'] ?? []);

        return array_values(array_filter(
            array_map('strval', (array) ($this->scope['paths'] ?? [])),
            static fn (string $path): bool => self::normalise(Arr::get($values, $path)) === self::normalise($snapshot[$path] ?? null),
        ));
    }

    /** A value in a form two equal values share, whatever order their keys came in. */
    private static function normalise(mixed $value): string
    {
        if ($value === '' || $value === null) {
            return 'null';
        }

        if (is_array($value)) {
            $value = array_map(static fn (mixed $item): mixed => is_array($item) ? json_decode(self::normalise($item), true) : $item, $value);

            if (! array_is_list($value)) {
                ksort($value);
            }
        }

        return (string) json_encode($value);
    }

    public function isOpen(): bool
    {
        return ! $this->isMessage() && $this->answeredAt === null;
    }

    public function isOverdue(?Carbon $now = null): bool
    {
        if ($this->deadline === null) {
            return false;
        }

        return $this->deadline->lessThan($now ?? Carbon::now());
    }

    /**
     * Whole days left before the term: negative once it is past.
     *
     * The days are counted on the calendar of the display timezone of Filament: a term that
     * falls today, where people read, is zero days away until that day ends. Neither the term
     * nor the moment handed in is moved.
     */
    public function daysRemaining(?Carbon $now = null): ?int
    {
        if ($this->deadline === null) {
            return null;
        }

        $timezone = FilamentTimezone::get();

        $today = ($now ?? Carbon::now())->copy()->timezone($timezone)->startOfDay();
        $dayOfTheTerm = $this->deadline->copy()->timezone($timezone)->startOfDay();

        return (int) $today->diffInDays($dayOfTheTerm, false);
    }

    /** Whether the term is close enough to be worth warning about. */
    public function isDueSoon(int $days = 3, ?Carbon $now = null): bool
    {
        $remaining = $this->daysRemaining($now);

        return $remaining !== null && $remaining >= 0 && $remaining <= $days;
    }

    /**
     * A deadline the history carried as text, when it parses.
     *
     * A text with no timezone is the hour on the wall of who wrote it, so it is read in the
     * display timezone of Filament; one that carries its timezone is taken as written. What
     * comes back is the moment in UTC.
     */
    public static function parseDate(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value, FilamentTimezone::get())->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The dates are written in ISO 8601 with their timezone: whoever reads the array back gets
     * the same moment, wherever it runs.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'transition_name' => $this->transitionName,
            'label' => $this->label,
            'kind' => $this->kind,
            'color' => $this->color,
            'from_state' => $this->fromState,
            'to_state' => $this->toState,
            'to_state_label' => $this->toStateLabel,
            'note' => $this->note,
            'deadline' => $this->deadline?->toIso8601String(),
            'requested_at' => $this->requestedAt?->toIso8601String(),
            'requested_by' => $this->requestedBy,
            'is_open' => $this->isOpen(),
            'answered_at' => $this->answeredAt?->toIso8601String(),
            'answered_by' => $this->answeredBy,
            'answered_by_transition' => $this->answeredByTransition,
            'scope' => $this->scope,
            'days_remaining' => $this->daysRemaining(),
        ];
    }
}
