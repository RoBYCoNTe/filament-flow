<?php

namespace RoBYCoNTe\FilamentFlow\Tests\Feature\Definition;

use InvalidArgumentException;
use RoBYCoNTe\FilamentFlow\Definition\Planning\WorkflowPlanner;
use RoBYCoNTe\FilamentFlow\Definition\State;
use RoBYCoNTe\FilamentFlow\Definition\Transition;
use RoBYCoNTe\FilamentFlow\Definition\TransitionField;
use RoBYCoNTe\FilamentFlow\Definition\TransitionPermission;
use RoBYCoNTe\FilamentFlow\Definition\ValidationRule;
use RoBYCoNTe\FilamentFlow\Definition\WorkflowApplier;
use RoBYCoNTe\FilamentFlow\Definition\WorkflowDefinition;
use RoBYCoNTe\FilamentFlow\Models\Workflow;
use RoBYCoNTe\FilamentFlow\Models\WorkflowTransition;
use RoBYCoNTe\FilamentFlow\Services\TransitionFormService;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\Models\Order;
use RoBYCoNTe\FilamentFlow\Tests\TestCase;

/**
 * A transition declared in code says who may walk it and what its dialog asks for — including
 * the values that go somewhere, such as the people the record is assigned to.
 *
 * Both lived only in the tables until now: a workflow written in code could not express them, and
 * applying it wiped the fields it did not know of. They are part of the declaration now, applied,
 * planned, exported and read back like the rest of it.
 */
class TransitionPermissionsAndFieldsTest extends TestCase
{
    public function test_a_role_permission_keeps_the_roles_it_names(): void
    {
        $permission = TransitionPermission::roles('Super Admin', ' Reviewer ');

        $this->assertSame([
            'permission_type' => 'role',
            'permission_value' => 'Super Admin,Reviewer',
            'require_all' => false,
            'metadata' => [],
        ], $permission->toArray());
    }

    public function test_a_role_permission_needs_a_role(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TransitionPermission::roles(' ');
    }

    /** The roles are stored joined by commas: a comma inside one would split it in two. */
    public function test_a_role_with_a_comma_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TransitionPermission::roles('Sales, North');
    }

    public function test_a_permission_comes_back_from_its_array(): void
    {
        $permission = TransitionPermission::assigned()->requireAll();

        $this->assertSame($permission->toArray(), TransitionPermission::fromArray($permission->toArray())->toArray());
    }

    /** A field asks for its value and writes it nowhere, unless it says where. */
    public function test_a_field_is_ignored_by_default(): void
    {
        $field = TransitionField::make('notes', 'textarea')->label('Notes')->required()->rows(4)->toArray();

        $this->assertSame('ignore', $field['mapping_type']);
        $this->assertFalse($field['save_to_model']);
        $this->assertTrue($field['is_required']);
        $this->assertSame(['rows' => 4], $field['field_config']);
    }

    public function test_an_assignee_field_assigns_the_record(): void
    {
        $field = TransitionField::assignee('reviewers', 'reviewer')->toArray();

        $this->assertSame('assignee', $field['field_type']);
        $this->assertSame('assignment', $field['mapping_type']);
        $this->assertSame(['assignment_type' => 'reviewer'], $field['mapping_config']);
        $this->assertSame(['assignment_type' => 'reviewer'], $field['field_config']);
        $this->assertTrue($field['save_to_model']);
    }

    public function test_a_field_mapped_to_the_record_defaults_to_its_own_name(): void
    {
        $field = TransitionField::make('closed_on', 'date')->mapTo()->toArray();

        $this->assertSame('direct', $field['mapping_type']);
        $this->assertSame('closed_on', $field['model_attribute']);
        $this->assertTrue($field['save_to_model']);
    }

    public function test_a_transition_cannot_declare_the_same_field_twice(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Transition::make('pay', 'draft', 'paid')
            ->field(TransitionField::make('notes'))
            ->field(TransitionField::make('notes'))
            ->toArray();
    }

    /** A workflow that declares neither exports the same array it always did. */
    public function test_a_transition_without_fields_or_permissions_exports_no_such_keys(): void
    {
        $data = Transition::make('pay', 'draft', 'paid')->toArray();

        $this->assertArrayNotHasKey('fields', $data);
        $this->assertArrayNotHasKey('permissions', $data);
    }

    public function test_fields_and_permissions_survive_the_export_and_the_import(): void
    {
        $definition = $this->definition()
            ->transition(Transition::make('save', 'draft', 'draft')->withoutValidation()->validationRule(ValidationRule::make('amount')->rules('numeric')->message('A number.')));

        $this->assertSame($definition->toArray(), WorkflowDefinition::fromArray($definition->toArray())->toArray());
    }

    public function test_the_permissions_are_applied(): void
    {
        $transition = $this->apply($this->definition(), 'close');

        $this->assertSame(
            [['role', 'admin,manager', false], ['assignment', null, false]],
            $transition->permissions()->orderBy('id')->get()
                ->map(fn ($p): array => [$p->permission_type, $p->permission_value, (bool) $p->require_all])
                ->all(),
        );
    }

    /**
     * The dialog in the order it is drawn: the values the rules name, then the declared ones, then
     * the reason. The declared `notes` takes the place of the field its rule would have made.
     */
    public function test_the_dialog_holds_the_rule_fields_the_declared_fields_and_the_reason(): void
    {
        $transition = $this->apply($this->definition(), 'close');

        $fields = $transition->fields()->orderBy('sort_order')->get();

        $this->assertSame(['amount', 'notes', 'reviewers', 'reason'], $fields->pluck('field_name')->all());

        $notes = $fields->firstWhere('field_name', 'notes');
        $this->assertSame('textarea', $notes->field_type);
        $this->assertSame('ignore', $notes->mapping_type);
        $this->assertSame(['rows' => 4], $notes->field_config);

        $reviewers = $fields->firstWhere('field_name', 'reviewers');
        $this->assertSame('assignment', $reviewers->mapping_type);
        $this->assertTrue((bool) $reviewers->save_to_model);

        // The rule on `notes` is still a rule: the engine keeps enforcing it.
        $this->assertSame(['amount', 'notes'], $transition->validationRules()->orderBy('sort_order')->pluck('field_name')->all());
    }

    /** Applying again what was just applied finds nothing to do. */
    public function test_a_workflow_just_applied_plans_no_change(): void
    {
        $definition = $this->definition();
        $this->apply($definition, 'close');

        $plan = (new WorkflowPlanner)->plan($definition, Workflow::query()->firstOrFail());

        $this->assertTrue($plan->isClean());
    }

    public function test_a_changed_permission_is_a_change_and_the_apply_writes_it(): void
    {
        $this->apply($this->definition(), 'close');

        $narrowed = $this->definition(permissions: [TransitionPermission::roles('admin')]);

        $plan = (new WorkflowPlanner)->plan($narrowed, Workflow::query()->firstOrFail());
        $this->assertCount(1, $plan->changesOf('updated_transition'));

        $transition = $this->apply($narrowed, 'close');
        $this->assertSame(['admin'], $transition->permissions()->pluck('permission_value')->all());
    }

    public function test_a_changed_field_is_a_change(): void
    {
        $this->apply($this->definition(), 'close');

        $moved = $this->definition(reviewers: TransitionField::assignee('reviewers', 'secondary')->label('Reviewers'));

        $plan = (new WorkflowPlanner)->plan($moved, Workflow::query()->firstOrFail());

        $this->assertCount(1, $plan->changesOf('updated_transition'));
    }

    /** The permission declared in code is the one the record obeys. */
    public function test_the_declared_permission_decides_who_may_walk_the_transition(): void
    {
        $this->apply($this->definition(permissions: [TransitionPermission::roles('admin')]), 'close');

        $admin = $this->createTestUser(['role' => 'admin']);
        $editor = $this->createTestUser(['email' => 'editor@test.com', 'role' => 'editor']);
        $order = $this->createOrder();

        $this->assertTrue($order->asUser($admin)->canTransitionTo('closed'));
        $this->assertFalse($order->asUser($editor)->canTransitionTo('closed'));
    }

    /** The people chosen in the dialog become the assignees of the record. */
    public function test_the_declared_assignee_field_assigns_the_record(): void
    {
        $transition = $this->apply($this->definition(), 'close');

        $reviewer = $this->createTestUser(['email' => 'reviewer@test.com']);
        $order = $this->createOrder();

        app(TransitionFormService::class)->applyTransitionDataToModel($order, $transition, ['reviewers' => [$reviewer->id]]);

        $this->assertTrue($order->isAssignedTo($reviewer));
    }

    /**
     * @param  list<TransitionPermission>|null  $permissions
     */
    private function definition(?array $permissions = null, ?TransitionField $reviewers = null): WorkflowDefinition
    {
        return WorkflowDefinition::make('order', Order::class)
            ->state(State::make('draft', 'Draft')->initial()->color('gray'))
            ->state(State::make('closed', 'Closed')->final()->color('success'))
            ->transition(
                Transition::make('close', 'draft', 'closed')
                    ->label('Close')
                    ->requiresReason()
                    ->validationRule(ValidationRule::make('amount')->rules(['required', 'numeric']))
                    ->validationRule(ValidationRule::make('notes')->rules(['required']))
                    ->field(TransitionField::make('notes', 'textarea')->label('Notes')->required()->rows(4))
                    ->field($reviewers ?? TransitionField::assignee('reviewers')->label('Reviewers'))
                    ->permissions($permissions ?? [
                        TransitionPermission::roles('admin', 'manager'),
                        TransitionPermission::assigned(),
                    ]),
            );
    }

    private function apply(WorkflowDefinition $definition, string $transition): WorkflowTransition
    {
        $workflow = app(WorkflowApplier::class)->apply(Order::class, null, $definition);

        return WorkflowTransition::query()->where('workflow_id', $workflow->id)->where('name', $transition)->firstOrFail();
    }

    private function createOrder(): Order
    {
        return Order::create([
            'order_number' => 'ORD-DSL-'.uniqid(),
            'customer_name' => 'Test Customer',
            'total_amount' => 100.00,
            'state' => 'draft',
        ]);
    }
}
