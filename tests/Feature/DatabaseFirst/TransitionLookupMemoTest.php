<?php

namespace RoBYCoNTe\FilamentFlow\Tests\Feature\DatabaseFirst;

use Illuminate\Support\Facades\DB;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransition;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransitionPermission;
use RoBYCoNTe\FilamentFlow\Support\Memo;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\Models\Order;
use RoBYCoNTe\FilamentFlow\Tests\TestCase;

/**
 * A list asks, for every row, whether the step from its state to another is allowed: the states, the step and
 * what the step asks of the person are the same for every row, so a request reads them once. What changes
 * while the request lives (a permission added, a step removed) is read again at once.
 */
class TransitionLookupMemoTest extends TestCase
{
    private WorkflowTransition $transition;

    protected function setUp(): void
    {
        parent::setUp();

        $workflow = $this->createTestWorkflow();
        $from = $this->createWorkflowState($workflow, ['name' => 'pending']);
        $to = $this->createWorkflowState($workflow, ['name' => 'processing']);
        $this->transition = $this->createWorkflowTransition($workflow, $from, $to);
    }

    private function queriesTouching(string $fragment, callable $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return count(array_filter($log, static fn (array $q): bool => str_contains($q['query'], $fragment)));
    }

    public function test_the_rows_of_a_list_cost_one_read_of_states_steps_and_permissions(): void
    {
        WorkflowTransitionPermission::create([
            'transition_id' => $this->transition->id,
            'permission_type' => 'role',
            'permission_value' => 'admin',
        ]);
        $admin = $this->createTestUser(['role' => 'admin']);
        $orders = collect(range(1, 20))->map(fn (int $i) => $this->createOrder(['state' => 'pending', 'order_number' => "ORD-{$i}"]));

        $orders->first()->asUser($admin)->canTransitionTo('processing');

        foreach (['workflow_states' => 0, 'workflow_transitions' => 0, 'workflow_transition_permissions' => 0] as $table => $expected) {
            $reads = $this->queriesTouching('"'.$table.'"', function () use ($orders, $admin): void {
                $orders->each(fn (Order $order) => $order->asUser($admin)->canTransitionTo('processing'));
            });

            $this->assertSame($expected, $reads, "[{$table}] is read again for every row");
        }
    }

    public function test_a_permission_added_meanwhile_is_seen_by_the_next_question(): void
    {
        $editor = $this->createTestUser(['email' => 'editor@test.com', 'role' => 'editor']);
        $order = $this->createOrder(['state' => 'pending']);

        $this->assertTrue($order->asUser($editor)->canTransitionTo('processing'));

        WorkflowTransitionPermission::create([
            'transition_id' => $this->transition->id,
            'permission_type' => 'role',
            'permission_value' => 'admin',
        ]);

        $this->assertFalse($order->asUser($editor)->canTransitionTo('processing'));
    }

    public function test_a_step_removed_meanwhile_is_not_offered_any_more(): void
    {
        $order = $this->createOrder(['state' => 'pending']);

        $this->assertTrue($order->canTransitionTo('processing'));

        $this->transition->delete();

        $this->assertFalse($order->canTransitionTo('processing'));
    }

    public function test_with_the_memory_off_every_question_is_worked_out_again(): void
    {
        config()->set('filament-flow.memo.enabled', false);
        Memo::instance()->flush();
        $order = $this->createOrder(['state' => 'pending']);
        $order->canTransitionTo('processing');

        $reads = $this->queriesTouching('"workflow_transitions"', fn () => $order->canTransitionTo('processing'));

        $this->assertGreaterThan(0, $reads);
    }

    /** @param array<string,mixed> $data */
    private function createOrder(array $data = []): Order
    {
        return Order::create(array_merge([
            'order_number' => 'ORD-MEMO-'.uniqid(),
            'customer_name' => 'Test Customer',
            'total_amount' => 100.00,
        ], $data));
    }
}
