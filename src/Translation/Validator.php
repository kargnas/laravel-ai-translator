<?php

namespace Kargnas\LaravelAiTranslator\Translation;

class Validator
{
    /**
     * @return array<int, string> issue messages, empty = valid
     */
    public function validate(string $original, string $translated): array
    {
        if (trim($translated) === '' && trim($original) !== '') {
            return ['empty: the answer has no translation'];
        }

        $issues = [];
        $issues = [...$issues, ...$this->validateHtml($original, $translated)];
        $issues = [...$issues, ...$this->validateLaravelVariables($original, $translated)];
        $issues = [...$issues, ...$this->validateMustache($original, $translated)];
        $issues = [...$issues, ...$this->validatePrintf($original, $translated)];
        $issues = [...$issues, ...$this->validateLength($original, $translated)];

        return $issues;
    }

    /**
     * @return array<int, string>
     */
    private function validateHtml(string $original, string $translated): array
    {
        return $this->compareTokenCounts('html', '/<\/?([a-zA-Z][a-zA-Z0-9]*)\b/', $original, $translated);
    }

    /**
     * @return array<int, string>
     */
    private function validateLaravelVariables(string $original, string $translated): array
    {
        [$sourceForms, $translatedForms] = $this->pluralForms($original, $translated);
        // The last form is the general one. A language with fewer forms leaves out the others.
        $missing = count($translatedForms) < count($sourceForms) ? [] : $this->missingVariables($original, $translated);
        $missing = array_unique([...$missing, ...$this->missingVariables(end($sourceForms), end($translatedForms))]);

        return array_map(fn (string $variable): string => "laravel_variables: missing {$variable}", array_values($missing));
    }

    /**
     * Laravel replaces :name, :Name, and :NAME, also at the start of a longer word such as ":names".
     * It replaces longer names first, so ":item_name" does not count as ":item".
     *
     * @return array<int, string>
     */
    private function missingVariables(string $original, string $translated): array
    {
        // ":30" in "10:30" and ":MM" in "HH:MM" are not variables.
        $original = preg_replace('/(?<=[\w\x80-\xFF]):(?:\d\w*|(?:MM|mm|SS|ss)\b)/', '', $original);
        $variables = [];
        foreach ($this->extractTokens($original, '/:\w+/') as $variable) {
            $name = substr($variable, 1);
            $variables[$name === strtoupper($name) ? strtolower($name) : lcfirst($name)] = $variable;
        }
        uksort($variables, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $missing = [];
        foreach ($variables as $name => $variable) {
            $translated = str_replace([":{$name}", ':'.ucfirst($name), ':'.strtoupper($name)], "\0", $translated, $count);
            if ($count === 0) {
                $missing[] = $variable;
            }
        }

        return $missing;
    }

    /**
     * @return array<int, string>
     */
    private function validateMustache(string $original, string $translated): array
    {
        $originalTokens = array_unique($this->extractTokens($original, '/\{\{[^}]+\}\}/'));
        $translatedTokens = $this->extractTokens($translated, '/\{\{[^}]+\}\}/');
        $issues = [];

        foreach ($originalTokens as $token) {
            if (! in_array($token, $translatedTokens, true)) {
                $issues[] = "mustache: missing {$token}";
            }
        }

        return $issues;
    }

    /**
     * @return array<int, string>
     */
    private function validatePrintf(string $original, string $translated): array
    {
        // "%2$s" is "%s" in another order.
        $original = preg_replace('/%\d+\$/', '%', $original);
        $translated = preg_replace('/%\d+\$/', '%', $translated);

        return $this->compareTokenCounts('printf', '/%[sdifFeEgGxXobBcpn]/', $original, $translated, 'missing', 'extra');
    }

    /**
     * @return array<int, string>
     */
    private function validateLength(string $original, string $translated): array
    {
        // A Chinese character is as wide as two Latin letters.
        [$originalLength, $translatedLength] = array_map(
            fn (array $forms): int => max(array_map(mb_strwidth(...), $forms)),
            $this->pluralForms($original, $translated)
        );

        // "FAQ" is a good translation of "Frequently Asked Questions".
        if ($originalLength >= 50 && $translatedLength < $originalLength * 0.2) {
            return ["length: translated length {$translatedLength} is below 20% of original length {$originalLength}"];
        }

        if ($originalLength >= 20 && $translatedLength > $originalLength * 4) {
            return ["length: translated length {$translatedLength} is above 400% of original length {$originalLength}"];
        }

        return [];
    }

    /**
     * "One item|:count items" has two plural forms. "Terms | Privacy" is one text.
     *
     * @return array{array<int, string>, array<int, string>} the forms of the source and of the translation
     */
    private function pluralForms(string $original, string $translated): array
    {
        $isOneText = ! str_contains($original, '|')
            || (str_contains($original, ' | ') && ! preg_match('/^\s*[{\[]/', $original));

        return $isOneText ? [[$original], [$translated]] : [explode('|', $original), explode('|', $translated)];
    }

    /**
     * @return array<int, string>
     */
    private function extractTokens(string $value, string $pattern): array
    {
        preg_match_all($pattern, $value, $matches);
        $tokens = $matches[1] ?? $matches[0] ?? [];
        sort($tokens);

        return $tokens;
    }

    /**
     * The last plural form is the general one and needs the tokens of the last source form.
     * Another form may leave a token out, such as the "%d" of "One item", as long as one form has it.
     *
     * @return array<int, string>
     */
    private function compareTokenCounts(
        string $check,
        string $pattern,
        string $original,
        string $translated,
        string $missingLabel = 'expected',
        string $extraLabel = 'unexpected'
    ): array {
        [$sourceForms, $translatedForms] = array_map(
            fn (array $forms): array => array_map(
                fn (string $form): array => array_count_values($this->extractTokens($form, $pattern)),
                $forms
            ),
            $this->pluralForms($original, $translated)
        );
        $issues = [];

        foreach (array_keys(array_merge(...$sourceForms, ...$translatedForms)) as $token) {
            $expected = array_map(fn (array $counts): int => $counts[$token] ?? 0, $sourceForms);
            $actual = array_map(fn (array $counts): int => $counts[$token] ?? 0, $translatedForms);
            $isInNoForm = max($actual) === 0 && max($expected) > 0 && count($actual) >= count($expected);

            if (end($actual) > end($expected) || max($actual) > max($expected)) {
                $issues[] = "{$check}: {$extraLabel} {$token}";
            } elseif (end($actual) < end($expected) || $isInNoForm || array_diff($actual, [0, ...$expected]) !== []) {
                $issues[] = "{$check}: {$missingLabel} {$token}";
            }
        }

        return $issues;
    }
}
