<?php

namespace Tests\Feature\Console;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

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

/** Runs a command the way a shell does, with "no" typed ahead for the first question. Pest's artisan() mocks every question. */
function runWithNoTypedAhead(array $parameters): int
{
    $stdin = fopen('php://memory', 'r+');
    fwrite($stdin, "no\n");
    rewind($stdin);
    $input = new ArrayInput($parameters);
    $input->setStream($stdin);

    return app(Kernel::class)->handle($input, new BufferedOutput);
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

describe('a file with more than 500 strings', function () {
    beforeEach(function () {
        $strings = collect(range(1, 501))->mapWithKeys(fn (int $i): array => ["k{$i}" => "Item {$i}"])->all();
        File::put("{$this->langPath}/en/messages.php", '<?php return '.var_export($strings, true).';');
        File::put("{$this->langPath}/en.json", json_encode($strings));
    });

    dataset('large file commands', [
        ['ai-translator:translate', 'ko/messages.php'],
        ['ai-translator:translate-json', 'ko.json'],
    ]);

    test('is translated without a question when --non-interactive is given', function (string $command, string $target) {
        expect(runWithNoTypedAhead(['command' => $command, '--locale' => ['ko'], '--non-interactive' => true]))->toBe(0)
            ->and(File::get("{$this->langPath}/{$target}"))->toContain('[Korean] Item 501');
    })->with('large file commands');

    test('still needs a confirmation in an interactive run', function (string $command, string $target) {
        runWithNoTypedAhead([
            'command' => $command,
            '--locale' => ['ko'],
            '--source' => 'en',
            '--reference' => 'ja',
            '--max-tokens-per-chunk' => 1500,
            '--max-context' => 1000,
        ]);

        expect(File::exists("{$this->langPath}/{$target}"))->toBeFalse();
    })->with('large file commands');
});

test('-n takes the source locale from the config like --non-interactive', function (string $command, string $target, string $flag) {
    config()->set('ai-translator.source_locale', 'ja');
    File::put("{$this->langPath}/ja/messages.php", "<?php\n\nreturn ['hello' => '保存'];\n");
    File::put("{$this->langPath}/ja.json", '{"Save": "保存"}');

    artisan($command, ['--locale' => ['ko'], $flag => true])->assertExitCode(0);

    expect(File::get("{$this->langPath}/{$target}"))->toContain('[Korean] 保存');
})->with([
    ['ai-translator:translate', 'ko/messages.php'],
    ['ai-translator:translate-json', 'ko.json'],
])->with(['--non-interactive', '--no-interaction']);

test('translate-parallel hands --force-retranslate to every locale process', function (array $flag, bool $handedOver) {
    $processes = parallelProcessArguments($this->langPath, ['--locale' => ['ko', 'ja'], ...$flag]);

    expect(array_map(fn (array $arguments): bool => in_array('--force-retranslate', $arguments, true), $processes))
        ->toBe(['--locale=ja' => $handedOver, '--locale=ko' => $handedOver]);
})->with([
    'with the flag' => [['--force-retranslate' => true], true],
    'without the flag' => [[], false],
]);
