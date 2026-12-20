<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Kargnas\LaravelAiTranslator\Console\TranslateStrings;

use function Pest\Laravel\artisan;

// Behaviour a CI/CD pipeline relies on: no prompts, the documented --locale forms,
// and a non-zero exit code whenever the requested work could not be done.

function translationResponse(string $key, string $text): mixed
{
    return aiTextResponse("<translations><item><key>{$key}</key><trx><![CDATA[{$text}]]></trx></item></translations>");
}

beforeEach(function () {
    $this->langPath = sys_get_temp_dir().'/ai-translator-pipeline-'.uniqid();
    File::ensureDirectoryExists($this->langPath.'/en');
    File::ensureDirectoryExists($this->langPath.'/ko');
    File::ensureDirectoryExists($this->langPath.'/ja');
    File::put($this->langPath.'/en/messages.php', "<?php\n\nreturn ['hello' => 'Hello'];\n");
    File::put($this->langPath.'/en.json', json_encode(['Save' => 'Save']));

    config()->set('ai-translator.source_directory', $this->langPath);
    config()->set('ai-translator.source_locale', 'en');
    config()->set('ai-translator.ai.api_key', 'test-key');
    config()->set('ai-translator.ai.retries', 1);
    config()->set('ai-translator.ai.disable_stream', true);

    Storage::fake('local');
    // Keep the cost report offline; it only warns when pricing is unavailable.
    Http::fake(['openrouter.ai/*' => Http::response(['data' => []])]);
});

afterEach(function () {
    File::deleteDirectory($this->langPath);
});

test('translates every locale given as --locale=ko,ja', function () {
    fakeAiProvider([
        translationResponse('messages.hello', '안녕하세요'),
        translationResponse('messages.hello', 'こんにちは'),
    ]);

    artisan('ai-translator:translate', ['--locale' => ['ko,ja'], '--non-interactive' => true])
        ->assertExitCode(0);

    expect((include $this->langPath.'/ko/messages.php')['hello'])->toBe('안녕하세요');
    expect((include $this->langPath.'/ja/messages.php')['hello'])->toBe('こんにちは');
});

test('fails when a requested locale does not exist, after translating the valid ones', function () {
    fakeAiProvider([translationResponse('messages.hello', '안녕하세요')]);

    artisan('ai-translator:translate', ['--locale' => ['ko', 'jx'], '--non-interactive' => true])
        ->expectsOutputToContain('invalid or not available: jx')
        ->expectsOutputToContain('Translation finished with failures')
        ->assertExitCode(1);

    expect(file_exists($this->langPath.'/ko/messages.php'))->toBeTrue();
});

test('uses the configured source locale with -n', function () {
    config()->set('ai-translator.source_locale', 'ja');
    // Without an en directory, falling back to "en" as the source would translate nothing.
    File::deleteDirectory($this->langPath.'/en');
    File::put($this->langPath.'/ja/messages.php', "<?php\n\nreturn ['hello' => 'こんにちは'];\n");
    fakeAiProvider([translationResponse('messages.hello', '안녕하세요')]);

    artisan('ai-translator:translate', ['--locale' => ['ko'], '--no-interaction' => true])
        ->expectsOutputToContain('Selected source locale')
        ->assertExitCode(0);

    expect((include $this->langPath.'/ko/messages.php')['hello'])->toBe('안녕하세요');
});

test('does not treat lang/vendor as a locale', function () {
    File::ensureDirectoryExists($this->langPath.'/vendor/some-package/en');

    $command = new TranslateStrings;
    $command->setLaravel(app());
    $property = new \ReflectionProperty($command, 'sourceDirectory');
    $property->setValue($command, $this->langPath);

    expect($command->getExistingLocales())->not->toContain('vendor');
});

test('writes one JSON file per locale given as --locale=ko,ja', function () {
    fakeAiProvider([
        translationResponse('en.Save', '저장'),
        translationResponse('en.Save', '保存'),
    ]);

    artisan('ai-translator:translate-json', ['--locale' => ['ko,ja'], '--non-interactive' => true])
        ->assertExitCode(0);

    expect(file_exists($this->langPath.'/ko.json'))->toBeTrue();
    expect(file_exists($this->langPath.'/ja.json'))->toBeTrue();
    expect(file_exists($this->langPath.'/ko,ja.json'))->toBeFalse();
});

test('fails when the source JSON file is missing', function () {
    artisan('ai-translator:translate-json', ['--source' => 'de', '--locale' => ['ko'], '--non-interactive' => true])
        ->expectsOutputToContain('Source file not found')
        ->assertExitCode(1);
});
