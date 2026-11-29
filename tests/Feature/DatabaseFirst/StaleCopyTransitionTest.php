<?php

namespace RoBYCoNTe\FilamentFlow\Tests\Feature\DatabaseFirst;

use RoBYCoNTe\FilamentFlow\Exceptions\StaleStateException;
use RoBYCoNTe\FilamentFlow\Models\WorkflowStateTransition;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\Models\Order;
use RoBYCoNTe\FilamentFlow\Tests\TestCase;

/**
 * Two copies of the same record, read before either moved: the first moves it, the second still
 * believes it is where it was. The state is written only where it still is the one the copy read,
 * so the second move is refused, and leaves nothing behind.
 */
class StaleCopyTransitionTest extends TestCase
{
    public function test_a_copy_read_before_the_move_cannot_move_the_record_again(): void
    {
        [$first, $second] = $this->twoCopies();

        $first->transitionTo('processing');

        try {
            $second->transitionTo('processing', ['processing_notes' => 'From the stale copy']);
            $this->fail('A copy read before the move must not move the record again.');
        } catch (StaleStateException $refused) {
            $this->assertSame('pending', $refused->expected);
        }

        $stored = Order::query()->findOrFail($first->getKey());

        $this->assertSame('processing', $stored->getRawOriginal('state'));
        $this->assertNotSame('From the stale copy', $stored->processing_notes, 'What the refused move carried is not written.');
        $this->assertSame(1, WorkflowStateTransition::query()
            ->where('transitionable_type', $first->getMorphClass())
            ->where('transitionable_id', $first->getKey())
            ->where('to_state', 'processing')
            ->count(), 'The move is recorded once.');
    }

    public function test_a_copy_that_reads_the_record_again_moves_it_from_where_it_is(): void
    {
        [$first, $second] = $this->twoCopies();

        $first->transitionTo('processing');
        $second->refresh()->transitionTo('shipped');

        $this->assertSame('shipped', Order::query()->findOrFail($first->getKey())->getRawOriginal('state'));
    }

    public function test_a_move_that_stays_in_its_state_is_not_taken_for_a_stale_one(): void
    {
        $workflow = $this->createTestWorkflow();
        $pending = $this->createWorkflowState($workflow, ['name' => 'pending']);
        $this->createWorkflowTransition($workflow, $pending, $pending, ['name' => 'save']);

        $order = $this->createOrder(['state' => 'pending']);

        $order->transitionTo('pending');
        $order->transitionTo('pending');

        $this->assertSame('pending', $order->fresh()->getRawOriginal('state'));
    }

    /** @return array{0: Order, 1: Order} */
    private function twoCopies(): array
    {
        $workflow = $this->createTestWorkflow();
        $pending = $this->createWorkflowState($workflow, ['name' => 'pending']);
        $processing = $this->createWorkflowState($workflow, ['name' => 'processing']);
        $shipped = $this->createWorkflowState($workflow, ['name' => 'shipped']);
        $this->createWorkflowTransition($workflow, $pending, $processing);
        $this->createWorkflowTransition($workflow, $processing, $shipped);

        $order = $this->createOrder(['state' => 'pending']);

        return [Order::query()->findOrFail($order->getKey()), Order::query()->findOrFail($order->getKey())];
    }

    /** @param  array<string, mixed>  $attributes */
    private function createOrder(array $attributes): Order
    {
        return Order::create(array_merge([
            'order_number' => 'ORD-'.uniqid(),
            'customer_name' => 'Test Customer',
            'customer_email' => 'test@example.com',
            'total_amount' => 100.00,
        ], $attributes));
    }
}
