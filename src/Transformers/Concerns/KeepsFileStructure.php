<?php

namespace Kargnas\LaravelAiTranslator\Transformers\Concerns;

trait KeepsFileStructure
{
    private bool $storesNestedKeysFlat;

    private function placeString(string $key, string $translated): void
    {
        $source = $this->source->content ?? [];
        $this->storesNestedKeysFlat ??= collect($this->content)->keys()
            ->contains(fn (int|string $name): bool => count($this->pathTo((string) $name, $source) ?? []) > 1);

        $currentPath = $this->pathTo($key, $this->content);
        $sourcePath = $this->storesNestedKeysFlat ? null : $this->pathTo($key, $source);

        $slot = &$this->content;
        foreach ($currentPath ?? $sourcePath ?? [$key] as $name) {
            if (! is_array($slot)) {
                $slot = [];
            }
            $slot = &$slot[$name];
        }
        $slot = $translated;
    }

    /** @return list<int|string>|null e.g. ['custom', 'user.name'] for "custom.user.name" */
    private function pathTo(string $key, array $content): ?array
    {
        if (array_key_exists($key, $content) && ! is_array($content[$key])) {
            return [$key];
        }

        foreach ($content as $name => $value) {
            if (is_array($value) && str_starts_with($key, "{$name}.")) {
                $rest = $this->pathTo(substr($key, strlen("{$name}.")), $value);
                if ($rest !== null) {
                    return [$name, ...$rest];
                }
            }
        }

        return null;
    }
}
