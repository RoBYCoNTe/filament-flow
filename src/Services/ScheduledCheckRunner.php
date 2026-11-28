<?php

namespace RoBYCoNTe\FilamentFlow\Services;

use DateTimeInterface;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RoBYCoNTe\FilamentFlow\Models\Workflow;
use RoBYCoNTe\FilamentFlow\Models\WorkflowNotification;
use RoBYCoNTe\FilamentFlow\Models\WorkflowScheduledCheck;
use RoBYCoNTe\FilamentFlow\Models\WorkflowScheduledCheckLog;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransition;
use Throwable;

/**
 * The engine of the scheduled checks: it takes the ones that are due, walks the records of
 * their model, evaluates the condition — an offset from a date, a comparison between fields —
 * and runs the action. When a check asks for it, it runs at most once over the same record.
 */
class ScheduledCheckRunner
{
    protected int $processed = 0;

    protected int $triggered = 0;

    protected int $errors = 0;

    public function __construct(
        protected ConditionEvaluator $conditionEvaluator,
        protected SideEffectExecutor $sideEffectExecutor,
    ) {}

    /**
     * Run all active, due scheduled checks.
     *
     * @return array{processed: int, triggered: int, errors: int}
     */
    public function runAll(): array
    {
        $this->processed = 0;
        $this->triggered = 0;
        $this->errors = 0;

        $checks = WorkflowScheduledCheck::where('is_active', true)
            ->with(['workflow', 'state'])
            ->get();

        foreach ($checks as $check) {
            if (! $check->isDue()) {
                continue;
            }

            $this->processCheck($check);

            $check->update(['last_checked_at' => now()]);
        }

        return [
            'processed' => $this->processed,
            'triggered' => $this->triggered,
            'errors' => $this->errors,
        ];
    }

    protected function processCheck(WorkflowScheduledCheck $check): void
    {
        $workflow = $check->workflow;

        if (! $workflow || ! $workflow->is_active) {
            return;
        }

        $modelClass = $workflow->model_type;

        if (! class_exists($modelClass)) {
            Log::warning("ScheduledCheckRunner: model class {$modelClass} not found for check #{$check->id}");

            return;
        }

        $stateColumn = $workflow->state_column ?? 'state';

        // Build query for records in the relevant state
        $query = $modelClass::query();

        if ($check->state_id) {
            $stateName = $check->state?->name;
            if ($stateName) {
                $query->where($stateColumn, $stateName);
            }
        }

        // Process each matching record
        $query->chunkById(100, function ($records) use ($check, $modelClass) {
            foreach ($records as $record) {
                $this->processRecord($check, $record, $modelClass);
            }
        });
    }

    protected function processRecord(WorkflowScheduledCheck $check, Model $record, string $modelClass): void
    {
        // A check belongs to the workflow it was declared on. Records of other tenants (the calls of a
        // platform, say) may sit in a state of the same name: they follow their own workflow, and its
        // checks, not this one. The workflow that applies to a record is asked the way the engine asks
        // it everywhere else.
        if (! $this->followsTheWorkflowOf($check, $record, $modelClass)) {
            return;
        }

        $this->processed++;

        // Check once_per_record constraint
        if ($check->hasAlreadyExecutedFor($modelClass, $record->getKey())) {
            $this->logExecution($check, $record, 'already_executed');

            return;
        }

        try {
            // Evaluate condition
            $conditionMet = $this->evaluateCondition($check, $record);

            if (! $conditionMet) {
                $this->logExecution($check, $record, 'skipped');

                return;
            }

            // Execute action
            $this->executeAction($check, $record);

            $this->triggered++;
            $this->logExecution($check, $record, 'triggered');
        } catch (Throwable $e) {
            $this->errors++;
            $this->logExecution($check, $record, 'error', ['error' => $e->getMessage()]);
            report($e);
        }
    }

    /**
     * Whether the workflow of the check is the one that applies to the record.
     */
    protected function followsTheWorkflowOf(WorkflowScheduledCheck $check, Model $record, string $modelClass): bool
    {
        $workflow = $check->workflow;

        if ($workflow === null) {
            return false;
        }

        $tenantId = method_exists($record, 'getWorkflowTenantId') ? $record->getWorkflowTenantId() : null;
        $applicable = Workflow::findForModel($modelClass, $workflow->state_column ?? 'state', $tenantId);

        return $applicable !== null && $applicable->getKey() === $workflow->getKey();
    }

    protected function evaluateCondition(WorkflowScheduledCheck $check, Model $record): bool
    {
        $config = $check->condition_config;

        return match ($check->condition_type) {
            'date_offset' => $this->evaluateDateOffset($record, $config),
            'field_compare' => $this->evaluateFieldCompare($record, $config),
            'custom_class' => $this->evaluateCustomClass($record, $config),
            default => false,
        };
    }

    /**
     * Evaluate a date_offset condition.
     *
     * Config: {"field": "due_date", "offset_days": -2, "operator": "<="}
     * Example: triggers when due_date - 2 days <= now (i.e., 2 days before due_date)
     */
    protected function evaluateDateOffset(Model $record, array $config): bool
    {
        $field = $config['field'] ?? null;
        $offsetDays = $config['offset_days'] ?? 0;
        $operator = $config['operator'] ?? '<=';

        if (! $field || ! $record->{$field}) {
            return false;
        }

        $timezone = FilamentTimezone::get();
        $targetDate = $this->dateOf($record, $field, $timezone)->addDays($offsetDays);

        return match ($operator) {
            '<=' => now()->gte($targetDate),
            '>=' => now()->lte($targetDate),
            // The same day on the calendar people read, not on the one of the server.
            '=' => now()->timezone($timezone)->isSameDay($targetDate->copy()->timezone($timezone)),
            '<' => now()->gt($targetDate),
            '>' => now()->lt($targetDate),
            default => false,
        };
    }

    /**
     * The date a field of the record holds, as a moment.
     *
     * A day with no time — a `date` column, a text like "2026-12-31" — starts at midnight where
     * people read it, in the display timezone of Filament; so does a date and time written with
     * no timezone. A moment (a `datetime` column, a text that carries its timezone) is taken as
     * it is.
     */
    protected function dateOf(Model $record, string $field, string $timezone): Carbon
    {
        $value = $record->{$field};

        if (! $value instanceof DateTimeInterface) {
            return Carbon::parse((string) $value, $timezone);
        }

        if ($record->hasCast($field, ['date', 'immutable_date'])) {
            return Carbon::parse($value->format('Y-m-d'), $timezone);
        }

        return Carbon::instance($value);
    }

    /**
     * Evaluate a field_compare condition using the ConditionEvaluator.
     *
     * Config: {"conditions": [{"field": "status", "operator": "=", "value": "open"}]}
     */
    protected function evaluateFieldCompare(Model $record, array $config): bool
    {
        $conditions = $config['conditions'] ?? [];

        return $this->conditionEvaluator->evaluate($record, $conditions);
    }

    /**
     * Evaluate a custom_class condition.
     *
     * Config: {"class": "App\\Checks\\CustomCondition"}
     * The class must implement an evaluate(Model $record): bool method.
     */
    protected function evaluateCustomClass(Model $record, array $config): bool
    {
        $className = $config['class'] ?? null;

        if (! $className || ! class_exists($className)) {
            return false;
        }

        $instance = app($className);

        if (method_exists($instance, 'evaluate')) {
            return $instance->evaluate($record);
        }

        return false;
    }

    protected function executeAction(WorkflowScheduledCheck $check, Model $record): void
    {
        $config = $check->action_config;

        match ($check->action_type) {
            'notification' => $this->executeNotificationAction($record, $config, $check),
            'transition' => $this->executeTransitionAction($record, $config),
            'side_effect' => $this->executeSideEffectAction($record, $config, $check),
            default => null,
        };
    }

    /**
     * Execute a notification action.
     *
     * Config: {"notification_id": 5} or {"notification_name": "review-reminder"}
     * (a name is looked up inside the check's own workflow).
     */
    protected function executeNotificationAction(Model $record, array $config, WorkflowScheduledCheck $check): void
    {
        $notificationId = $this->resolveNotificationId($check, $config);

        if ($notificationId) {
            app(NotificationService::class)->triggerById($notificationId, $record);
        }
    }

    /**
     * Resolve the target notification id from an action config. Accepts an
     * explicit id or a name looked up inside the check's workflow.
     *
     * @param  array<string,mixed>  $config
     */
    protected function resolveNotificationId(WorkflowScheduledCheck $check, array $config): ?int
    {
        $id = $config['notification_id'] ?? null;

        if (! $id && ($name = $config['notification_name'] ?? null)) {
            $id = WorkflowNotification::query()
                ->where('workflow_id', $check->workflow_id)
                ->where('name', $name)
                ->orderBy('id')
                ->value('id');
        }

        return $id !== null ? (int) $id : null;
    }

    /**
     * Resolve the target transition id from an action config. Accepts an
     * explicit id or a name looked up inside the check's workflow.
     *
     * @param  array<string,mixed>  $config
     */
    protected function resolveTransitionId(WorkflowScheduledCheck $check, array $config): ?int
    {
        $id = $config['transition_id'] ?? null;

        if (! $id && ($name = $config['transition_name'] ?? null)) {
            $id = WorkflowTransition::query()
                ->where('workflow_id', $check->workflow_id)
                ->where('name', $name)
                ->orderBy('id')
                ->value('id');
        }

        return $id !== null ? (int) $id : null;
    }

    /**
     * Execute a transition action.
     *
     * Config: {"to_state": "expired", "force": true}
     */
    protected function executeTransitionAction(Model $record, array $config): void
    {
        $toState = $config['to_state'] ?? null;
        $force = $config['force'] ?? true;

        if (! $toState || ! method_exists($record, 'transitionTo')) {
            return;
        }

        if ($force && method_exists($record, 'forceTransitionTo')) {
            $record->forceTransitionTo($toState);
        } else {
            $record->transitionTo($toState);
        }
    }

    /**
     * Execute a side_effect action using a transition's configured side effects.
     *
     * Config: {"transition_id": 10}
     */
    protected function executeSideEffectAction(Model $record, array $config, WorkflowScheduledCheck $check): void
    {
        $transitionId = $this->resolveTransitionId($check, $config);

        if (! $transitionId) {
            return;
        }

        $transition = WorkflowTransition::find($transitionId);

        if ($transition) {
            $this->sideEffectExecutor->execute($record, $transition);
        }
    }

    protected function logExecution(WorkflowScheduledCheck $check, Model $record, string $result, ?array $metadata = null): void
    {
        WorkflowScheduledCheckLog::create([
            'check_id' => $check->id,
            'model_type' => get_class($record),
            'model_id' => $record->getKey(),
            'result' => $result,
            'metadata' => $metadata,
            'executed_at' => now(),
        ]);
    }

    public function getProcessed(): int
    {
        return $this->processed;
    }

    public function getTriggered(): int
    {
        return $this->triggered;
    }

    public function getErrors(): int
    {
        return $this->errors;
    }
}
