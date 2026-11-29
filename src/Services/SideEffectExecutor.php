<?php

namespace RoBYCoNTe\FilamentFlow\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use RoBYCoNTe\FilamentFlow\Contracts\RequiredSideEffect;
use RoBYCoNTe\FilamentFlow\Exceptions\SideEffectFailedException;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransition;
use Throwable;

/**
 * The effects of a transition: it walks the declared ones and applies each — a field written
 * from an expression, a timestamp, a field cleared, an increment — and hands the ones it does
 * not know to the host, which is where the domain effects live.
 *
 * An effect the transition cannot do without (`RequiredSideEffect`) fails the transition when it
 * fails; any other failure is reported and the next effect runs.
 */
class SideEffectExecutor
{
    /**
     * Execute all active side effects for a transition on the given model.
     */
    public function execute(Model $model, WorkflowTransition $transition): void
    {
        $sideEffects = $transition->activeSideEffects()->get();

        if ($sideEffects->isEmpty()) {
            return;
        }

        $this->applySideEffects($model, $sideEffects);
    }

    protected function applySideEffects(Model $model, Collection $sideEffects): void
    {
        $dirty = false;

        foreach ($sideEffects as $effect) {
            try {
                $changed = $this->applyEffect($model, $effect);
                $dirty = $dirty || $changed;
            } catch (Throwable $e) {
                if ($this->isRequired($effect)) {
                    throw new SideEffectFailedException($this->nameOf($effect), $e);
                }

                report($e);
            }
        }

        if ($dirty) {
            $model->saveQuietly();
        }
    }

    /**
     * Whether the transition cannot do without the effect: a custom class that says so
     * (`RequiredSideEffect`), or the copy of the record into a child. A host that adds effects of
     * its own decides for them here.
     */
    protected function isRequired($effect): bool
    {
        return match ($effect->effect_type) {
            'custom_class' => is_string($effect->value_expression)
                && class_exists($effect->value_expression)
                && is_subclass_of($effect->value_expression, RequiredSideEffect::class),
            'create_child_application' => true,
            default => false,
        };
    }

    /** How a failed effect is named: its class, or its type and field. */
    protected function nameOf($effect): string
    {
        return $effect->effect_type === 'custom_class'
            ? (string) $effect->value_expression
            : $effect->effect_type.':'.$effect->field_name;
    }

    protected function applyEffect(Model $model, $effect): bool
    {
        return match ($effect->effect_type) {
            'set_field' => $this->setField($model, $effect->field_name, $effect->value_expression),
            'set_timestamp' => $this->setTimestamp($model, $effect->field_name, $effect->value_expression),
            'clear_field' => $this->clearField($model, $effect->field_name),
            'increment' => $this->increment($model, $effect->field_name, $effect->value_expression),
            'custom_class' => $this->executeCustomClass($model, $effect->value_expression),
            default => false,
        };
    }

    protected function setField(Model $model, string $fieldName, ?string $valueExpression): bool
    {
        if ($valueExpression === null) {
            return false;
        }

        // Check if value_expression references another field (prefixed with "field:")
        if (str_starts_with($valueExpression, 'field:')) {
            $sourceField = substr($valueExpression, 6);
            $model->{$fieldName} = $model->{$sourceField};
        } else {
            $model->{$fieldName} = $valueExpression;
        }

        return true;
    }

    protected function setTimestamp(Model $model, string $fieldName, ?string $valueExpression): bool
    {
        $model->{$fieldName} = match ($valueExpression) {
            'now', null => now(),
            default => $valueExpression,
        };

        return true;
    }

    protected function clearField(Model $model, string $fieldName): bool
    {
        $model->{$fieldName} = null;

        return true;
    }

    protected function increment(Model $model, string $fieldName, ?string $valueExpression): bool
    {
        $amount = (int) ($valueExpression ?? 1);
        $model->{$fieldName} = ($model->{$fieldName} ?? 0) + $amount;

        return true;
    }

    protected function executeCustomClass(Model $model, ?string $className): bool
    {
        if (! $className || ! class_exists($className)) {
            return false;
        }

        $instance = app($className);

        if (method_exists($instance, 'execute')) {
            $instance->execute($model);

            return true;
        }

        return false;
    }
}
