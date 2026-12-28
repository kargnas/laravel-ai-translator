<?php

namespace Kargnas\LaravelAiTranslator\Transformers;

use Illuminate\Support\Facades\Config;
use Kargnas\LaravelAiTranslator\Transformers\Concerns\KeepsFileStructure;

class PHPLangTransformer
{
    use KeepsFileStructure;

    private array $content = [];

    private ?bool $useDotNotation;

    public function __construct(
        public string $filePath,
        private string $sourceLanguage = 'en',
        private ?self $source = null,
    ) {
        $this->useDotNotation = Config::get('ai-translator.dot_notation', false);
        $this->loadContent();
    }

    private function loadContent(): void
    {
        if (file_exists($this->filePath)) {
            $content = require $this->filePath;
            // Handle empty files or files without return statement
            $this->content = is_array($content) ? $content : [];
        } else {
            $this->content = [];
        }
    }

    public function isTranslated(string $key): bool
    {
        $flattened = $this->flattenArray($this->content);

        return array_key_exists($key, $flattened);
    }

    public function flatten(): array
    {
        return $this->flattenArray($this->content);
    }

    private function flattenArray(array $array, string $prefix = ''): array
    {
        $result = [];
        foreach ($array as $key => $value) {
            $newKey = $prefix !== '' ? "{$prefix}.{$key}" : $key;
            if (is_array($value)) {
                $result += $this->flattenArray($value, $newKey);
            } else {
                $result[$newKey] = $value;
            }
        }

        return $result;
    }

    private function unflattenArray(array $array): array
    {
        $result = [];
        foreach ($array as $key => $value) {
            $parts = explode('.', $key);
            // Sentence keys ending with '.' split into an empty segment; keep them flat
            // instead of nesting under an '' key (issue #19).
            if (in_array('', $parts, true)) {
                $result[$key] = $value;

                continue;
            }
            $current = &$result;
            foreach ($parts as $i => $part) {
                if ($i === count($parts) - 1) {
                    $current[$part] = $value;
                } else {
                    if (! isset($current[$part]) || ! is_array($current[$part])) {
                        $current[$part] = [];
                    }
                    $current = &$current[$part];
                }
            }
        }

        return $result;
    }

    public function updateString(string $key, string $translated): void
    {
        if ($this->useDotNotation === null) {
            $this->placeString($key, $translated);
        } else {
            // Store flat; saveToFile() re-nests via unflattenArray when dot_notation is off,
            // so the sentence-key guard there applies to every write path.
            $flattened = $this->flattenArray($this->content);
            $flattened[$key] = $translated;
            $this->content = $flattened;
        }

        $this->saveToFile();
    }

    private function saveToFile(): void
    {
        $timestamp = date('Y-m-d H:i:s T');
        $content = $this->useDotNotation === false ? $this->unflattenArray($this->flattenArray($this->content)) : $this->content;

        $lines = [
            "<?php\n",
            '/**',
            ' * WARNING: This is an auto-generated file.',
            ' * Do not modify this file manually as your changes will be lost.',
            " * This file was automatically translated from {$this->sourceLanguage} at {$timestamp}.",
            " */\n",
            'return '.$this->arrayExport($content, 0).";\n",
        ];

        file_put_contents($this->filePath, implode("\n", $lines));
    }

    private function arrayExport(array $array, int $level): string
    {
        if ($array === []) {
            return '[]';
        }

        $indent = str_repeat('    ', $level);
        $output = "[\n";

        $items = [];
        foreach ($array as $key => $value) {
            $formattedKey = is_int($key) ? $key : "'".str_replace("'", "\\'", $key)."'";
            if (is_array($value)) {
                $items[] = $indent."    {$formattedKey} => ".$this->arrayExport($value, $level + 1);
            } else {
                $formattedValue = "'".str_replace("'", "\\'", $value)."'";
                $items[] = $indent."    {$formattedKey} => {$formattedValue}";
            }
        }

        $output .= implode(",\n", $items);
        $output .= "\n".$indent.']';

        return $output;
    }
}
