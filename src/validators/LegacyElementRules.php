<?php

declare(strict_types=1);

namespace anvildev\craftkickback\validators;

use Closure;
use CraftCms\Cms\Element\Validation\ElementRules;
use ReflectionClass;
use yii\validators\Validator;

/**
 * Craft 6-only. Runs an element's Yii `beforeValidate()` and `defineRules()`
 * inside the native ruleset.
 *
 * Craft 6 never calls `beforeValidate()`, so title copies that used to live
 * there never happen and the native title rule fails the save. The adapter's
 * own LegacyElementRules also drops `required` (the merged closure is not an
 * implicit rule) and never reports a Yii error: it copies errors only when
 * `method_exists($element, 'getErrors')`, and on Craft 6 that method is an
 * adapter mixin, so `method_exists()` is false. The rules run here instead.
 *
 * @author anvildev <hello@anvildev.xyz>
 * @since 1.2.0
 */
class LegacyElementRules extends ElementRules
{
    public function prepareForValidation(): void
    {
        $subject = $this->subject;
        if (method_exists($subject, 'beforeValidate')) {
            $subject->beforeValidate();
        }

        parent::prepareForValidation();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();

        $reflectionClass = new ReflectionClass($this->subject);
        if (!$reflectionClass->hasMethod('defineRules')) {
            return $rules;
        }

        $method = $reflectionClass->getMethod('defineRules');
        $yiiRules = $method->invoke($this->subject);
        $yiiRules = self::applyWhenConditions($yiiRules, $this->subject);

        $target = $this->subject;
        $rules['*'] = [
            new LegacyYiiRule(function(string $attribute, mixed $value, Closure $fail) use ($target, $yiiRules): void {
                self::runYiiRules($target, $yiiRules, $attribute, $fail);
            }),
            ...(array)($rules['*'] ?? []),
        ];

        return $rules;
    }

    /**
     * Runs the Yii rules for one attribute and reports their errors to Laravel.
     *
     * Errors go through the element's own `getErrors()`/`clearErrors()`, which
     * work on Craft 6 through the adapter mixins.
     *
     * @param array<int, mixed> $yiiRules
     */
    private static function runYiiRules(object $target, array $yiiRules, string $attribute, Closure $fail): void
    {
        $knownErrors = count($target->getErrors($attribute));

        foreach ($yiiRules as $rule) {
            if (!is_array($rule) || !isset($rule[0], $rule[1]) || !in_array($attribute, (array)$rule[0], true)) {
                continue;
            }

            $type = $rule[1];
            $options = array_slice($rule, 2);
            unset($options['when']);

            if (is_string($type) && method_exists($target, $type)) {
                $method = $type;
                $type = fn(string $attr, mixed $params, Validator $validator, mixed $current) => $target->$method($attr, $params, $validator, $current);
            }

            $validator = Validator::createValidator($type, $target, (array)$rule[0], $options);
            if ($validator->skipOnEmpty && $validator->isEmpty($target->$attribute ?? null)) {
                continue;
            }

            $validator->validateAttribute($target, $attribute);
        }

        $errors = $target->getErrors($attribute);
        foreach (array_slice($errors, $knownErrors) as $error) {
            $fail((string)$error);
        }
        $target->clearErrors($attribute);
    }

    /**
     * Yii only honors a rule's `when` callback from `validateAttributes()`.
     * The adapter closure calls `validateAttribute()` directly, so the
     * callback is evaluated here instead.
     *
     * @param array<int, mixed> $yiiRules
     * @return array<int, mixed>
     */
    private static function applyWhenConditions(array $yiiRules, object $subject): array
    {
        return array_values(array_filter($yiiRules, function($rule) use ($subject) {
            if (!is_array($rule) || !isset($rule['when']) || !is_callable($rule['when'])) {
                return true;
            }

            return (bool)($rule['when'])($subject);
        }));
    }
}
