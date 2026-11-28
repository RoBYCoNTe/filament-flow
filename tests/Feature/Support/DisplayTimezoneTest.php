<?php

namespace RoBYCoNTe\FilamentFlow\Tests\Feature\Support;

use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RoBYCoNTe\FilamentFlow\Models\WorkflowOwnerChange;
use RoBYCoNTe\FilamentFlow\Models\WorkflowStateTransition;
use RoBYCoNTe\FilamentFlow\Services\ScheduledCheckRunner;
use RoBYCoNTe\FilamentFlow\Support\OpenRequest;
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

    /** @return array<string,array{0:?string,1:string}> */
    public static function writtenTerms(): array
    {
        // A term written with no timezone, "2026-12-31 18:00:00": the moment it is, in UTC.
        return [
            'a host that sets nothing' => [null, '2026-12-31T18:00:00+00:00'],
            'a host in Rome' => ['Europe/Rome', '2026-12-31T17:00:00+00:00'],
            'a host in New York' => ['America/New_York', '2026-12-31T23:00:00+00:00'],
        ];
    }

    #[DataProvider('writtenTerms')]
    public function test_a_term_written_with_no_timezone_is_the_hour_of_the_host(?string $timezone, string $moment): void
    {
        $this->hostIn($timezone);

        $this->assertSame($moment, OpenRequest::parseDate('2026-12-31 18:00:00')?->toIso8601String());
    }

    #[DataProvider('writtenTerms')]
    public function test_a_term_written_with_its_timezone_is_taken_as_written(?string $timezone): void
    {
        $this->hostIn($timezone);

        $this->assertSame('2026-12-31T17:00:00+00:00', OpenRequest::parseDate('2026-12-31T18:00:00+01:00')?->toIso8601String());
        $this->assertSame('2026-12-31T18:00:00+00:00', OpenRequest::parseDate('2026-12-31T18:00:00Z')?->toIso8601String());
    }

    #[DataProvider('hosts')]
    public function test_a_request_turned_into_an_array_keeps_its_moments(?string $timezone): void
    {
        $this->hostIn($timezone);

        $request = new OpenRequest(
            transitionName: 'request_integration',
            label: 'Request an integration',
            fromState: 'under_review',
            toState: 'integration_requested',
            toStateLabel: 'Integration requested',
            note: null,
            deadline: Carbon::parse('2027-01-10 23:30:00', 'UTC'),
            requestedAt: Carbon::parse(self::MOMENT, 'UTC'),
            requestedBy: 'Mario Rossi',
            answeredAt: Carbon::parse('2027-01-05 23:30:00', 'UTC'),
        );

        $array = $request->toArray();

        $this->assertSame('2027-01-10T23:30:00+00:00', $array['deadline']);
        $this->assertSame('2026-12-31T23:30:00+00:00', $array['requested_at']);
        $this->assertSame('2027-01-05T23:30:00+00:00', $array['answered_at']);

        // Read back, each one is the moment it was.
        $this->assertTrue($request->requestedAt->equalTo(OpenRequest::parseDate($array['requested_at'])));
        $this->assertTrue($request->answeredAt->equalTo(OpenRequest::parseDate($array['answered_at'])));
    }

    public function test_what_is_not_a_date_is_no_term(): void
    {
        $this->assertNull(OpenRequest::parseDate(null));
        $this->assertNull(OpenRequest::parseDate(''));
        $this->assertNull(OpenRequest::parseDate('not a date'));
    }

    /** @return array<string,array{0:?string,1:string}> */
    public static function calendars(): array
    {
        return [
            'a host that sets nothing' => [null, 'UTC'],
            'a host in Rome' => ['Europe/Rome', 'Europe/Rome'],
            'a host in New York' => ['America/New_York', 'America/New_York'],
        ];
    }

    #[DataProvider('calendars')]
    public function test_a_term_that_falls_today_is_zero_days_away_until_the_day_of_the_host_ends(?string $timezone, string $calendar): void
    {
        $this->hostIn($timezone);

        $request = $this->requestDue(Carbon::parse('2026-12-31 23:59:59', $calendar)->utc());

        $lateEvening = Carbon::parse('2026-12-31 23:30:00', $calendar)->utc();
        $earlyMorning = Carbon::parse('2026-12-31 00:30:00', $calendar)->utc();
        $dayBefore = Carbon::parse('2026-12-30 23:30:00', $calendar)->utc();
        $dayAfter = Carbon::parse('2027-01-01 00:30:00', $calendar)->utc();

        $this->assertSame(0, $request->daysRemaining($lateEvening));
        $this->assertSame(0, $request->daysRemaining($earlyMorning));
        $this->assertSame(1, $request->daysRemaining($dayBefore));
        $this->assertSame(-1, $request->daysRemaining($dayAfter));

        $this->assertFalse($request->isOverdue($lateEvening));
        $this->assertTrue($request->isOverdue($dayAfter));
    }

    public function test_counting_the_days_moves_neither_the_term_nor_the_moment_handed_in(): void
    {
        $request = $this->requestDue(Carbon::parse('2026-12-31 18:00:00', 'UTC'));
        $now = Carbon::parse('2026-12-31 09:00:00', 'UTC');

        $request->daysRemaining($now);

        $this->assertSame('2026-12-31T18:00:00+00:00', $request->deadline->toIso8601String());
        $this->assertSame('2026-12-31T09:00:00+00:00', $now->toIso8601String());
        $this->assertFalse($request->isOverdue($now), 'The term is at six in the evening, not at midnight.');
    }

    #[DataProvider('calendars')]
    public function test_a_check_on_the_same_day_fires_on_the_day_of_the_host(?string $timezone, string $calendar): void
    {
        $this->hostIn($timezone);

        // A day with no time: the 31st, wherever the host is.
        $order = $this->order();
        $order->forceFill(['estimated_delivery' => '2026-12-31'])->save();
        $order->refresh();

        $sameDay = ['field' => 'estimated_delivery', 'offset_days' => 0, 'operator' => '='];

        $this->assertTrue($this->checkAt('2026-12-31 00:30:00', $calendar, $order, $sameDay));
        $this->assertTrue($this->checkAt('2026-12-31 23:30:00', $calendar, $order, $sameDay));
        $this->assertFalse($this->checkAt('2026-12-30 23:30:00', $calendar, $order, $sameDay));
        $this->assertFalse($this->checkAt('2027-01-01 00:30:00', $calendar, $order, $sameDay));
    }

    #[DataProvider('calendars')]
    public function test_a_check_two_days_before_starts_at_the_midnight_of_the_host(?string $timezone, string $calendar): void
    {
        $this->hostIn($timezone);

        $order = $this->order();
        $order->forceFill(['estimated_delivery' => '2026-12-31'])->save();
        $order->refresh();

        $twoDaysBefore = ['field' => 'estimated_delivery', 'offset_days' => -2, 'operator' => '<='];

        $this->assertFalse($this->checkAt('2026-12-28 23:30:00', $calendar, $order, $twoDaysBefore));
        $this->assertTrue($this->checkAt('2026-12-29 00:30:00', $calendar, $order, $twoDaysBefore));
    }

    public function test_a_check_on_a_moment_compares_the_moment(): void
    {
        FilamentTimezone::set('Europe/Rome');

        $order = $this->order();
        $order->forceFill(['shipped_at' => Carbon::parse('2026-12-31 12:00:00', 'UTC')])->save();
        $order->refresh();

        $passed = ['field' => 'shipped_at', 'offset_days' => 0, 'operator' => '<='];

        $this->assertFalse($this->checkAt('2026-12-31 11:59:00', 'UTC', $order, $passed));
        $this->assertTrue($this->checkAt('2026-12-31 12:01:00', 'UTC', $order, $passed));
    }

    /** @param array<string,mixed> $config */
    private function checkAt(string $moment, string $calendar, Order $order, array $config): bool
    {
        // The clock of the server runs in UTC: a clock frozen in another timezone would lend that
        // timezone to the dates the model reads, and hide what a real server does.
        $this->travelTo(Carbon::parse($moment, $calendar)->utc());

        $evaluate = new ReflectionMethod(ScheduledCheckRunner::class, 'evaluateDateOffset');

        return $evaluate->invoke(app(ScheduledCheckRunner::class), $order, $config);
    }

    private function requestDue(Carbon $deadline): OpenRequest
    {
        return new OpenRequest(
            transitionName: 'request_integration',
            label: 'Request an integration',
            fromState: 'under_review',
            toState: 'integration_requested',
            toStateLabel: 'Integration requested',
            note: null,
            deadline: $deadline,
            requestedAt: Carbon::parse('2026-12-01 09:00:00', 'UTC'),
            requestedBy: 'Mario Rossi',
        );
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
