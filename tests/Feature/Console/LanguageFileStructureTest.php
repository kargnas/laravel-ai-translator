<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\artisan;

/** Translates $source from English into Korean, on top of an existing Korean file if one is given. */
function translateToKorean(string $langPath, array $source, ?array $existing = null): array
{
    File::put("{$langPath}/en/messages.php", '<?php return '.var_export($source, true).';');
    if ($existing !== null) {
        File::put("{$langPath}/ko/messages.php", '<?php return '.var_export($existing, true).';');
    }

    artisan('ai-translator:translate', ['--locale' => ['ko'], '--non-interactive' => true])->assertExitCode(0);

    return require "{$langPath}/ko/messages.php";
}

/** The same for lang/en.json. The "_comment" entry that the package adds is left out. */
function translateJsonToKorean(string $langPath, array $source, ?array $existing = null): array
{
    File::put("{$langPath}/en.json", json_encode($source));
    if ($existing !== null) {
        File::put("{$langPath}/ko.json", json_encode($existing));
    }

    artisan('ai-translator:translate-json', ['--locale' => ['ko'], '--non-interactive' => true])->assertExitCode(0);

    return collect(File::json("{$langPath}/ko.json"))->except('_comment')->all();
}

beforeEach(function () {
    $this->langPath = sys_get_temp_dir().'/ai-translator-structure-'.uniqid();
    File::ensureDirectoryExists("{$this->langPath}/en");
    File::ensureDirectoryExists("{$this->langPath}/ko");
    config()->set('ai-translator.source_directory', $this->langPath);

    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake(['openrouter.ai/*' => Http::response(['data' => []])]);
    fakeAiTranslations();
});

afterEach(function () {
    File::deleteDirectory($this->langPath);
});

test('a nested source file gives a nested translation', function () {
    $translated = translateToKorean($this->langPath, [
        'expertise' => ['coding' => ['title' => 'Coding', 'description' => 'My life']],
        'steps' => ['First', 'Second'],
        'title' => 'Title',
    ]);

    expect($translated)->toBe([
        'expertise' => ['coding' => ['title' => '[Korean] Coding', 'description' => '[Korean] My life']],
        'steps' => ['[Korean] First', '[Korean] Second'],
        'title' => '[Korean] Title',
    ]);
});

test('a source file that is a list gives a list', function () {
    $translated = translateToKorean($this->langPath, [['q' => 'Why?', 'a' => 'Because'], ['q' => 'How?', 'a' => 'Like this']]);

    expect($translated)->toBe([
        ['q' => '[Korean] Why?', 'a' => '[Korean] Because'],
        ['q' => '[Korean] How?', 'a' => '[Korean] Like this'],
    ]);
});

test('a flat source file keeps its keys as they are', function () {
    $translated = translateToKorean($this->langPath, [
        'menu' => 'Menu',
        'menu.home' => 'Home',
        'Saved. Continue?' => 'Saved. Continue?',
        'Done.' => 'Done.',
    ]);

    expect($translated)->toBe([
        'menu' => '[Korean] Menu',
        'menu.home' => '[Korean] Home',
        'Saved. Continue?' => '[Korean] Saved. Continue?',
        'Done.' => '[Korean] Done.',
    ]);
});

test('dot keys inside a nested group stay inside that group', function () {
    $source = ['custom' => ['person.*.email' => ['unique' => 'Taken']], 'attributes' => ['user.name' => 'name']];

    expect(translateToKorean($this->langPath, $source))->toBe([
        'custom' => ['person.*.email' => ['unique' => '[Korean] Taken']],
        'attributes' => ['user.name' => '[Korean] name'],
    ]);
});

test('adding a key to a nested translation leaves the rest of the file in place', function () {
    $translated = translateToKorean(
        $this->langPath,
        source: ['form' => ['save' => 'Save', 'cancel' => 'Cancel'], 'attributes' => []],
        existing: ['form' => ['save' => '저장'], 'attributes' => ['email' => '이메일'], 'only_korean' => ['note' => '메모']],
    );

    expect($translated)->toBe([
        'form' => ['save' => '저장', 'cancel' => '[Korean] Cancel'],
        'attributes' => ['email' => '이메일'],
        'only_korean' => ['note' => '메모'],
    ]);
});

test('a backslash does not break the file', function (string $text) {
    $translated = translateToKorean($this->langPath, source: ['old' => 'Old', $text => $text], existing: ['old' => $text]);

    expect($translated)->toBe(['old' => $text, $text => "[Korean] {$text}"]);
})->with(['before a quote' => "N\\'y va pas", 'at the end' => 'C:\\', 'two in a row' => '\\\\server\\share']);

test('a translation that already uses dot keys keeps using them', function () {
    $translated = translateToKorean(
        $this->langPath,
        source: ['form' => ['save' => 'Save', 'cancel' => 'Cancel'], 'menu' => ['home' => 'Home']],
        existing: ['form.save' => '저장'],
    );

    expect($translated)->toBe([
        'form.save' => '저장',
        'form.cancel' => '[Korean] Cancel',
        'menu.home' => '[Korean] Home',
    ]);
});

test('a string that became a group in the source is replaced by the group', function () {
    $translated = translateToKorean(
        $this->langPath,
        source: ['form' => ['save' => 'Save'], 'title' => 'Title'],
        existing: ['form' => '양식', 'title' => '제목'],
    );

    expect($translated)->toBe(['form' => ['save' => '[Korean] Save'], 'title' => '제목']);
});

test('an explicit dot_notation setting still decides the structure', function (bool $dotNotation, array $expected) {
    config()->set('ai-translator.dot_notation', $dotNotation);

    expect(translateToKorean($this->langPath, ['form' => ['save' => 'Save'], 'menu.home' => 'Home']))->toBe($expected);
})->with([
    'true writes dot keys' => [true, ['form.save' => '[Korean] Save', 'menu.home' => '[Korean] Home']],
    'false writes nested arrays' => [false, ['form' => ['save' => '[Korean] Save'], 'menu' => ['home' => '[Korean] Home']]],
]);

test('JSON translations keep the structure of the source', function (array $source, array $expected) {
    expect(translateJsonToKorean($this->langPath, $source))->toBe($expected);
})->with([
    'sentence keys with dots' => [
        ['Mr. Smith. Hello' => 'Mr. Smith. Hello', 'auth.failed' => 'Failed'],
        ['Mr. Smith. Hello' => '[Korean] Mr. Smith. Hello', 'auth.failed' => '[Korean] Failed'],
    ],
    'nested objects' => [
        ['auth' => ['failed' => 'Failed']],
        ['auth' => ['failed' => '[Korean] Failed']],
    ],
]);

test('a JSON translation that already uses dot keys keeps using them', function () {
    $translated = translateJsonToKorean(
        $this->langPath,
        source: ['auth' => ['failed' => 'Failed', 'throttle' => 'Wait']],
        existing: ['auth.failed' => '실패'],
    );

    expect($translated)->toBe(['auth.failed' => '실패', 'auth.throttle' => '[Korean] Wait']);
});
