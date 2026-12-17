<?php

namespace RoBYCoNTe\FilamentFlow\Tests\Feature\Support;

use Illuminate\Database\Eloquent\Model;
use RoBYCoNTe\FilamentFlow\Contracts\ProvidesRequestScopeDependents;
use RoBYCoNTe\FilamentFlow\Contracts\ResolvesRequestScope;
use RoBYCoNTe\FilamentFlow\Definition\RequestScope;
use RoBYCoNTe\FilamentFlow\Definition\Transition;
use RoBYCoNTe\FilamentFlow\Models\WorkflowStateTransition;
use RoBYCoNTe\FilamentFlow\Support\RequestScopeRecorder;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\Models\Order;
use RoBYCoNTe\FilamentFlow\Tests\TestCase;

/**
 * A request opens, with the fields the requester picked, the ones a change of them brings into view: the host tells
 * which they are, the request still decides what may be opened, and the history keeps the pick as it was made.
 */
class RequestScopeDependentsTest extends TestCase
{
    public function test_without_a_host_a_request_opens_what_was_picked(): void
    {
        $order = $this->orderWithAnOpenRequest(['customer_name']);

        $this->assertSame(['customer_name'], $this->openPaths($order));
    }

    public function test_the_dependents_the_host_names_open_with_the_pick(): void
    {
        $this->dependents(['customer_name' => ['notes', 'total_amount']]);

        $order = $this->orderWithAnOpenRequest(['customer_name']);

        $this->assertSame(['customer_name', 'notes', 'total_amount'], $this->openPaths($order));
    }

    public function test_a_dependent_the_request_does_not_allow_stays_closed(): void
    {
        $this->dependents(['customer_name' => ['notes', 'internal.flag']]);

        $order = $this->orderWithAnOpenRequest(['customer_name']);

        $this->assertSame(['customer_name', 'notes'], $this->openPaths($order));
    }

    public function test_the_history_keeps_the_pick_and_not_the_dependents(): void
    {
        $this->dependents(['customer_name' => ['notes']]);

        $order = $this->orderWithAnOpenRequest(['customer_name']);

        $entry = WorkflowStateTransition::query()->forRecord($order)->latest('id')->firstOrFail();

        $this->assertSame(['customer_name'], $entry->metadata?->custom_data['request_scope']['paths'] ?? null);
    }

    /** @param array<string, list<string>> $map the dependents of each path */
    private function dependents(array $map): void
    {
        $this->app->bind(ProvidesRequestScopeDependents::class, fn (): ProvidesRequestScopeDependents => new class($map) implements ProvidesRequestScopeDependents
        {
            /** @param array<string, list<string>> $map */
            public function __construct(private readonly array $map) {}

            public function dependentsOf(Model $record, array $paths): array
            {
                return array_merge(...array_map(fn (string $path): array => $this->map[$path] ?? [], $paths));
            }
        });
    }

    /** @param list<string> $picked */
    private function orderWithAnOpenRequest(array $picked): Order
    {
        $workflow = $this->createTestWorkflow();
        $review = $this->createWorkflowState($workflow, ['name' => 'under_review', 'is_initial' => true]);
        $requested = $this->createWorkflowState($workflow, ['name' => 'integration_requested']);

        $declared = Transition::make('request_integration', 'under_review', 'integration_requested')
            ->opensRequest()
            ->withRequestScope(RequestScope::make()
                ->additive()
                ->editableFields(only: ['customer_name', 'notes', 'total_amount'])
                ->answeredBy('reviewer'))
            ->toArray();

        $this->createWorkflowTransition($workflow, $review, $requested, [
            'name' => 'request_integration',
            'metadata' => $declared['metadata'],
        ]);

        $order = Order::create([
            'order_number' => 'ORD-SCOPE-'.uniqid(),
            'customer_name' => 'Test Customer',
            'total_amount' => 100.00,
            'state' => 'under_review',
        ]);
        $order->transitionTo('integration_requested', [RequestScopeRecorder::PAYLOAD_KEY => ['paths' => $picked]]);

        return $order->fresh();
    }

    /** @return list<string> */
    private function openPaths(Order $order): array
    {
        $scope = app(ResolvesRequestScope::class)->scopeFor($order, $this->createTestUser(), ['reviewer']);

        return $scope['paths'] ?? [];
    }
}
