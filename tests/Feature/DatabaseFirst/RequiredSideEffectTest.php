<?php

namespace RoBYCoNTe\FilamentFlow\Tests\Feature\DatabaseFirst;

use Illuminate\Support\Facades\Exceptions;
use RoBYCoNTe\FilamentFlow\Contracts\RequiredSideEffect;
use RoBYCoNTe\FilamentFlow\Exceptions\SideEffectFailedException;
use RoBYCoNTe\FilamentFlow\Models\WorkflowStateTransition;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransition;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransitionSideEffect;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\Models\Order;
use RoBYCoNTe\FilamentFlow\Tests\TestCase;

/**
 * An effect the transition cannot do without — a protocol number, a copy of the record — fails the
 * transition when it fails: the record stays where it was, with nothing of the move. Any other
 * effect is reported and the move goes on, as it always did.
 */
class RequiredSideEffectTest extends TestCase
{
    public function test_a_required_effect_that_fails_fails_the_transition_and_leaves_nothing_behind(): void
    {
        Exceptions::fake();

        $order = $this->orderWith([
            ['set_field', 'notes', 'Written before the failure'],
            ['custom_class', '_unused', FailingRequiredEffect::class],
        ]);

        try {
            $order->transitionTo('processing');
            $this->fail('The transition must fail with its required effect.');
        } catch (SideEffectFailedException $failed) {
            $this->assertSame(FailingRequiredEffect::class, $failed->effect);
            $this->assertInstanceOf(\RuntimeException::class, $failed->getPrevious());
            $this->assertStringContainsString('The protocol does not answer', $failed->getPrevious()->getMessage());
        }

        $stored = Order::query()->findOrFail($order->getKey());

        $this->assertSame('pending', $stored->getRawOriginal('state'), 'The record stays where it was.');
        $this->assertNotSame('Written before the failure', $stored->notes, 'The effects already applied go with it.');
        $this->assertSame(0, WorkflowStateTransition::query()->where('transitionable_id', $order->getKey())->where('to_state', 'processing')->count(), 'No history of a move that did not happen.');
        Exceptions::assertNothingReported();
    }

    public function test_an_optional_effect_that_fails_is_reported_and_the_move_goes_on(): void
    {
        Exceptions::fake();

        $order = $this->orderWith([
            ['custom_class', '_unused', FailingOptionalEffect::class],
            ['set_field', 'notes', 'Written after the failure'],
        ]);

        $order->transitionTo('processing');

        $stored = Order::query()->findOrFail($order->getKey());

        $this->assertSame('processing', $stored->getRawOriginal('state'));
        $this->assertSame('Written after the failure', $stored->notes);
        Exceptions::assertReported(fn (\RuntimeException $e): bool => $e->getMessage() === 'Not essential');
    }

    public function test_a_required_effect_that_works_moves_the_record_as_always(): void
    {
        $order = $this->orderWith([['custom_class', '_unused', WorkingRequiredEffect::class]]);

        $order->transitionTo('processing');

        $stored = Order::query()->findOrFail($order->getKey());

        $this->assertSame('processing', $stored->getRawOriginal('state'));
        $this->assertSame('Protocol 42', $stored->notes);
    }

    /** @param  list<array{0: string, 1: string, 2: ?string}>  $effects */
    private function orderWith(array $effects): Order
    {
        $workflow = $this->createTestWorkflow();
        $pending = $this->createWorkflowState($workflow, ['name' => 'pending']);
        $processing = $this->createWorkflowState($workflow, ['name' => 'processing']);
        $transition = $this->createWorkflowTransition($workflow, $pending, $processing);

        foreach ($effects as $sort => [$type, $field, $value]) {
            WorkflowTransitionSideEffect::create([
                'transition_id' => $transition->id,
                'effect_type' => $type,
                'field_name' => $field,
                'value_expression' => $value,
                'sort_order' => $sort,
                'is_active' => true,
            ]);
        }

        $this->assertInstanceOf(WorkflowTransition::class, $transition);

        return Order::create([
            'order_number' => 'ORD-'.uniqid(),
            'customer_name' => 'Test Customer',
            'customer_email' => 'test@example.com',
            'total_amount' => 100.00,
            'state' => 'pending',
            'notes' => 'Original',
        ]);
    }
}

class FailingRequiredEffect implements RequiredSideEffect
{
    public function execute($model): void
    {
        throw new \RuntimeException('The protocol does not answer');
    }
}

class FailingOptionalEffect
{
    public function execute($model): void
    {
        throw new \RuntimeException('Not essential');
    }
}

class WorkingRequiredEffect implements RequiredSideEffect
{
    public function execute($model): void
    {
        $model->notes = 'Protocol 42';
    }
}
