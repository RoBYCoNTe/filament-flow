<?php

namespace RoBYCoNTe\FilamentFlow\Definition;

/**
 * The fields the dialog of a transition is made of, as the rows of `workflow_transition_fields`.
 *
 * Three sources, in this order:
 *
 *  1. the validation rules of the transition: each rule that names a field asks for its value
 *     (formula rules stay out: nobody types a formula);
 *  2. the fields the transition declares (`Transition::field()`): how the value is filled in and
 *     where it goes — a declared field replaces the one a rule with the same name would make;
 *  3. the reason, when the transition requires one.
 *
 * The applier writes these rows and the planner compares the database with them: one place
 * decides what the dialog is, so the two can never disagree.
 */
final class TransitionFormFields
{
    /**
     * @return list<array{field_name: string, field_type: string, label: string, model_attribute: string|null, mapping_type: string, mapping_config: array<string,mixed>|null, is_required: bool, validation_rules: list<string>|null, field_config: array<string,mixed>|null, save_to_model: bool, sort_order: int}>
     */
    public static function rows(Transition $transition): array
    {
        $declared = [];

        foreach ($transition->formFields() as $field) {
            $declared[$field->name()] = $field->toArray();
        }

        $rows = [];

        foreach ($transition->rules() as $rule) {
            $attributes = $rule->toArray();

            if (($attributes['rule_type'] ?? null) === ValidationRule::TYPE_EXPRESSION) {
                continue;
            }

            $name = (string) $attributes['field_name'];

            if (isset($declared[$name])) {
                continue;
            }

            $rules = array_values((array) ($attributes['rules'] ?? []));

            $rows[] = [
                'field_name' => $name,
                'field_type' => self::fieldType($attributes, $rules),
                'label' => (string) ($attributes['label'] ?? $name),
                // What the column holds by default: these fields were always written without a
                // mapping, and a row has to stay the same row for the planner to see no change.
                'model_attribute' => null,
                'mapping_type' => TransitionField::MAPPING_DIRECT,
                'mapping_config' => null,
                'is_required' => in_array('required', $rules, true),
                'validation_rules' => $rules ?: null,
                'field_config' => null,
                'save_to_model' => false,
            ];
        }

        foreach ($declared as $row) {
            $rows[] = $row;
        }

        // A transition that wants a reason asks for it like the other values: it is the reason
        // of the register, not a field of the record, but it has to be typed.
        if ($transition->toArray()['requires_reason']) {
            $rows[] = [
                'field_name' => 'reason',
                'field_type' => 'textarea',
                // The key, not the translation: it is translated when it is drawn, so a change of
                // language does not leave the label in yesterday's language.
                'label' => 'Reason',
                'model_attribute' => null,
                'mapping_type' => TransitionField::MAPPING_DIRECT,
                'mapping_config' => null,
                'is_required' => true,
                'validation_rules' => ['required'],
                'field_config' => null,
                'save_to_model' => false,
            ];
        }

        foreach ($rows as $index => $row) {
            $rows[$index]['sort_order'] = $index;
        }

        return $rows;
    }

    /**
     * How the value of a rule is filled in: what the declaration says, or what its rules let one
     * infer (a date is a date, a long text is a textarea).
     *
     * @param  array<string,mixed>  $attributes
     * @param  list<string>  $rules
     */
    private static function fieldType(array $attributes, array $rules): string
    {
        if (is_string($attributes['field_type'] ?? null) && $attributes['field_type'] !== '') {
            return $attributes['field_type'];
        }

        foreach ($rules as $rule) {
            $rule = (string) $rule;

            if ($rule === 'email') {
                return 'email';
            }

            if (str_starts_with($rule, 'numeric') || str_starts_with($rule, 'integer')) {
                return 'number';
            }

            if ($rule === 'date') {
                return 'date';
            }

            if ($rule === 'datetime') {
                return 'datetime';
            }

            if ($rule === 'boolean' || $rule === 'accepted') {
                return 'toggle';
            }

            if (str_starts_with($rule, 'min:') && (int) substr($rule, 4) >= 20) {
                return 'textarea';
            }

            if (str_starts_with($rule, 'max:') && (int) substr($rule, 4) >= 200) {
                return 'textarea';
            }
        }

        return 'text';
    }
}
