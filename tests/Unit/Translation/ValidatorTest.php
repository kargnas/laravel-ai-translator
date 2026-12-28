<?php

use Kargnas\LaravelAiTranslator\AI\Language\Language;
use Kargnas\LaravelAiTranslator\AI\Language\PluralRules;
use Kargnas\LaravelAiTranslator\Translation\Validator;

test('accepts translation when html tags are preserved', function () {
    expect((new Validator)->validate('Hello <strong>world</strong>', 'Bonjour <strong>monde</strong>'))->toBe([]);
});

test('reports dropped html tags', function () {
    $issues = (new Validator)->validate('Hello <strong>world</strong>', 'Bonjour monde');

    expect($issues)->toContain('html: expected strong');
});

test('reports missing Laravel variables', function () {
    $issues = (new Validator)->validate('Hello :name', 'Bonjour');

    expect($issues)->toContain('laravel_variables: missing :name');
});

test('accepts reordered Laravel variables', function () {
    expect((new Validator)->validate(':first :last', ':last :first'))->toBe([]);
});

test('reports missing mustache tokens', function () {
    $issues = (new Validator)->validate('Hello {{name}}', 'Bonjour');

    expect($issues)->toContain('mustache: missing {{name}}');
});

test('requires matching printf placeholders', function () {
    expect((new Validator)->validate('Progress: %s (%d)', 'Progrès: %s (%d)'))->toBe([]);

    $issues = (new Validator)->validate('Progress: %s', 'Progrès: %s %s');

    expect($issues)->toContain('printf: extra %s');
});

test('does not flag short originals for length', function () {
    expect((new Validator)->validate('Short', 'x'))->toBe([]);
});

test('reports pathological translation shrink', function () {
    $issues = (new Validator)->validate('This is a sufficiently long source string for the check', 'x');

    expect($issues)->toContain('length: translated length 1 is below 20% of original length 55');
});

test('returns no issues for clean translation', function () {
    expect((new Validator)->validate(
        'Welcome, :name! You have {{count}} messages (%d).',
        '환영합니다, :name님! {{count}}개의 메시지가 있습니다 (%d).'
    ))->toBe([]);
});

test('accepts correct translations that look different', function (string $original, string $translated) {
    expect((new Validator)->validate($original, $translated))->toBe([]);
})->with([
    'variable at the start of a sentence' => ['The :attribute field is required.', ':Attribute alanı zorunludur.'],
    'variable in capitals' => ['WELCOME, :NAME', 'Willkommen, :name'],
    'variable in two letter cases' => [':Name, or :name', ':Name oder :name'],
    'variable with an ending' => ['Share :name’s contact details', 'Del :names kontaktoplysninger'],
    'time written in words' => ['Open from 9:30 to 18:00', '오전 9시 30분부터 오후 6시까지'],
    'time format written in words' => ['Enter the time as HH:MM', '시간을 시:분 형식으로 입력하세요'],
    'printf placeholders in another order' => ['%d messages from %s', '%2$s님이 보낸 메시지 %1$d개'],
    'number behind a Japanese word' => ['合計:100円', 'Total: 100 yen'],
    'short Chinese text' => ['Open the configuration', '打开配置'],
    'abbreviation' => ['Frequently Asked Questions', 'FAQ'],
    'title in another order' => [':app | :title', ':title | :app'],
    'more plural forms' => [
        '<b>:count</b> file was moved|<b>:count</b> files were moved',
        '{1} <b>:count</b> soubor byl přesunut|[2,4] <b>:count</b> soubory byly přesunuty|[5,*] <b>:count</b> souborů bylo přesunuto',
    ],
    'much longer text because of plural forms' => [
        ':count of :total type|:count of :total types',
        '{0} لا شيء من أصل :total نوع|{1} نوع واحد من أصل :total نوع|{2} نوعان من أصل :total نوع|[3,10] :count أنواع من أصل :total نوع|[11,99] :count نوعًا من أصل :total نوع|[100,*] :count نوع من أصل :total نوع',
    ],
    'one plural form' => ['%d <i>new</i> message|%d <i>new</i> messages', '%d 件の<i>新しい</i>メッセージ'],
    'one plural form with the variables of that form' => ['{1}Delete :name?|Delete :count people?', ':count人を削除しますか？'],
    'plural forms with spaces around the vertical bar' => ['{1} %d item | [2,*] %d items', '{1} %d предмет | [2,4] %d предмета | [5,*] %d предметов'],
]);

test('accepts the plural forms that the package asks the model for', function (string $locale, string $count) {
    $rules = PluralRules::getAdditionalRulesPlural(Language::fromCode($locale));
    preg_match('/- Example: (.+)/', implode("\n", $rules), $example);
    $answer = str_replace(':count', $count, $example[1]);

    expect((new Validator)->validate("{$count} item|{$count} items", $answer))->toBe([]);
})->with(['two forms' => 'de', 'three forms' => 'ru', 'four forms' => 'sl', 'six forms' => 'ar'])->with([':count', '%d', '<b>:count</b>']);

test('reports what a translation lost', function (string $original, string $translated, string ...$issues) {
    expect((new Validator)->validate($original, $translated))->toBe($issues);
})->with([
    'camel case written in lower case' => ['Edit :bookName', 'Επεξεργασία :bookname', 'laravel_variables: missing :bookName'],
    'name that is part of another name' => [':item_name belongs to :item', ':item_name gehört dazu', 'laravel_variables: missing :item'],
    'variable that the only plural form needs' => ['One file|:count files', 'ファイル', 'laravel_variables: missing :count'],
    'variable of the first plural form in the only form' => [
        '{1} :name liked your post|[2,*] :count people liked your post', ':name님이 게시물을 좋아합니다', 'laravel_variables: missing :count',
    ],
    'variable of the last plural form' => [
        '{1} :name liked your post|[2,*] :count people liked your post', '{1} :count명이 좋아합니다|[2,*] :name님이 좋아합니다', 'laravel_variables: missing :count',
    ],
    'first part of a title with a vertical bar' => [':page | :app', '設定 | :app', 'laravel_variables: missing :page'],
    'last part of a title with a vertical bar' => [':page | :app', ':page 設定', 'laravel_variables: missing :app'],
    'numbered variables' => ['Step :0 of :1', '단계', 'laravel_variables: missing :0', 'laravel_variables: missing :1'],
    'variable behind a letter' => ['Update to v:number', '업데이트', 'laravel_variables: missing :number'],
    'variables named like a time format' => ['Ends in :mm min :ss sec', '곧 종료', 'laravel_variables: missing :mm', 'laravel_variables: missing :ss'],
    'text because of plural forms that the source does not have' => ['%d points', '%d очко|%d очка|%d очков', 'printf: extra %d'],
    'tag in the only plural form' => ['<b>:count</b> file|<b>:count</b> files', ':count 파일', 'html: expected b'],
    'closing tag in the only plural form' => ['<b>:count</b> file|<b>:count</b> files', '<b>:count개 파일', 'html: expected b'],
    'closing tag in one of the plural forms' => ['<b>:count</b> file|<b>:count</b> files', '{1} <b>:count</b>개|{2} <b>:count개|[3,*] <b>:count</b>개', 'html: expected b'],
    'tag that only one plural form has' => ['<b>No</b> files|:count files', '없음|:count개', 'html: expected b'],
    'link in a text with a vertical bar' => ['<a href="/terms">Terms</a> | <a href="/privacy">Privacy</a>', '이용약관 | <a href="/privacy">개인정보</a>', 'html: expected a'],
    'placeholder in a title with a vertical bar' => ['%s | Dashboard', '제목 | 대시보드', 'printf: missing %s'],
]);
