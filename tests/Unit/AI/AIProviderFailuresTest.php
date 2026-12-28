<?php

namespace Tests\Unit\AI;

use Kargnas\LaravelAiTranslator\AI\AIProvider;
use Kargnas\LaravelAiTranslator\Exceptions\TranslationFailedException;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\TextResponse;

/** An answer from the model for test.php. */
function answer(array $translations): TextResponse
{
    $items = '';
    foreach ($translations as $key => $translation) {
        $items .= "<item><key>test.{$key}</key><trx><![CDATA[{$translation}]]></trx></item>";
    }

    return aiTextResponse("<translations>{$items}</translations>", new Usage(10, 5));
}

/** @return array<string, string> */
function translations(array $items): array
{
    return collect($items)->pluck('translated', 'key')->all();
}

beforeEach(function () {
    config()->set('ai-translator.ai.api_key', 'test-key');
});

test('each string is judged on its own', function (bool $disableStream) {
    config()->set('ai-translator.ai.disable_stream', $disableStream);
    fakeAiProvider([answer([
        'hello' => '안녕하세요',
        'count' => '여러 개',
        'blank' => '',
        'invented' => '지어낸 문장',
        'space' => '공백',
    ])]);
    $provider = new AIProvider('test.php', [
        'hello' => 'Hello',
        'count' => ':count items',
        'blank' => 'Not blank',
        'left_out' => 'Goodbye',
        'nothing' => '',
        'space' => ' ',
    ], 'en', 'ko');

    expect(translations($provider->translate()))->toBe(['hello' => '안녕하세요', 'nothing' => '', 'space' => ' '])
        ->and($provider->getFailures())->toBe([
            'count' => 'laravel_variables: missing :count',
            'blank' => 'empty: the answer has no translation',
            'left_out' => 'empty: the answer has no translation',
        ]);
})->with(['streamed' => false, 'whole' => true]);

test('a string that is alone in its request fails for the same reason', function () {
    fakeAiProvider([answer(['count' => '여러 개'])]);
    $provider = new AIProvider('test.php', ['count' => ':count items'], 'en', 'ko');

    expect(fn () => $provider->translate())->toThrow(TranslationFailedException::class, 'missing :count')
        ->and($provider->getFailures())->toBe(['count' => 'laravel_variables: missing :count']);
});

test('a retry asks only for the strings that failed', function () {
    config()->set('ai-translator.ai.retries', 3);
    $prompts = [];
    $record = function (TextResponse $answer) use (&$prompts): \Closure {
        return function (string $prompt) use ($answer, &$prompts): TextResponse {
            preg_match_all('/^  - `test\.(.+?)`/m', $prompt, $keys);
            $prompts[] = $keys[1];

            return $answer;
        };
    };
    fakeAiProvider([
        $record(answer(['hello' => '안녕하세요', 'count' => '여러 개'])),
        $record(answer(['count' => ':count개'])),
    ]);
    $provider = new AIProvider('test.php', ['hello' => 'Hello', 'count' => ':count items'], 'en', 'ko');

    expect(translations($provider->translate()))->toBe(['hello' => '안녕하세요', 'count' => ':count개'])
        ->and($provider->getFailures())->toBe([])
        ->and($prompts)->toBe([['hello', 'count'], ['count']])
        ->and($provider->getTokenUsage()['total_tokens'])->toBe(30);
});

test('a failed retry does not lose the translations before it', function () {
    config()->set('ai-translator.ai.retries', 2);
    fakeAiProvider([
        answer(['hello' => '안녕하세요', 'count' => '여러 개']),
        fn () => throw new \RuntimeException('HTTP request returned status code 500'),
    ]);
    $provider = new AIProvider('test.php', ['hello' => 'Hello', 'count' => ':count items'], 'en', 'ko');

    expect(translations($provider->translate()))->toBe(['hello' => '안녕하세요'])
        ->and($provider->getFailures())->toBe(['count' => 'laravel_variables: missing :count']);
});

test('a translation is escaped only where its source is', function (bool $disableStream) {
    config()->set('ai-translator.ai.disable_stream', $disableStream);
    fakeAiProvider([aiTextResponse(<<<'XML'
        <translations>
        <item><key>test.tag</key><trx><![CDATA[&lt;head&gt; 태그 앞 &amp; 뒤]]></trx></item>
        <item><key>test.unsure</key><trx><![CDATA[&lt;body&gt; 태그 뒤]]></trx><comment><![CDATA[Unsure]]></comment></item>
        <item><key>test.a &amp; b</key><trx><![CDATA[가 &amp; 나]]></trx></item>
        <item><key>test.plain</key><trx><![CDATA[약관 &amp; <b>조건</b>]]></trx></item>
        <item><key>test.twice</key><trx><![CDATA[&lt;b&gt;톰&lt;/b&gt; &amp;amp; 제리]]></trx></item>
        <item><key>test.quotes</key><trx><![CDATA[N\'y va \"pas\"]]></trx></item>
        </translations>
        XML)]);
    $provider = new AIProvider('test.php', [
        'tag' => 'Before &amp; after the &lt;head&gt; tag',
        'unsure' => 'After the &lt;body&gt; tag',
        'a &amp; b' => 'A &amp; B',
        'plain' => 'Terms & <b>conditions</b>',
        'twice' => '<b>Tom</b> &amp; Jerry',
        'quotes' => 'Don\'t "go"',
    ], 'en', 'ko');

    expect(translations($provider->translate()))->toBe([
        'tag' => '&lt;head&gt; 태그 앞 &amp; 뒤',
        'unsure' => '&lt;body&gt; 태그 뒤',
        'a &amp; b' => '가 &amp; 나',
        'plain' => '약관 & <b>조건</b>',
        'twice' => '<b>톰</b> &amp; 제리',
        'quotes' => 'N\'y va "pas"',
    ])->and($provider->getFailures())->toBe([]);
})->with(['streamed' => false, 'whole' => true]);

test('a key keeps the spaces and entities that the parser removes', function () {
    fakeAiProvider([answer([' or ' => '또는', 'Terms &amp; Conditions' => '약관'])]);

    expect(translations((new AIProvider('test.php', [' or ' => ' or ', 'Terms &amp; Conditions' => 'Terms'], 'en', 'ko'))->translate()))
        ->toBe([' or ' => '또는', 'Terms &amp; Conditions' => '약관']);
});
