<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\artisan;

beforeEach(function () {
    $this->langPath = sys_get_temp_dir().'/ai-translator-failures-'.uniqid(more_entropy: true);
    foreach (['en', 'ko'] as $locale) {
        File::ensureDirectoryExists("{$this->langPath}/{$locale}");
    }
    config()->set('ai-translator.source_directory', $this->langPath);

    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake(['openrouter.ai/*' => Http::response(['data' => []])]);

    $this->writeSource = function (array $strings): void {
        File::put("{$this->langPath}/en/messages.php", '<?php return '.var_export($strings, true).';');
        File::put("{$this->langPath}/en.json", json_encode($strings));
    };
    $this->translations = fn (string $command): array => $command === 'ai-translator:translate'
        ? require "{$this->langPath}/ko/messages.php"
        : array_diff_key(File::json("{$this->langPath}/ko.json"), ['_comment' => '']);
});

afterEach(function () {
    File::deleteDirectory($this->langPath);
});

dataset('commands', [
    'PHP files' => ['ai-translator:translate', 'messages.', 'messages.'],
    'JSON files' => ['ai-translator:translate-json', 'en.', ''],
]);
dataset('strings per request', ['one string per request' => 1, 'all strings in one request' => 1500]);

test('a translation that fails the check is never saved', function (string $command, string $answerPrefix, string $shownPrefix, int $maxTokens) {
    ($this->writeSource)(['hello' => 'Hello', 'count' => ':count items', 'bye' => 'Goodbye']);
    fakeAiTranslations(["{$answerPrefix}count" => '여러 개']);

    artisan($command, ['--locale' => ['ko'], '--non-interactive' => true, '--max-tokens-per-chunk' => $maxTokens])
        ->expectsOutputToContain("{$shownPrefix}count was not saved: laravel_variables: missing :count")
        ->expectsOutputToContain('Translation finished with failures')
        ->assertExitCode(1);
    expect(($this->translations)($command))->toBe(['hello' => '[Korean] Hello', 'bye' => '[Korean] Goodbye']);

    fakeAiTranslations();
    artisan($command, ['--locale' => ['ko'], '--non-interactive' => true])
        ->expectsOutputToContain(' (1 strings)')
        ->assertExitCode(0);
    expect(($this->translations)($command)['count'])->toBe('[Korean] :count items');
})->with('commands')->with('strings per request');

test('a changed string keeps its old translation until a new one passes', function (string $command, string $answerPrefix, string $shownPrefix, int $maxTokens) {
    ($this->writeSource)(['hello' => 'Hello', 'count' => ':count items']);
    fakeAiTranslations();
    artisan($command, ['--locale' => ['ko'], '--non-interactive' => true])->assertExitCode(0);

    ($this->writeSource)(['hello' => 'Hi', 'count' => ':count things']);
    fakeAiTranslations(["{$answerPrefix}count" => '여러 개']);
    artisan($command, ['--locale' => ['ko'], '--non-interactive' => true, '--max-tokens-per-chunk' => $maxTokens])
        ->expectsOutputToContain("{$shownPrefix}count was not saved: laravel_variables: missing :count. Its old translation stays.")
        ->assertExitCode(1);
    expect(($this->translations)($command))->toBe(['hello' => '[Korean] Hi', 'count' => '[Korean] :count items']);

    fakeAiTranslations();
    artisan($command, ['--locale' => ['ko'], '--non-interactive' => true])->assertExitCode(0);
    expect(($this->translations)($command)['count'])->toBe('[Korean] :count things');
})->with('commands')->with('strings per request');

test('--force-retranslate keeps the translation of a blank source', function (string $command) {
    ($this->writeSource)(['hello' => 'Hello', 'suffix' => '']);
    File::put("{$this->langPath}/ko/messages.php", "<?php return ['hello' => '안녕', 'suffix' => '님'];");
    File::put("{$this->langPath}/ko.json", '{"hello": "안녕", "suffix": "님"}');
    fakeAiTranslations();

    artisan($command, ['--locale' => ['ko'], '--non-interactive' => true, '--force-retranslate' => true])->assertExitCode(0);

    expect(($this->translations)($command))->toBe(['hello' => '[Korean] Hello', 'suffix' => '님']);

    ($this->writeSource)(['hello' => '', 'suffix' => '']);
    artisan($command, ['--locale' => ['ko'], '--non-interactive' => true, '--force-retranslate' => true])->assertExitCode(0);
    expect(($this->translations)($command))->toBe(['hello' => '', 'suffix' => '님']);
})->with('commands');

test('translate-file reports the strings that it does not save', function (array $oldTranslations, array $answers, string $message, array $expected) {
    ($this->writeSource)(['hello' => 'Hello', 'count' => ':count items']);
    $output = "{$this->langPath}/en/messages-ko.php";
    if ($oldTranslations !== []) {
        File::put($output, '<?php return '.var_export($oldTranslations, true).';');
    }
    fakeAiTranslations($answers);

    artisan('ai-translator:translate-file', ['file' => "{$this->langPath}/en/messages.php", '--target-language' => 'ko'])
        ->expectsOutputToContain($message)
        ->assertExitCode(1);

    expect(File::exists($output) ? require $output : [])->toBe($expected);
})->with([
    'first run' => [
        [],
        ['messages.count' => '여러 개'],
        'count was not saved: laravel_variables: missing :count',
        ['hello' => '[Korean] Hello'],
    ],
    'later run' => [
        ['hello' => '안녕', 'count' => ':count개', 'gone' => '없어진 문장'],
        ['messages.count' => '여러 개'],
        'count was not saved: laravel_variables: missing :count. Its old translation stays.',
        ['hello' => '[Korean] Hello', 'count' => ':count개'],
    ],
    'no usable answer' => [
        [],
        ['messages.hello' => '', 'messages.count' => '여러 개'],
        'hello was not saved: empty: the answer has no translation',
        [],
    ],
    'no usable answer in a later run' => [
        ['hello' => '안녕', 'count' => ':count개'],
        ['messages.hello' => '', 'messages.count' => '여러 개'],
        'hello was not saved: empty: the answer has no translation. Its old translation stays.',
        ['hello' => '안녕', 'count' => ':count개'],
    ],
]);
