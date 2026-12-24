<?php

declare(strict_types=1);

namespace Tests\Support;

use FilesystemIterator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every field and rule the application validates, read from the source
 * (inline $request->validate() arrays, form requests, the validation
 * traits), and the message each one shows. A field or rule the reader
 * would see raw ("The unit id field is required.") is a problem.
 */
final class ValidationMessages
{
    /** What a list of rules is recognised by. */
    private const RULE = '/\'(accepted|array|between|boolean|confirmed|current_password|date|digits|email|exists|gt|gte|in|integer|lowercase|lt|lte|max|min|not_in|nullable|numeric|present|regex|required|required_[a-z_]+|size|sometimes|string|unique|uuid)(?::([^\']*))?(?=\')/';

    /** Rules that change how the others apply, and so have no message. */
    private const SILENT = ['nullable', 'sometimes'];

    /** Validated by Fortify, or by the rules in App\Concerns. */
    private const SHARED = [
        'code' => ['required', 'string'],
        'current_password' => ['required', 'string', 'current_password'],
        'email' => ['required', 'email', 'lowercase', 'max', 'unique'],
        'name' => ['required', 'string', 'max'],
        'password' => ['required', 'string', 'min', 'confirmed'],
        'recovery_code' => ['required', 'string'],
        'token' => ['required'],
    ];

    /** Names that are the same in Hindi. */
    private const LATIN_NAMES = '/\b(GSTIN|GST|HSN|SAC|MRP|SKU|UQC|UPI|DIN)\b/';

    /**
     * Each validated field with its rules, such as
     * ['unit_id' => ['required' => [], 'uuid' => []]].
     *
     * @return array<string, array<string, list<string>>>
     */
    public static function fields(): array
    {
        $fields = [];
        foreach (self::SHARED as $field => $rules) {
            $fields[$field] = array_fill_keys($rules, ['12']);
        }

        foreach (['Actions', 'Concerns', 'Console', 'Http'] as $directory) {
            $path = dirname(__DIR__, 2)."/app/{$directory}";
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
                $source = (string) file_get_contents((string) $file);
                preg_match_all('/\'([a-z][a-z0-9_]*(?:\.[a-z0-9_*]+)*)\'\s*=>\s*\[([^\n]*)\][,\]]/', $source, $matches, PREG_SET_ORDER);

                foreach ($matches as [, $field, $rules]) {
                    foreach (self::rules($rules) as $rule => $parameters) {
                        $fields[$field][$rule] = $parameters;
                    }
                }
            }
        }

        ksort($fields);

        return $fields;
    }

    /**
     * What is wrong with the messages in $locale, one line each.
     *
     * @return list<string>
     */
    public static function problems(string $locale): array
    {
        app()->setLocale($locale);
        $names = trans('validation.attributes', [], $locale);
        $problems = [];

        foreach (self::fields() as $field => $rules) {
            if (! is_array($names) || ! isset($names[$field])) {
                $problems[] = "{$field} has no name in lang/{$locale}/validation.php";

                continue;
            }

            foreach (array_diff_key($rules, array_flip(self::SILENT)) as $rule => $parameters) {
                $message = self::message($field, $rule, $parameters, $rules);

                foreach (self::faults($message, $field, $locale) as $fault) {
                    $problems[] = "{$field}, {$rule}: {$fault}: {$message}";
                }
            }
        }

        return $problems;
    }

    /**
     * Why a message isn't fit to show.
     *
     * @return list<string>
     */
    public static function faults(string $message, string $field, string $locale): array
    {
        $faults = [];

        if (preg_match('/[a-z0-9]_[a-z0-9]/i', $message) === 1) {
            $faults[] = 'a snake_case name';
        }
        if (preg_match('/\bids?\b/i', $message) === 1) {
            $faults[] = 'a database ID';
        }
        if (preg_match('/\bfield\b|validation\.|:[a-z]+/', $message) === 1) {
            $faults[] = 'the framework’s wording';
        }
        if (str_contains($field, '.') && str_contains($message, str_replace('*', '0', $field))) {
            $faults[] = 'the field’s path';
        }
        if ($locale === 'hi' && preg_match('/[a-z]/i', (string) preg_replace(self::LATIN_NAMES, '', $message)) === 1) {
            $faults[] = 'not in Hindi';
        }

        return $faults;
    }

    /**
     * The message the validator gives for a rule that failed.
     *
     * @param  list<string>  $parameters
     * @param  array<string, list<string>>  $rules
     */
    private static function message(string $field, string $rule, array $parameters, array $rules): string
    {
        $data = [];
        data_set($data, str_replace('*', '0', $field), '');

        // The type decides which "max" or "size" message applies.
        $type = array_values(array_intersect(['array', 'integer', 'numeric'], array_keys($rules)));
        $validator = Validator::make($data, [$field => [$type[0] ?? 'string']]);
        $validator->addFailure(str_replace('*', '0', $field), Str::studly($rule), $parameters);

        return (string) $validator->errors()->first(str_replace('*', '0', $field));
    }

    /**
     * @return array<string, list<string>>
     */
    private static function rules(string $source): array
    {
        $rules = [];
        // A nested array, such as Rule::in([...]), holds values, not rules.
        $source = (string) preg_replace('/Rule::(in|exists|unique)\((?:[^()]|\([^()]*\))*\)/', "'$1'", $source);
        preg_match_all(self::RULE, $source, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $parameters = explode(',', $match[2] ?? '');
            $rules[$match[1]] = array_map(fn (string $value): string => $value === '' ? '10' : $value, array_pad($parameters, 2, '20'));
        }

        return $rules;
    }
}
