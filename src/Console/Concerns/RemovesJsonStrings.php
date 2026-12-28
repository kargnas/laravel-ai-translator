<?php

namespace Kargnas\LaravelAiTranslator\Console\Concerns;

trait RemovesJsonStrings
{
    /**
     * Delete strings from a JSON language file and leave the rest of the file as it is.
     *
     * @param  callable(string): bool  $isUnwanted  gets the full key, such as "nav.home" for {"nav": {"home": "Home"}}
     */
    protected function removeJsonStrings(string $file, callable $isUnwanted): void
    {
        $content = json_decode(file_get_contents($file));
        if (! is_object($content)) {
            return;
        }

        $kept = $this->withoutUnwantedStrings($content, $isUnwanted);
        if ($kept != $content) {
            file_put_contents($file, json_encode($kept, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        }
    }

    private function withoutUnwantedStrings(object|array $content, callable $isUnwanted, string $prefix = ''): object|array
    {
        $kept = [];
        foreach ($content as $name => $value) {
            $key = "{$prefix}{$name}";
            if (is_object($value) || is_array($value)) {
                $group = $this->withoutUnwantedStrings($value, $isUnwanted, "{$key}.");
                if ((array) $group !== [] || (array) $value === []) {
                    $kept[$name] = $group;
                }
            } elseif (! $isUnwanted($key)) {
                $kept[$name] = $value;
            }
        }

        return is_object($content) ? (object) $kept : $kept;
    }
}
