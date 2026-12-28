<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\artisan;

/** Runs translate-parallel against a stub artisan file and returns the arguments each locale process received. */
function parallelProcessArguments(string $basePath, array $options): array
{
    File::put("{$basePath}/artisan", '<?php file_put_contents(__DIR__."/".current(preg_grep("/^--locale=/", $argv)).".log", json_encode($argv));');
    app()->setBasePath($basePath);

    artisan('ai-translator:translate-parallel', [...$options, '--non-interactive' => true])->assertExitCode(0);

    return collect(File::glob("{$basePath}/--locale=*.log"))
        ->mapWithKeys(fn (string $log): array => [basename($log, '.log') => json_decode(File::get($log), true)])
        ->all();
}

beforeEach(function () {
    $this->langPath = sys_get_temp_dir().'/ai-translator-options-'.uniqid();
    foreach (['en', 'ko', 'ja'] as $locale) {
        File::ensureDirectoryExists("{$this->langPath}/{$locale}");
    }
    File::put("{$this->langPath}/en/messages.php", "<?php\n\nreturn ['hello' => 'Hello'];\n");
    File::put("{$this->langPath}/en.json", '{"Save": "Save"}');
    config()->set('ai-translator.source_directory', $this->langPath);

    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake(['openrouter.ai/*' => Http::response(['data' => []])]);
    fakeAiTranslations();
});

afterEach(function () {
    File::deleteDirectory($this->langPath);
});

dataset('two locales', [
    'comma-separated' => [['ko,ja']],
    'comma-separated with a space' => [['ko, ja']],
    'repeated option' => [['ko', 'ja']],
]);

test('translate accepts several locales', function (array $locales) {
    artisan('ai-translator:translate', ['--locale' => $locales, '--non-interactive' => true])->assertExitCode(0);

    expect(require "{$this->langPath}/ko/messages.php")->toBe(['hello' => '[Korean] Hello'])
        ->and(require "{$this->langPath}/ja/messages.php")->toBe(['hello' => '[Japanese] Hello']);
})->with('two locales');

test('translate-json accepts several locales', function (array $locales) {
    artisan('ai-translator:translate-json', ['--locale' => $locales, '--non-interactive' => true])->assertExitCode(0);

    expect(array_map('basename', File::glob("{$this->langPath}/*.json")))->toBe(['en.json', 'ja.json', 'ko.json'])
        ->and(File::json("{$this->langPath}/ko.json")['Save'])->toBe('[Korean] Save')
        ->and(File::json("{$this->langPath}/ja.json")['Save'])->toBe('[Japanese] Save');
})->with('two locales');

test('an empty --locale value translates nothing', function (string $command) {
    artisan($command, ['--locale' => [''], '--non-interactive' => true]);

    expect(File::glob("{$this->langPath}/{ko,ja}{/*,.json}", GLOB_BRACE))->toBe([]);
})->with(['ai-translator:translate', 'ai-translator:translate-json']);

test('translate-parallel starts one process per locale', function (array $locales) {
    expect(parallelProcessArguments($this->langPath, ['--locale' => $locales]))
        ->toHaveKeys(['--locale=ko', '--locale=ja'])
        ->toHaveCount(2);
})->with('two locales');
