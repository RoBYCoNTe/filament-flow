<?php

namespace RoBYCoNTe\FilamentFlow\Tests\Feature\DatabaseFirst;

use RoBYCoNTe\FilamentFlow\Definition\Transition;
use RoBYCoNTe\FilamentFlow\Models\WorkflowStateTransition;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransition;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransitionSideEffect;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransitionSnapshot;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\Models\Order;
use RoBYCoNTe\FilamentFlow\Tests\TestCase;

/**
 * The two pictures of a row of history tell the record as it was and as the move left it: «after»
 * holds what the side effects wrote (and what the host writes once the move is done), «before»
 * holds the values the host had before it saved them itself.
 */
class TransitionSnapshotTest extends TestCase
{
    public function test_the_after_snapshot_holds_what_the_side_effects_wrote(): void
    {
        $order = $this->orderThatMovesWith([['set_field', 'notes', 'Protocol 42']]);

        $order->transitionTo('processing');

        $this->assertSame('Protocol 42', $this->snapshotOf($order, 'after')['notes'] ?? null);
    }

    public function test_the_after_snapshot_holds_what_the_host_writes_once_the_move_is_done(): void
    {
        $order = $this->orderThatMovesWith([]);

        $order->transitionTo('processing');
        $order->forceFill(['notes' => 'Rejected: missing documents'])->save();
        $order->refreshTransitionSnapshot();

        $this->assertSame('Rejected: missing documents', $this->snapshotOf($order, 'after')['notes'] ?? null);
        $this->assertSame(1, WorkflowTransitionSnapshot::query()->where('snapshot_type', 'after')->count(), 'The picture is replaced, not added.');
    }

    public function test_the_before_snapshot_holds_the_values_the_host_had_before_its_save(): void
    {
        $order = $this->orderThatMovesWith([]);

        // The host saves the form itself, then asks for the move: the record already holds the new values.
        $order->forceFill(['form_data' => ['amount' => 200]])->save();

        $order->withFieldValuesBefore(['form_data' => ['amount' => 100]])->transitionTo('processing');

        $this->assertSame(['amount' => 100], json_decode((string) $this->snapshotOf($order, 'before')['form_data'], true));
        $this->assertSame(['amount' => 200], json_decode((string) $this->snapshotOf($order, 'after')['form_data'], true));
    }

    public function test_an_action_in_the_state_pictures_what_its_effects_wrote(): void
    {
        $workflow = $this->createTestWorkflow();
        $this->createWorkflowState($workflow, ['name' => 'active']);

        $action = WorkflowTransition::create([
            'workflow_id' => $workflow->id,
            'from_state_id' => null,
            'to_state_id' => null,
            'name' => 'annotate',
            'label' => 'Annotate',
        ]);

        $this->effect($action, 0, 'set_field', 'notes', 'Annotated');

        $order = $this->createOrder(['state' => 'active']);
        $order->executeAction('annotate');

        $this->assertSame('Annotated', $this->snapshotOf($order, 'after')['notes'] ?? null);
    }

    public function test_a_transition_without_snapshots_keeps_its_row_and_its_changes_only(): void
    {
        $workflow = $this->createTestWorkflow();
        $pending = $this->createWorkflowState($workflow, ['name' => 'pending']);
        $this->createWorkflowTransition($workflow, $pending, $pending, [
            'name' => 'save_draft',
            'metadata' => Transition::make('save_draft', 'pending', 'pending')->withoutSnapshots()->toArray()['metadata'],
        ]);

        $order = $this->createOrder(['state' => 'pending', 'form_data' => ['amount' => 100]]);
        $order->forceFill(['form_data' => ['amount' => 200]])->save();

        $order->withFieldValuesBefore(['form_data' => ['amount' => 100]])->transitionTo('pending');
        $order->refreshTransitionSnapshot();

        $history = WorkflowStateTransition::query()->where('transitionable_id', $order->getKey())->sole();

        $this->assertFalse((bool) $history->has_snapshot);
        $this->assertSame(0, WorkflowTransitionSnapshot::query()->count(), 'No picture, not even after a refresh.');
        $this->assertNotEmpty($history->metadata?->field_changes, 'What changed is still told.');
    }

    public function test_a_transition_says_it_keeps_no_snapshots(): void
    {
        $transition = Transition::make('save_draft', 'draft', 'draft');

        $this->assertTrue($transition->keepsSnapshots());
        $this->assertFalse($transition->withoutSnapshots()->keepsSnapshots());
        $this->assertFalse($transition->toArray()['metadata']['snapshots']);
    }

    public function test_refreshing_with_no_move_behind_does_nothing(): void
    {
        $order = $this->createOrder(['state' => 'pending']);

        $order->refreshTransitionSnapshot();

        $this->assertSame(0, WorkflowTransitionSnapshot::query()->count());
    }

    /** @param  list<array{0: string, 1: string, 2: ?string}>  $effects */
    private function orderThatMovesWith(array $effects): Order
    {
        $workflow = $this->createTestWorkflow();
        $pending = $this->createWorkflowState($workflow, ['name' => 'pending']);
        $processing = $this->createWorkflowState($workflow, ['name' => 'processing']);
        $transition = $this->createWorkflowTransition($workflow, $pending, $processing);

        foreach ($effects as $sort => [$type, $field, $value]) {
            $this->effect($transition, $sort, $type, $field, $value);
        }

        return $this->createOrder(['state' => 'pending']);
    }

    private function effect(WorkflowTransition $transition, int $sort, string $type, string $field, ?string $value): void
    {
        WorkflowTransitionSideEffect::create([
            'transition_id' => $transition->id,
            'effect_type' => $type,
            'field_name' => $field,
            'value_expression' => $value,
            'sort_order' => $sort,
            'is_active' => true,
        ]);
    }

    /** @return array<string, mixed> */
    private function snapshotOf(Order $order, string $type): array
    {
        $history = WorkflowStateTransition::query()->where('transitionable_id', $order->getKey())->latest('id')->firstOrFail();

        return (array) WorkflowTransitionSnapshot::query()
            ->where('transition_history_id', $history->id)
            ->where('snapshot_type', $type)
            ->firstOrFail()
            ->record_data;
    }

    /** @param  array<string, mixed>  $data */
    private function createOrder(array $data = []): Order
    {
        return Order::create(array_merge([
            'order_number' => 'ORD-SN-'.uniqid(),
            'customer_name' => 'Test Customer',
            'total_amount' => 100.00,
        ], $data));
    }
}
