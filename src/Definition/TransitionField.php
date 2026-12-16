<?php

namespace RoBYCoNTe\FilamentFlow\Definition;

use InvalidArgumentException;

/**
 * A value the dialog of a transition asks for, and where it goes once the transition runs.
 *
 * The validation rules of a transition already become fields of its form, but such a field only
 * asks: its value is checked and handed to the transition, never written anywhere. A declared
 * field says the rest — how it is filled in (a textarea with four rows, a select with options,
 * the people to assign) and what the transition does with it: nothing (`ignored`, the default),
 * write it on an attribute of the record (`mapTo`), associate a relation (`mapToRelationship`),
 * hand it to a class of the host (`mapUsing`) or assign the record to the chosen users
 * (`assigns`).
 *
 * A declared field and a validation rule may name the same field: the field decides how the
 * value is asked for and where it goes, the rule keeps being enforced by the engine.
 */
final class TransitionField
{
    public const MAPPING_DIRECT = 'direct';

    public const MAPPING_RELATIONSHIP = 'relationship';

    public const MAPPING_CUSTOM = 'custom';

    public const MAPPING_ASSIGNMENT = 'assignment';

    public const MAPPING_IGNORE = 'ignore';

    private ?string $label = null;

    private bool $required = false;

    /** @var list<string> */
    private array $rules = [];

    /** @var array<string,mixed> */
    private array $config = [];

    private string $mappingType = self::MAPPING_IGNORE;

    /** @var array<string,mixed> */
    private array $mappingConfig = [];

    private ?string $modelAttribute = null;

    private function __construct(
        private readonly string $name,
        private readonly string $type,
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('A transition field needs a name.');
        }
    }

    /**
     * A field of the given type: text, email, number, textarea, select, date, datetime, toggle
     * or assignee — the controls `TransitionFormService` draws.
     */
    public static function make(string $name, string $type = 'text'): self
    {
        return new self($name, $type);
    }

    /**
     * The people to assign the record to, chosen among the users of the tenant: the transition
     * syncs the assignments of that type with the choice.
     */
    public static function assignee(string $name, string $assignmentType = 'primary'): self
    {
        return (new self($name, 'assignee'))
            ->config(['assignment_type' => $assignmentType])
            ->assigns($assignmentType);
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        $field = (new self((string) ($data['field_name'] ?? ''), (string) ($data['field_type'] ?? 'text')))
            ->required((bool) ($data['is_required'] ?? false))
            ->rules(array_values((array) ($data['validation_rules'] ?? [])))
            ->config((array) ($data['field_config'] ?? []));

        if (($data['label'] ?? null) !== null) {
            $field->label((string) $data['label']);
        }

        $field->mappingType = (string) ($data['mapping_type'] ?? self::MAPPING_IGNORE);
        $field->mappingConfig = (array) ($data['mapping_config'] ?? []);
        $field->modelAttribute = isset($data['model_attribute']) ? (string) $data['model_attribute'] : null;

        return $field;
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;

        return $this;
    }

    /** @param list<string>|string $rules */
    public function rules(array|string $rules): self
    {
        $this->rules = is_string($rules) ? explode('|', $rules) : array_values($rules);

        return $this;
    }

    /**
     * Options of the control, merged with the ones already set: `rows`, `placeholder`,
     * `helperText`, `options`, `maxLength`, `prefix`, `suffix`, `min`, `max`, `step`.
     *
     * @param  array<string,mixed>  $config
     */
    public function config(array $config): self
    {
        $this->config = array_merge($this->config, $config);

        return $this;
    }

    public function placeholder(string $placeholder): self
    {
        return $this->config(['placeholder' => $placeholder]);
    }

    public function helperText(string $helperText): self
    {
        return $this->config(['helperText' => $helperText]);
    }

    public function rows(int $rows): self
    {
        return $this->config(['rows' => $rows]);
    }

    /** @param array<array-key,string> $options */
    public function options(array $options): self
    {
        return $this->config(['options' => $options]);
    }

    /**
     * The value is written on an attribute of the record (the field's own name by default).
     */
    public function mapTo(?string $attribute = null): self
    {
        return $this->mapping(self::MAPPING_DIRECT, [], $attribute ?? $this->name);
    }

    /**
     * The value is the key of a related model, associated through the named relation.
     */
    public function mapToRelationship(string $relationship): self
    {
        return $this->mapping(self::MAPPING_RELATIONSHIP, ['relationship' => $relationship]);
    }

    /**
     * The value is handed to a class of the host: `handle(Model $record, string $field, mixed $value)`.
     *
     * @param  class-string  $handler
     */
    public function mapUsing(string $handler): self
    {
        return $this->mapping(self::MAPPING_CUSTOM, ['handler' => $handler]);
    }

    /**
     * The value is a list of user ids: the assignments of the record of that type are synced with it.
     */
    public function assigns(string $assignmentType = 'primary'): self
    {
        return $this->mapping(self::MAPPING_ASSIGNMENT, ['assignment_type' => $assignmentType]);
    }

    /**
     * The value is asked for and handed to the transition, and written nowhere (the default).
     */
    public function ignored(): self
    {
        return $this->mapping(self::MAPPING_IGNORE, []);
    }

    /** @param array<string,mixed> $config */
    private function mapping(string $type, array $config, ?string $attribute = null): self
    {
        if ($type === self::MAPPING_DIRECT && ($attribute === null || $attribute === '')) {
            throw new InvalidArgumentException("The transition field [{$this->name}] is mapped to no attribute.");
        }

        $this->mappingType = $type;
        $this->mappingConfig = $config;
        $this->modelAttribute = $attribute;

        return $this;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * The row of `workflow_transition_fields` this field is stored as (the transition and the
     * order are the applier's).
     *
     * @return array{field_name: string, field_type: string, label: string, model_attribute: string|null, mapping_type: string, mapping_config: array<string,mixed>|null, is_required: bool, validation_rules: list<string>|null, field_config: array<string,mixed>|null, save_to_model: bool}
     */
    public function toArray(): array
    {
        return [
            'field_name' => $this->name,
            'field_type' => $this->type,
            'label' => $this->label ?? $this->name,
            'model_attribute' => $this->modelAttribute,
            'mapping_type' => $this->mappingType,
            'mapping_config' => $this->mappingConfig ?: null,
            'is_required' => $this->required,
            'validation_rules' => $this->rules ?: null,
            'field_config' => $this->config ?: null,
            'save_to_model' => $this->mappingType !== self::MAPPING_IGNORE,
        ];
    }
}
