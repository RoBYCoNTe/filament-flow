<?php

namespace RoBYCoNTe\FilamentFlow\Tests\Feature\DatabaseFirst;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Exceptions;
use RoBYCoNTe\FilamentFlow\Exceptions\TransitionHistoryFailedException;
use RoBYCoNTe\FilamentFlow\Models\WorkflowStateTransition;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransition;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransitionSideEffect;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransitionSnapshot;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\Models\Order;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\States\PendingState;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\States\ProcessingState;
use RoBYCoNTe\FilamentFlow\Tests\TestCase;

/**
 * A move that leaves no trace did not happen: when the history cannot be written — its row, its
 * metadata, its snapshots — the transition fails with it, and the record stays where it was. The
 * history used to be reported and forgotten, and the record moved with no one on the books.
 */
class TransitionHistoryFailureTest extends TestCase
{
    public function test_a_history_that_cannot_be_written_fails_the_transition(): void
    {
        Exceptions::fake();
        $order = $this->orderThatCanMove();
        $this->theHistoryCannotBeWritten(WorkflowStateTransition::class);

        try {
            $order->transitionTo('processing');
            $this->fail('The transition must fail with its history.');
        } catch (TransitionHistoryFailedException $failed) {
            $this->assertSame('pending', $failed->from);
            $this->assertSame('processing', $failed->to);
            $this->assertStringContainsString('The disk is full', $failed->getPrevious()?->getMessage() ?? '');
        }

        $this->assertSame('pending', Order::query()->findOrFail($order->getKey())->getRawOriginal('state'), 'The record stays where it was.');
        Exceptions::assertNothingReported();
    }

    public function test_a_history_written_halfway_is_taken_back_with_the_move(): void
    {
        $order = $this->orderThatCanMove();
        $this->theHistoryCannotBeWritten(WorkflowTransitionSnapshot::class);

        try {
            $order->transitionTo('processing');
            $this->fail('The transition must fail with its snapshot.');
        } catch (TransitionHistoryFailedException) {
        }

        $this->assertSame('pending', Order::query()->findOrFail($order->getKey())->getRawOriginal('state'));
        $this->assertSame(0, WorkflowStateTransition::query()->where('transitionable_id', $order->getKey())->count(), 'No row of history without its snapshots.');
    }

    public function test_an_action_in_the_state_fails_with_its_history_and_leaves_nothing_behind(): void
    {
        $workflow = $this->createTestWorkflow();
        $this->createWorkflowState($workflow, ['name' => 'active']);

        $action = WorkflowTransition::create([
            'workflow_id' => $workflow->id,
            'from_state_id' => null,
            'to_state_id' => null,
            'name' => 'mark_processed',
            'label' => 'Mark Processed',
        ]);

        WorkflowTransitionSideEffect::create([
            'transition_id' => $action->id,
            'effect_type' => 'set_timestamp',
            'field_name' => 'processed_at',
            'value_expression' => 'now',
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $order = $this->createOrder(['state' => 'active']);
        $this->theHistoryCannotBeWritten(WorkflowTransitionSnapshot::class);

        try {
            $order->executeAction('mark_processed');
            $this->fail('The action must fail with its history.');
        } catch (TransitionHistoryFailedException $failed) {
            $this->assertSame('active', $failed->from);
            $this->assertSame('active', $failed->to);
        }

        $this->assertNull(Order::query()->findOrFail($order->getKey())->processed_at, 'The effects of the action do not run.');
        $this->assertSame(0, WorkflowStateTransition::query()->where('transitionable_id', $order->getKey())->count(), 'No row of history without its snapshots.');
    }

    public function test_a_code_first_move_fails_with_its_history_and_is_taken_back(): void
    {
        $order = $this->createOrder();
        $order->state = new PendingState($order);
        $order->save();
        $order->refresh();
        $this->assertInstanceOf(PendingState::class, $order->state);
        $this->theHistoryCannotBeWritten(WorkflowTransitionSnapshot::class);

        try {
            $order->transitionTo(ProcessingState::class);
            $this->fail('The transition must fail with its history.');
        } catch (TransitionHistoryFailedException $failed) {
            $this->assertSame(ProcessingState::class, $failed->to);
        }

        $this->assertInstanceOf(PendingState::class, Order::query()->findOrFail($order->getKey())->state, 'The record stays where it was.');
        $this->assertSame(0, WorkflowStateTransition::query()->where('transitionable_id', $order->getKey())->count());
    }

    public function test_a_history_that_is_written_moves_the_record_as_always(): void
    {
        $order = $this->orderThatCanMove();

        $order->transitionTo('processing');

        $this->assertSame('processing', Order::query()->findOrFail($order->getKey())->getRawOriginal('state'));
        $this->assertTransitionLogged($order, 'pending', 'processing');
    }

    private function orderThatCanMove(): Order
    {
        $workflow = $this->createTestWorkflow();
        $pending = $this->createWorkflowState($workflow, ['name' => 'pending']);
        $processing = $this->createWorkflowState($workflow, ['name' => 'processing']);
        $this->createWorkflowTransition($workflow, $pending, $processing);

        return $this->createOrder(['state' => 'pending']);
    }

    /** @param  array<string, mixed>  $data */
    private function createOrder(array $data = []): Order
    {
        return Order::create(array_merge([
            'order_number' => 'ORD-HF-'.uniqid(),
            'customer_name' => 'Test Customer',
            'total_amount' => 100.00,
        ], $data));
    }

    /** @param  class-string<Model>  $model */
    private function theHistoryCannotBeWritten(string $model): void
    {
        $model::creating(static function (): never {
            throw new \RuntimeException('The disk is full');
        });
    }
}
