<?php

namespace RoBYCoNTe\FilamentFlow\Tests\Feature\DatabaseFirst;

use Illuminate\Support\Facades\DB;
use RoBYCoNTe\FilamentFlow\Models\WorkflowAssignment;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\Models\Order;
use RoBYCoNTe\FilamentFlow\Tests\TestCase;

/**
 * The questions about who holds a record (is this person assigned, does an override grant or refuse) are asked
 * many times for the same record: a request reads its assignments once. Whatever changes them while the request
 * lives, through a model or in bulk, is seen by the next question.
 */
class AssignmentLookupMemoTest extends TestCase
{
    private function order(): Order
    {
        return Order::create(['order_number' => 'ORD-'.uniqid(), 'customer_name' => 'Test', 'total_amount' => 1]);
    }

    private function reads(callable $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return count(array_filter($log, static fn (array $q): bool => str_contains($q['query'], 'workflow_assignments')));
    }

    public function test_many_questions_about_one_record_cost_one_read(): void
    {
        $user = $this->createTestUser();
        $order = $this->order();
        $order->assignWithOverrides($user, ['view' => true, 'edit' => false]);

        $reads = $this->reads(function () use ($order, $user): void {
            $this->assertTrue($order->isAssignedTo($user));
            $this->assertTrue($order->isAssignedTo($user, 'primary'));
            $this->assertFalse($order->isAssignedTo($user, 'viewer'));
            $this->assertTrue($order->hasAccessOverride($user, 'view'));
            $this->assertFalse($order->hasAccessOverride($user, 'edit'));
            $this->assertTrue($order->hasAccessDenial($user, 'edit'));
            $this->assertFalse($order->hasAccessDenial($user, 'transition'));
            $this->assertSame(['primary'], $order->getAssignmentTypesForUser($user));
        });

        $this->assertSame(1, $reads);
    }

    public function test_an_assignment_made_in_the_same_request_is_seen_at_once(): void
    {
        $user = $this->createTestUser();
        $order = $this->order();

        $this->assertFalse($order->isAssignedTo($user));

        $order->assignTo($user);

        $this->assertTrue($order->isAssignedTo($user));
    }

    public function test_the_commands_that_write_in_bulk_are_seen_at_once(): void
    {
        $user = $this->createTestUser();
        $other = $this->createTestUser(['email' => 'other@test.com']);
        $order = $this->order();
        $order->assignTo($user);

        $this->assertTrue($order->isAssignedTo($user));
        $order->unassignFrom($user);
        $this->assertFalse($order->isAssignedTo($user));

        $order->assignTo($user);
        $this->assertTrue($order->isAssignedTo($user));
        $order->reassign($user, $other);
        $this->assertFalse($order->isAssignedTo($user));
        $this->assertTrue($order->isAssignedTo($other));

        $order->syncAssignments([$user->id], 'primary');
        $this->assertTrue($order->isAssignedTo($user));
        $this->assertFalse($order->isAssignedTo($other));

        $order->clearAssignments();
        $this->assertFalse($order->isAssignedTo($user));
    }

    public function test_an_override_changed_in_bulk_is_seen_at_once(): void
    {
        $user = $this->createTestUser();
        $order = $this->order();
        $order->assignTo($user);

        $this->assertFalse($order->hasAccessOverride($user, 'edit'));
        $this->assertFalse($order->hasAccessDenial($user, 'edit'));

        $order->updateAccessOverrides($user, ['edit' => true]);
        $this->assertTrue($order->hasAccessOverride($user, 'edit'));

        $order->updateAccessOverrides($user, ['edit' => false]);
        $this->assertFalse($order->hasAccessOverride($user, 'edit'));
        $this->assertTrue($order->hasAccessDenial($user, 'edit'));
    }

    public function test_a_row_changed_through_its_model_is_seen_at_once(): void
    {
        $user = $this->createTestUser();
        $order = $this->order();
        $order->assignTo($user);
        $this->assertFalse($order->isAssignedTo($user, 'viewer'));

        WorkflowAssignment::query()->where('assignable_id', $order->id)->firstOrFail()->update(['assignment_type' => 'viewer']);

        $this->assertTrue($order->isAssignedTo($user, 'viewer'));
        $this->assertFalse($order->isAssignedTo($user, 'primary'));
    }

    public function test_the_records_do_not_share_their_answers(): void
    {
        $user = $this->createTestUser();
        $first = $this->order();
        $second = $this->order();
        $first->assignTo($user);

        $this->assertTrue($first->isAssignedTo($user));
        $this->assertFalse($second->isAssignedTo($user));
    }

    public function test_with_the_memo_off_every_question_reads_again(): void
    {
        config(['filament-flow.memo.enabled' => false]);
        $user = $this->createTestUser();
        $order = $this->order();
        $order->assignTo($user);

        $reads = $this->reads(function () use ($order, $user): void {
            $order->isAssignedTo($user);
            $order->isAssignedTo($user);
        });

        $this->assertSame(2, $reads);
    }
}
