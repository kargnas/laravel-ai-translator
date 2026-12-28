<?php

namespace Tests\Feature\Console;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Kargnas\LaravelAiTranslator\Console\TranslateStrings;
use Laravel\Ai\Ai;
use Laravel\Ai\Prompts\AgentPrompt;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function Pest\Laravel\artisan;

// Behaviour a CI/CD pipeline relies on: no prompts, the documented --locale forms,
// and a non-zero exit code whenever the requested work could not be done.

function translationResponse(string $key, string $text): mixed
{
    return aiTextResponse("<translations><item><key>{$key}</key><trx><![CDATA[{$text}]]></trx></item></translations>");
}

function manyStrings(int $count): array
{
    $strings = [];
    for ($i = 1; $i <= $count; $i++) {
        $strings["k{$i}"] = "Item {$i}";
    }

    return $strings;
}

function manyTranslations(string $prefix, int $count): mixed
{
    $items = '';
    for ($i = 1; $i <= $count; $i++) {
        $items .= "<item><key>{$prefix}.k{$i}</key><trx><![CDATA[항목 {$i}]]></trx></item>";
    }

    return aiTextResponse("<translations>{$items}</translations>");
}

/**
 * Run a command the way a shell does, with stdin ready to answer the first question.
 * Pest's artisan() mocks every question, so it cannot show whether one was asked.
 */
function runWithStdin(array $parameters, string $stdin): int
{
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $stdin);
    rewind($stream);

    $input = new ArrayInput($parameters);
    $input->setStream($stream);

    return app(Kernel::class)->handle($input, new BufferedOutput);
}

/** The first request to the model, with the system prompt in front. */
function firstModelInput(): string
{
    $input = '';
    Ai::assertAgentWasPrompted(aiProviderAgentClass(), function (AgentPrompt $prompt) use (&$input): bool {
        $input = $prompt->agent->instructions().$prompt->prompt;

        return true;
    });

    return $input;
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

test('--non-interactive does not ask before translating a large PHP file', function () {
    File::put($this->langPath.'/en/messages.php', '<?php return '.var_export(manyStrings(501), true).';');
    fakeAiProvider([manyTranslations('messages', 501)]);

    // If the confirmation were asked, stdin would answer "no" and nothing would be translated.
    $exitCode = runWithStdin([
        'command' => 'ai-translator:translate',
        '--locale' => ['ko'],
        '--non-interactive' => true,
        '--max-tokens-per-chunk' => 100000,
    ], "no\n");

    expect($exitCode)->toBe(0);
    expect(include $this->langPath.'/ko/messages.php')->toHaveCount(501);
});

test('--non-interactive does not ask before translating a large JSON file', function () {
    File::put($this->langPath.'/en.json', json_encode(manyStrings(501)));
    fakeAiProvider([manyTranslations('en', 501)]);

    $exitCode = runWithStdin([
        'command' => 'ai-translator:translate-json',
        '--locale' => ['ko'],
        '--non-interactive' => true,
        '--max-tokens-per-chunk' => 100000,
    ], "no\n");

    expect($exitCode)->toBe(0);
    expect(json_decode(file_get_contents($this->langPath.'/ko.json'), true))->toHaveKey('k501');
});

test('a fresh checkout with the committed record translates only the changed source text', function () {
    config()->set('filesystems.disks.translation-state', ['driver' => 'local', 'root' => $this->langPath.'/_state']);
    config()->set('ai-translator.state.disk', 'translation-state');
    File::put($this->langPath.'/en/messages.php', "<?php\n\nreturn ['hello' => 'Hello', 'bye' => 'Bye'];\n");
    File::put($this->langPath.'/ko/messages.php', "<?php\n\nreturn ['hello' => '안녕', 'bye' => '잘 가'];\n");
    $translate = fn (): int => Artisan::call('ai-translator:translate', ['--locale' => ['ko'], '--non-interactive' => true]);
    fakeAiTranslations();
    $translate();

    Storage::fake('local');
    File::put($this->langPath.'/en/messages.php', "<?php\n\nreturn ['hello' => 'Welcome back', 'bye' => 'Bye'];\n");
    $translate();
    $translate();

    Ai::assertAgentWasPromptedTimes(aiProviderAgentClass(), 1);
    expect(include $this->langPath.'/ko/messages.php')->toBe(['hello' => '[Korean] Welcome back', 'bye' => '잘 가']);
});

test('the model does not see the old translation of a changed source text', function () {
    File::put($this->langPath.'/en/messages.php', "<?php\n\nreturn ['hello' => 'Hello', 'bye' => 'Bye'];\n");
    File::put($this->langPath.'/ko/messages.php', "<?php\n\nreturn ['hello' => '옛 인사', 'bye' => '잘 가'];\n");
    $translate = fn (): int => Artisan::call('ai-translator:translate', ['--locale' => ['ko'], '--non-interactive' => true]);
    fakeAiTranslations();
    $translate();

    File::put($this->langPath.'/en/messages.php', "<?php\n\nreturn ['hello' => 'Welcome back', 'bye' => 'Bye'];\n");
    $translate();

    expect(firstModelInput())
        ->toContain('Welcome back')
        ->toContain('ko="""잘 가"""')
        ->not->toContain('옛 인사');
});

test('the model sees the reference language of a new string', function () {
    File::put($this->langPath.'/ja/messages.php', "<?php\n\nreturn ['hello' => 'こんにちは'];\n");
    fakeAiTranslations();

    Artisan::call('ai-translator:translate', ['--locale' => ['ko'], '--reference' => 'ja', '--non-interactive' => true]);

    expect(firstModelInput())->toContain('ja="""こんにちは"""');
});
