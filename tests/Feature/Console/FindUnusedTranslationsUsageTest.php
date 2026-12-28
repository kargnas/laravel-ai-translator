<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/** Runs find-unused in a project that has these files and returns the reported keys. */
function unusedKeys(string $project, array $files, array $options = []): array
{
    foreach ($files as $path => $content) {
        File::ensureDirectoryExists(dirname("{$project}/{$path}"));
        File::put("{$project}/{$path}", is_array($content) ? '<?php return '.var_export($content, true).';' : $content);
    }

    Artisan::call('ai-translator:find-unused', [...$options, '--no-interaction' => true]);

    return array_values(array_diff(explode("\n", trim(Artisan::output())), ['', 'No action taken.']));
}

beforeEach(function () {
    $this->project = sys_get_temp_dir().'/ai-translator-unused-'.uniqid(more_entropy: true);
    foreach (['app', 'bootstrap', 'config', 'database', 'lang/en', 'resources/views', 'routes'] as $directory) {
        File::ensureDirectoryExists("{$this->project}/{$directory}");
    }
    $this->previousDirectory = getcwd();
    chdir($this->project);
    config()->set('ai-translator.source_directory', 'lang');
});

afterEach(function () {
    chdir($this->previousDirectory);
    File::deleteDirectory($this->project);
});

test('a key is used when the code has it', function (string $path, string $code) {
    expect(unusedKeys($this->project, [
        'lang/en/messages.php' => ['status' => ['active' => 'Active'], 'other' => 'Other'],
        $path => $code,
    ]))->toBe(['messages.other']);
})->with([
    'call on one line' => ['app/Page.php', "<?php __('messages.status.active');"],
    'parameters on more lines' => ['app/Page.php', "<?php __('messages.status.active', [\n    'name' => \$name,\n]);"],
    'key on its own line' => ['app/Page.php', "<?php trans(\n    'messages.status.active',\n);"],
    'trans_choice' => ['app/Page.php', "<?php trans_choice('messages.status.active', 2);"],
    'Lang::choice' => ['app/Page.php', "<?php Lang::choice('messages.status.active', 2);"],
    'translator instance' => ['app/Page.php', "<?php trans()->get('messages.status.active');"],
    'key stored in an array' => ['app/Page.php', "<?php \$menu = ['label' => 'messages.status.active'];"],
    'PHP attribute' => ['app/Page.php', "<?php\n#[Title('messages.status.active')]\nclass Page {}"],
    'code between a wildcard and a comment' => ['app/Page.php', "<?php \$accept = '*/*'; __('messages.status.active'); /** done */"],
    'code between a glob and a comment' => ['app/Page.php', '<?php glob("{$path}/*.php"); __("messages.status.active"); /** done */'],
    'code after slashes in a string' => ['app/Page.php', "<?php echo __('messages.other_page').' // '.__('messages.status.active');"],
    'Blade directive' => ['resources/views/page.blade.php', "@choice('messages.status.active', 2)"],
    'Blade after a URL' => ['resources/views/page.blade.php', "<a href=\"https://example.com\">{{ __('messages.status.active') }}</a>"],
    'Blade after a URL without a scheme' => ['resources/views/page.blade.php', "<img srcset=\"a.png, //cdn.example.com/b.png 2x\"> {{ __('messages.status.active') }}"],
    'Blade after slashes in the text' => ['resources/views/page.blade.php', "<title>{{ config('app.name') }} // {{ __('messages.status.active') }}</title>"],
    'Blade after an HTML entity and slashes' => ['resources/views/page.blade.php', "Home&nbsp; // {{ __('messages.status.active') }}"],
    'Outlook part of a mail' => ['resources/views/mail.blade.php', "<!--[if mso]>{{ __('messages.status.active') }}<![endif]-->"],
    'part of a mail that Outlook hides' => ['resources/views/mail.blade.php', "<!--[if !mso]><!-->{{ __('messages.status.active') }}<!--<![endif]-->"],
    'Markdown heading in a mail' => ['resources/views/mail.blade.php', "# {{ __('messages.status.active') }}"],
    'file with backup in its name' => ['resources/views/backups.blade.php', "{{ __('messages.status.active') }}"],
    'Vue' => ['resources/js/Page.vue', "<template>{{ \$t('messages.status.active') }}</template>"],
    'React' => ['resources/js/Page.jsx', "const Page = () => <p>{t('messages.status.active')}</p>;"],
    'React after slashes in the text' => ['resources/js/Page.jsx', "const Page = () => <p>{name} // {t('messages.status.active')}</p>;"],
    'Svelte' => ['resources/js/Page.svelte', "<p>{\$t('messages.status.active')}</p>"],
    'JavaScript module' => ['resources/js/page.mjs', "t('messages.status.active');"],
    'bootstrap file' => ['bootstrap/app.php', "<?php \$exceptions->render(fn () => __('messages.status.active'));"],
    'seeder' => ['database/seeders/PageSeeder.php', "<?php Page::create(['title' => __('messages.status.active')]);"],
    'route file' => ['routes/web.php', "<?php Route::get('/', fn () => __('messages.status.active'));"],
    'config file' => ['config/menu.php', "<?php return ['label' => 'messages.status.active'];"],
    'group' => ['app/Page.php', "<?php foreach (trans('messages.status') as \$label) {}"],
    'PHP variable in the key' => ['app/Page.php', '<?php __("messages.status.{$status}");'],
    'simple PHP variable in the key' => ['app/Page.php', '<?php __("messages.status.$status");'],
    'PHP concatenation' => ['app/Page.php', "<?php __('messages.status.' . \$status);"],
    'PHP concatenation inside a word' => ['app/Page.php', "<?php __('messages.status.act'.\$suffix);"],
    'Blade echo in an attribute' => ['resources/views/page.blade.php', '<x-badge label="messages.status.{{ $status }}" />'],
    'Svelte expression in an attribute' => ['resources/js/Page.svelte', '<Badge label="messages.status.{status}" />'],
    'prefix stored in a variable' => ['app/Page.php', "<?php \$prefix = 'messages.status.'; __(\$prefix.\$status);"],
    'sprintf' => ['app/Page.php', "<?php __(sprintf('messages.status.%s', \$status));"],
    'JavaScript template' => ['resources/js/page.ts', 't(`messages.status.${status}`);'],
    'JavaScript concatenation' => ['resources/js/page.js', "t('messages.status.' + status);"],
]);

test('a whole language file is used when a translation call loads it', function (string $call) {
    expect(unusedKeys($this->project, [
        'lang/en/editor.php' => ['bold' => 'Bold'],
        'lang/en/users.php' => ['title' => 'Users'],
        'app/Page.php' => "<?php \$editor = {$call}; \$table = 'users';",
    ]))->toBe(['users.title']);
})->with(["trans('editor')", "__('editor')", "Lang::get('editor')", "trans()->get('editor')", "app('translator')->get('editor')"]);

test('a JSON key with the name of a language file does not empty that file in other locales', function () {
    unusedKeys($this->project, [
        'lang/en.json' => json_encode(['billing' => 'Billing', 'Old' => 'Old']),
        'lang/en/billing.php' => ['title' => 'Invoices'],
        'lang/ko/billing.php' => ['title' => '청구서'],
        'app/Page.php' => "<?php __('billing.title');",
    ], ['--force' => true]);

    expect(File::json('lang/en.json'))->toBe(['billing' => 'Billing'])
        ->and(require "{$this->project}/lang/ko/billing.php")->toBe(['title' => '청구서']);
});

test('deleting an unused JSON key leaves every other translation as it is', function (string $unusedKey) {
    $used = [
        'Save now.' => '지금 저장.',
        'Mr. Smith. Hello' => '스미스 씨, 안녕하세요',
        'auth.failed' => '실패',
        'nav' => ['home' => '홈'],
    ];
    unusedKeys($this->project, [
        'lang/en.json' => json_encode((object) ([$unusedKey => 'x'] + $used)),
        'lang/ko.json' => json_encode((object) ([$unusedKey => 'x'] + $used)),
        'lang/en/shop.php' => ['title' => 'Shop'],
        'lang/ko/shop.php' => ['title' => '가게'],
        'app/Page.php' => "<?php __('Save now.'); __('Mr. Smith. Hello'); __('auth.failed'); __('nav.home'); __('shop.title');",
    ], ['--force' => true]);

    expect(File::json('lang/en.json'))->toBe($used)
        ->and(File::json('lang/ko.json'))->toBe($used)
        ->and(require "{$this->project}/lang/ko/shop.php")->toBe(['title' => '가게']);
})->with(['Old words', 'Old sentence.', 'nav.old', '404', '0', 'empty key' => '']);

test('deleting an unused PHP key keeps the backslashes of the other translations', function () {
    $used = ['folder' => 'C:\\', 'quote' => "N\\'y va pas"];
    unusedKeys($this->project, [
        'lang/en/shop.php' => ['old' => 'x'] + $used,
        'lang/ko/shop.php' => ['old' => 'x'] + $used,
        'app/Page.php' => "<?php __('shop.folder'); __('shop.quote');",
    ], ['--force' => true]);

    expect(require "{$this->project}/lang/en/shop.php")->toBe($used)
        ->and(require "{$this->project}/lang/ko/shop.php")->toBe($used);
});

test('JSON sentences are found whatever characters they have', function () {
    $sentences = ["Don't have an account?", "It's done.", 'Save (draft)', 'Say "hi"', "First line\nSecond line", 'App\Models\User'];

    expect(unusedKeys($this->project, [
        'lang/en.json' => json_encode(array_fill_keys([...$sentences, 'Never shown'], '')),
        'app/Page.php' => <<<'PHP'
            <?php
            __("Don't have an account?");
            __('It\'s done.');
            __('Save (draft)');
            __('Say "hi"');
            __("First line\nSecond line");
            __('App\Models\User');
            PHP,
    ]))->toBe(['Never shown']);
});

test('keys that Laravel itself uses are not reported', function () {
    expect(unusedKeys($this->project, [
        'lang/en/validation.php' => ['required' => 'Required', 'attributes' => ['email' => 'email address']],
        'lang/en/passwords.php' => ['sent' => 'Sent'],
        'lang/en/pagination.php' => ['next' => 'Next'],
        'lang/en/mail.php' => ['greeting' => 'Hello'],
        'lang/en.json' => json_encode(['Verify Email Address' => '', 'This action is unauthorized.' => '', 'Name' => '', 'Our own sentence' => '']),
    ]))->toBe(['mail.greeting', 'Name', 'Our own sentence']);
});

test('a key that only a comment mentions is reported', function (string $path, string $code) {
    expect(unusedKeys($this->project, [
        'lang/en/messages.php' => ['old' => 'Old', 'new' => 'New'],
        $path => $code,
    ]))->toBe(['messages.old']);
})->with([
    'PHP line comment' => ['app/Page.php', "<?php\n__('messages.new'); // __('messages.old')\n//__('messages.old')"],
    'PHP hash comment' => ['app/Page.php', "<?php\n# __('messages.old')\n__('messages.new');"],
    'PHP block comment' => ['app/Page.php', "<?php /* __('messages.old') */ __('messages.new');"],
    'Blade comment' => ['resources/views/page.blade.php', "{{-- __('messages.old') --}} {{ __('messages.new') }}"],
    'HTML comment' => ['resources/views/page.blade.php', "<!-- {{ __('messages.old') }} --> {{ __('messages.new') }}"],
    'comment in a Blade script' => ['resources/views/page.blade.php', "<script>\n    // const old = @json(__('messages.old'));\n</script> {{ __('messages.new') }}"],
    'JavaScript line comments' => ['resources/js/page.js', "t('messages.new'); // t('messages.old')\n// t('messages.old')"],
    'JavaScript block comment' => ['resources/js/page.js', "/*\n t('messages.old');\n*/\nt('messages.new');"],
    'JSX comment' => ['resources/js/Page.jsx', "<p>{/* t('messages.old') */}{t('messages.new')}</p>"],
]);

test('a key that only starts like a used key is reported', function () {
    expect(unusedKeys($this->project, [
        'lang/en/messages.php' => ['save' => 'Save', 'save_all' => 'Save all', 'saved' => ['title' => 'Saved']],
        'app/Page.php' => "<?php __('messages.save').': ';",
    ]))->toBe(['messages.save_all', 'messages.saved.title']);
});

test('a key next to a long escaped string is found', function () {
    expect(unusedKeys($this->project, [
        'lang/en/messages.php' => ['save' => 'Save', 'old' => 'Old'],
        'resources/js/data.js' => 'const data = JSON.parse("['.str_repeat('{\"id\":1},', 300_000)."]\"); t('messages.save');",
    ]))->toBe(['messages.old']);
});

test('language files under resources are not usage', function () {
    config()->set('ai-translator.source_directory', 'resources/lang');

    expect(unusedKeys($this->project, [
        'resources/lang/en.json' => json_encode(['Hello' => 'Hello']),
        'resources/lang/ko/messages.php' => ['greeting' => 'Hello'],
        'resources/lang/backup-before-unused/2026-01-01/en/messages.php' => ['greeting' => 'Hello'],
        'resources/lang/en/messages.php' => ['greeting' => 'Hi'],
    ]))->toBe(['messages.greeting', 'Hello']);
});
