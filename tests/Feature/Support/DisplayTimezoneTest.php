<?php

namespace RoBYCoNTe\FilamentFlow\Tests\Feature\Support;

use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RoBYCoNTe\FilamentFlow\Models\WorkflowOwnerChange;
use RoBYCoNTe\FilamentFlow\Models\WorkflowStateTransition;
use RoBYCoNTe\FilamentFlow\Support\OwnershipHistory;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\Livewire\RecordDetailsHost;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\Models\Order;
use RoBYCoNTe\FilamentFlow\Tests\TestCase;

/**
 * The dates the package writes out follow the display timezone of Filament
 * (`FilamentTimezone::set()`), as the columns and the fields of Filament do. A host that sets
 * nothing reads them in the timezone of the application, as it always did.
 *
 * The moment of every test is 23:30 UTC of the last day of the year: already the new year east
 * of Greenwich, still the afternoon west of it.
 */
class DisplayTimezoneTest extends TestCase
{
    private const MOMENT = '2026-12-31 23:30:00';

    /** @return array<string,array{0:?string,1:string,2:string}> */
    public static function hosts(): array
    {
        return [
            'a host that sets nothing' => [null, '31/12/2026 23:30', '31 Dec 2026 23:30'],
            'a host in Rome' => ['Europe/Rome', '01/01/2027 00:30', '1 Jan 2027 00:30'],
            'a host in New York' => ['America/New_York', '31/12/2026 18:30', '31 Dec 2026 18:30'],
        ];
    }

    #[DataProvider('hosts')]
    public function test_the_history_of_the_holders_says_when_in_the_time_of_the_host(?string $timezone, string $numeric, string $spelled): void
    {
        $this->hostIn($timezone);

        $user = $this->createTestUser(['name' => 'Mario Rossi', 'email' => 'mario@test.com']);
        $order = $this->order();

        $change = WorkflowOwnerChange::create([
            'changeable_type' => $order->getMorphClass(),
            'changeable_id' => $order->getKey(),
            'from_user_id' => $user->id,
            'to_user_id' => $user->id,
            'changed_by' => $user->id,
            'retention' => 'none',
            'changed_at' => Carbon::parse(self::MOMENT, 'UTC'),
        ]);

        $this->assertSame($spelled, OwnershipHistory::describe($change->fresh())['at']);
    }

    #[DataProvider('hosts')]
    public function test_an_annotation_says_when_in_the_time_of_the_host(?string $timezone, string $numeric): void
    {
        $this->hostIn($timezone);

        $html = view('filament-flow::partials.annotations', [
            'annotations' => ['protocol' => ['label' => 'Protocol', 'value' => 'P-1', 'at' => '2026-12-31T23:30:00+00:00']],
            'dateTimeFormat' => 'd/m/Y H:i',
        ])->render();

        $this->assertStringContainsString($numeric, $html);
    }

    #[DataProvider('hosts')]
    public function test_the_timeline_says_when_in_the_time_of_the_host_and_keeps_the_machine_date_in_utc(?string $timezone, string $numeric): void
    {
        $this->hostIn($timezone);

        $order = $this->order();
        $workflow = $this->createTestWorkflow();
        $pending = $this->createWorkflowState($workflow, ['name' => 'pending', 'label' => 'Pending', 'is_initial' => true, 'sort_order' => 0]);
        $processing = $this->createWorkflowState($workflow, ['name' => 'processing', 'label' => 'Processing', 'sort_order' => 1]);
        $transition = $this->createWorkflowTransition($workflow, $pending, $processing, ['name' => 'start', 'label' => 'Start']);

        $row = new WorkflowStateTransition;
        $row->forceFill([
            'transitionable_type' => Order::class,
            'transitionable_id' => $order->id,
            'workflow_id' => $workflow->id,
            'transition_id' => $transition->id,
            'from_state' => 'pending',
            'to_state' => 'processing',
            'from_state_label' => 'Pending',
            'to_state_label' => 'Processing',
            'is_visible' => true,
            'created_at' => Carbon::parse(self::MOMENT, 'UTC'),
        ])->save();

        app()->setLocale('it');

        Livewire::test(RecordDetailsHost::class, ['orderId' => $order->id])
            ->assertSee($numeric)
            ->assertSeeHtml('datetime="2026-12-31T23:30:00+00:00"');
    }

    private function hostIn(?string $timezone): void
    {
        if ($timezone !== null) {
            FilamentTimezone::set($timezone);
        }
    }

    private function order(): Order
    {
        return Order::create([
            'order_number' => 'ORD-TZ-001',
            'customer_name' => 'Test Customer',
            'total_amount' => 100.00,
            'state' => 'pending',
        ]);
    }
}
