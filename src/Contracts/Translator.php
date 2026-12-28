<?php

namespace Kargnas\LaravelAiTranslator\Contracts;

use Kargnas\LaravelAiTranslator\Exceptions\TranslationFailedException;
use Kargnas\LaravelAiTranslator\Models\LocalizedString;

interface Translator
{
    /**
     * @return array<int, LocalizedString> the translations that passed every check
     *
     * @throws TranslationFailedException when there is none
     */
    public function translate(): array;

    /** @return array<string, string> why a requested string got no translation, by key */
    public function getFailures(): array;

    public function setOnTranslated(?callable $callback): self;

    public function setOnThinking(?callable $callback): self;

    public function setOnProgress(?callable $callback): self;

    public function setOnThinkingStart(?callable $callback): self;

    public function setOnThinkingEnd(?callable $callback): self;

    public function setOnTokenUsage(?callable $callback): self;

    public function setOnPromptGenerated(?callable $callback): self;

    /** @return array<string, int> */
    public function getTokenUsage(): array;

    public function getModel(): string;
}
