<?php

declare(strict_types=1);

namespace RoundlyConsulting\Translatable\Tests\Support;

use Illuminate\Support\Facades\Blade;
use RoundlyConsulting\Translatable\Enums\FallbackMode;
use RoundlyConsulting\Translatable\Exceptions\InvalidLocaleException;
use RoundlyConsulting\Translatable\Exceptions\InvalidTranslationValueException;
use RoundlyConsulting\Translatable\Facades\Translatable;
use RoundlyConsulting\Translatable\Support\LocaleGuard;
use RoundlyConsulting\Translatable\Tests\Fixtures\ExcludingTopic;
use RoundlyConsulting\Translatable\Tests\Fixtures\Topic;
use RoundlyConsulting\Translatable\View\Components\TranslationStatus;

/**
 * The wire contracts the Rust twin (translatable-for-rust-laravel) must reproduce, generated from
 * this package's own code. `tests/Unit/ContractFixturesTest.php` pins every file in
 * `tests/Fixtures/contract/`; set `TRANSLATABLE_WRITE_CONTRACT=1` to regenerate them after an
 * intended change (then run `./parity.sh --rust --sync translatable`).
 *
 * Locale maps are written as `[locale, value]` pairs so their order survives every JSON reader.
 */
final class ContractFixtures
{
    /** @var array<string, string>|null */
    private static ?array $generated = null;

    /** @return array<string, string> file name => contents */
    public static function all(): array
    {
        return self::$generated ??= [
            'read.json' => self::encode(self::read()),
            'storage.json' => self::encode(self::storage()),
            'resolve.json' => self::encode(self::resolve()),
            'input.json' => self::encode(self::input()),
            'locales.json' => self::encode(self::locales()),
            'status.json' => self::encode(self::status()),
        ];
    }

    /**
     * A stored column value (the raw JSON text) and the locale map `readMap()` reads from it.
     *
     * @return list<array{raw: string, map: list<array{0: string, 1: string}>}>
     */
    public static function read(): array
    {
        $raws = [
            '{"en":"Investing","sk":"Investovanie"}',
            '{"sk":"Investovanie","en":"Investing"}',
            '{"en":null,"sk":"x"}',
            '{"en":"","sk":"x"}',
            '{"en":"  ","sk":"0"}',
            '{"en":true,"sk":false,"de":"x"}',
            '{"en":{"x":1},"sk":["a"],"de":"ok","fr":{}}',
            '{"en":5,"sk":-3,"de":0,"fr":-0}',
            '{"en":1.5,"sk":5.0,"de":-0.0,"fr":1e2,"it":0.1,"es":0.30000000000000004}',
            '{"en":1e20,"sk":1.5e-7,"de":0.0001,"fr":0.00001,"it":123456789012345.0,"es":12345678901234.0}',
            '{"en":99999999999999.9,"sk":0.1234567890123456,"de":-2.5e-10,"fr":1.0E+15,"it":7e14,"es":3.14159265358979}',
            '{"en":12345678901234567890,"sk":9223372036854775807,"de":-9223372036854775808,"fr":9223372036854775808}',
            '{"en":"a","en":"b","sk":"c"}',
            '{"en":"a","sk":"c","en":null}',
            '{"5":"x","en":"y","05":"z"}',
            '{"sk":"Čaj č","en":"a\/b","de":"😀"}',
            '["a","b",null,""]',
            '"legacy"',
            '5',
            'null',
            '',
            'not json',
            '{}',
            '[]',
        ];

        $cases = [];

        foreach ($raws as $raw) {
            $topic = new Topic;
            $topic->setRawAttributes(['name' => $raw]);

            $cases[] = ['raw' => $raw, 'map' => self::pairs($topic->getTranslations('name'))];
        }

        return $cases;
    }

    /**
     * A locale map handed to `setTranslations()` and the JSON `writeMap()` stores, or the error
     * it throws (`invalid_locale`, `invalid_value`).
     *
     * @return list<array{input: list<array{0: string, 1: mixed}>, stored?: string, error?: string}>
     */
    public static function storage(): array
    {
        $inputs = [
            [['en', 'Investing'], ['sk', 'Investovanie']],
            [['sk', 'b'], ['en', 'a']],
            [['en', ''], ['sk', null], ['de', 'x']],
            [],
            [['en', ''], ['sk', null]],
            [['en', 5], ['sk', 1.5], ['de', -0.0], ['fr', 0], ['it', 1.0e20], ['es', 0.1 + 0.2]],
            [['sk', "a/b \"q\" \\ \n\t\r\u{8}\u{c}\u{1f}\u{7f} é Čaj 😀 <>&'"]],
            [['en', "line\u{2028}separator\u{2029}end"]],
            [['en_US', 'x'], ['pt-BR', 'y'], ['zh_Hans_CN', 'z']],
            [['en', 'x'], ['en US', 'y']],
            [['en', 'x'], ["en\n", 'y']],
            [['<script>', 'x']],
            [['bad key', null]],
            [['', 'x']],
            [['EN', 'x']],
            [['en', true]],
            [['en', false]],
            [['en', ['x']]],
            [['sk', 'ok'], ['en', ['nested' => 'x']]],
        ];

        $cases = [];

        foreach ($inputs as $input) {
            $map = [];

            foreach ($input as [$locale, $value]) {
                $map[$locale] = $value;
            }

            $case = ['input' => $input];

            try {
                $topic = new Topic;
                /** @var array<string, string> $map */
                $topic->setTranslations('name', $map);
                $case['stored'] = (string) $topic->getAttributes()['name'];
            } catch (InvalidLocaleException) {
                $case['error'] = 'invalid_locale';
            } catch (InvalidTranslationValueException) {
                $case['error'] = 'invalid_value';
            }

            $cases[] = $case;
        }

        return $cases;
    }

    /**
     * `Translatable::resolve()` over every combination of map, requested locale, fallback locale
     * (`''` = none), mode and supported-locale order.
     *
     * @return list<array{map: string, locale: string, fallback: string, mode: string, supported: list<string>, value: string|null}>
     */
    public static function resolve(): array
    {
        $maps = [
            '{}',
            '{"en":"E","sk":"S"}',
            '{"sk":"S"}',
            '{"de":"D","fr":"F"}',
            '{"zz":"Z","aa":"A","cs":"C"}',
            '{"en":"","sk":"S","de":null}',
            '{"en":5,"de":true,"fr":1.5}',
            '{"pt-BR":"P","en":"E"}',
        ];
        $supportedSets = [['en', 'sk'], ['sk', 'en'], []];
        $cases = [];

        foreach ($supportedSets as $supported) {
            config()->set('translatable.locales', $supported);

            foreach ($maps as $raw) {
                /** @var array<array-key, mixed> $map */
                $map = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

                foreach (['en', 'sk', 'de', 'pt-BR'] as $locale) {
                    foreach (['en', 'de', ''] as $fallback) {
                        foreach (FallbackMode::cases() as $mode) {
                            $cases[] = [
                                'map' => $raw,
                                'locale' => $locale,
                                'fallback' => $fallback,
                                'mode' => $mode->value,
                                'supported' => $supported,
                                'value' => Translatable::resolve($map, $locale, $mode, $fallback),
                            ];
                        }
                    }
                }
            }
        }

        config()->set('translatable.locales', ['en', 'sk']);

        return $cases;
    }

    /**
     * `Translatable::fromInput()` for request input under a current locale.
     *
     * @return list<array{input: mixed, current: string, supported: list<string>, map: list<array{0: string, 1: string}>}>
     */
    public static function input(): array
    {
        $inputs = [
            'Hello',
            '',
            5,
            null,
            true,
            ['en' => 'a', 'sk' => '', 'de' => 'x', 'fr' => null, 'cs' => 5],
            ['sk' => 'b', 'en' => 'a'],
            ['a', 'b'],
            ['en' => ['nested'], 'sk' => 'ok'],
        ];
        $cases = [];

        foreach ([['en', 'sk'], ['sk', 'en', 'cs']] as $supported) {
            config()->set('translatable.locales', $supported);

            foreach (['en', 'de'] as $current) {
                app()->setLocale($current);

                foreach ($inputs as $input) {
                    $cases[] = [
                        'input' => $input,
                        'current' => $current,
                        'supported' => $supported,
                        'map' => self::pairs(Translatable::fromInput($input)),
                    ];
                }
            }
        }

        config()->set('translatable.locales', ['en', 'sk']);
        app()->setLocale('en');

        return $cases;
    }

    /**
     * The locale-key and identifier allowlists.
     *
     * @return array{locales: list<array{0: string, 1: bool}>, identifiers: list<array{0: string, 1: bool}>}
     */
    public static function locales(): array
    {
        $locales = [
            'en', 'sk', 'en_US', 'pt-BR', 'zh_Hans_CN', 'sr__lat', 'en-Latn-US-variant1', 'abc', 'en_us',
            'en-12345678', 'en-123456789', 'en-u', 'en-', 'en_', 'EN', 'e', 'abcd', '1en', 'ü', 'en US',
            "en\n", "en\r", "'en'", 'en;drop', '<b>', '', 'de-DE-x', 'en.US', 'en--US', 'en-US-'.str_repeat('a', 8),
        ];
        $identifiers = ['name', '_x', 'x1', 'Name_2', '1x', 'na-me', 'name;', "name\n", 'topics.name', '', 'ü', 'a b'];

        return [
            'locales' => array_map(static fn (string $locale): array => [$locale, LocaleGuard::isValid($locale)], $locales),
            'identifiers' => array_map(
                static fn (string $identifier): array => [$identifier, LocaleGuard::isValidIdentifier($identifier)],
                $identifiers,
            ),
        ];
    }

    /**
     * Whole-model translation status and the rendered status badge, for `[name, description, slug]`
     * models with and without the slug excluded.
     *
     * @return list<array<string, mixed>>
     */
    public static function status(): array
    {
        $rows = [
            [],
            ['name' => ['en' => 'Investing']],
            ['name' => ['en' => 'Investing', 'sk' => 'Investovanie'], 'slug' => ['en' => 'investing']],
            [
                'name' => ['en' => 'Investing', 'sk' => 'Investovanie', 'de' => 'Investieren'],
                'description' => ['en' => 'A guide', 'sk' => 'Sprievodca', 'de' => 'Ein Leitfaden'],
                'slug' => ['en' => 'investing', 'sk' => 'investovanie', 'de' => 'investieren'],
            ],
            [
                'name' => ['en' => 'Investing', 'sk' => 'Investovanie', 'de' => 'Investieren', 'fr' => 'Investir'],
                'description' => ['en' => 'A guide', 'sk' => 'Sprievodca', 'de' => 'Ein Leitfaden'],
            ],
        ];
        $cases = [];

        foreach ([['en', 'sk', 'de'], ['sk', 'en'], []] as $supported) {
            config()->set('translatable.locales', $supported);

            foreach ([false, true] as $excludeSlug) {
                foreach ($rows as $row) {
                    $topic = $excludeSlug ? new ExcludingTopic : new Topic;

                    foreach ($row as $attribute => $map) {
                        $topic->setTranslations($attribute, $map);
                    }

                    $html = [];

                    foreach (['en', 'sk'] as $locale) {
                        app()->setLocale($locale);
                        $html[$locale] = Blade::renderComponent(new TranslationStatus($topic));
                    }

                    $cases[] = [
                        'supported' => $supported,
                        'exclude_slug' => $excludeSlug,
                        'row' => array_map(self::pairs(...), $row),
                        'missing' => [
                            'name' => $topic->missingLocales('name'),
                            'description' => $topic->missingLocales('description'),
                            'slug' => $topic->missingLocales('slug'),
                        ],
                        'missing_translations' => $topic->missingTranslations(),
                        'fully_translated' => $topic->isFullyTranslated(),
                        'completeness' => $topic->translationCompleteness(),
                        'html' => $html,
                    ];
                }
            }
        }

        config()->set('translatable.locales', ['en', 'sk']);
        app()->setLocale('en');

        return $cases;
    }

    /**
     * @param  array<array-key, mixed>  $map
     * @return list<array{0: string, 1: mixed}>
     */
    private static function pairs(array $map): array
    {
        $pairs = [];

        foreach ($map as $locale => $value) {
            $pairs[] = [(string) $locale, $value];
        }

        return $pairs;
    }

    private static function encode(mixed $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
    }
}
