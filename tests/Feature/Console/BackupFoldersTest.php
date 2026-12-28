<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Ai;

/** @return array<string, string> the content of every file in the language directory, by path */
function languageFiles(): array
{
    return collect(File::allFiles('lang'))
        ->mapWithKeys(fn ($file) => [$file->getRelativePathname() => $file->getContents()])
        ->all();
}

beforeEach(function () {
    $this->project = sys_get_temp_dir().'/ai-translator-backups-'.uniqid(more_entropy: true);
    foreach (['app', 'lang/en', 'lang/ko'] as $directory) {
        File::ensureDirectoryExists("{$this->project}/{$directory}");
    }
    $this->previousDirectory = getcwd();
    chdir($this->project);
    config()->set('ai-translator.source_directory', 'lang');

    File::put('app/Page.php', "<?php __('shop.title');");
    foreach (['en', 'ko'] as $locale) {
        File::put("lang/{$locale}/shop.php", "<?php return ['title' => 'Shop', 'old' => 'Old'];");
    }

    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake(['openrouter.ai/*' => Http::response(['data' => []])]);
    fakeAiTranslations();
});

afterEach(function () {
    chdir($this->previousDirectory);
    File::deleteDirectory($this->project);
});

test('translate asks for no translation of the backup that find-unused made', function () {
    Artisan::call('ai-translator:find-unused', ['--force' => true, '--no-interaction' => true]);
    $files = languageFiles();

    Artisan::call('ai-translator:translate', ['--non-interactive' => true]);

    Ai::assertAgentNeverPrompted(aiProviderAgentClass());
    expect(languageFiles())->toBe($files);
});

test('clean leaves the backup that find-unused made as it is', function () {
    Artisan::call('ai-translator:find-unused', ['--force' => true, '--no-interaction' => true]);
    $backup = fn (): array => Arr::except(languageFiles(), ['en/shop.php', 'ko/shop.php']);
    $before = $backup();

    Artisan::call('ai-translator:clean', ['--force' => true, '--no-backup' => true]);

    expect($before)->not->toBe([])
        ->and($backup())->toBe($before);
});

test('translate takes only the folders of languages', function () {
    foreach (['_backup', 'backup', 'backup-before-unused', 'ba', 'ba_RU'] as $folder) {
        File::makeDirectory("lang/{$folder}");
    }

    Artisan::call('ai-translator:translate', ['--non-interactive' => true]);

    expect(glob('lang/*/shop.php'))->toBe([
        'lang/ba/shop.php',
        'lang/ba_RU/shop.php',
        'lang/en/shop.php',
        'lang/ko/shop.php',
    ]);
});
