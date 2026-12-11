<?php

declare(strict_types=1);

namespace Nvl\Settings\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;
use Nvl\Settings\Enums\SettingType;
use Nvl\Settings\Support\Definition;

/**
 * Enforces definition rules and canonical type encoding for setting values.
 *
 * @internal
 */
final readonly class SettingValueValidator
{
    /**
     * Build the Laravel validation rule set for one definition.
     *
     * @param  list<mixed>  $rules
     * @param  list<bool|float|int|string>|null  $options
     * @param  list<mixed>  $itemRules
     * @return array<string, list<mixed>>
     */
    public static function rulesFor(
        SettingType $type,
        array $rules,
        ?array $options = null,
        bool $nullable = false,
        array $itemRules = [],
    ): array {
        $valueRules = [];

        if ($nullable && ! in_array('nullable', $rules, true)) {
            $valueRules[] = 'nullable';
        }

        $valueRules = [...$valueRules, ...$type->baseRules()];

        if ($options !== null && $type !== SettingType::Json) {
            $valueRules[] = Rule::in($options);
        }

        $valueRules = [...$valueRules, ...$rules];

        $ruleSet = ['value' => $valueRules];

        if ($type === SettingType::Json && ($options !== null || $itemRules !== [])) {
            $nestedRules = [];

            if ($options !== null) {
                $nestedRules[] = Rule::in($options);
            }

            $ruleSet['value.*'] = [...$nestedRules, ...$itemRules];
        }

        return $ruleSet;
    }

    /**
     * Validate one runtime setting value against its complete definition.
     *
     * @throws ValidationException
     */
    public function validate(Definition $definition, mixed $value, string $attribute = 'value'): void
    {
        $validator = Validator::make(
            ['value' => $value],
            self::rulesFor(
                $definition->type,
                array_values($definition->rules),
                $definition->options,
                $definition->nullable,
                $definition->itemRules,
            ),
        );

        if ($validator->fails()) {
            throw ValidationException::withMessages([
                $attribute => $validator->errors()->all(),
            ]);
        }

        try {
            $definition->type->serialize($value);
        } catch (InvalidArgumentException|JsonException $exception) {
            throw ValidationException::withMessages([
                $attribute => [$exception->getMessage()],
            ]);
        }
    }

    /**
     * Validate and canonicalize one stored override against a new definition.
     *
     *
     * @throws ValidationException
     */
    public function validateStored(Definition $definition, ?string $rawValue): ?string
    {
        try {
            $value = $definition->type->deserialize($rawValue);
        } catch (InvalidArgumentException|JsonException $exception) {
            throw ValidationException::withMessages([
                'value' => [$exception->getMessage()],
            ]);
        }

        $this->validate($definition, $value);

        return $definition->type->serialize($value);
    }
}
