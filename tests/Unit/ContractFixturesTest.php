<?php

declare(strict_types=1);

use RoundlyConsulting\Translatable\Tests\Support\ContractFixtures;

/**
 * The wire contracts the Rust twin copies byte for byte (`./parity.sh --rust translatable`). A
 * drift here is a contract change: regenerate with TRANSLATABLE_WRITE_CONTRACT=1, then sync the
 * twin.
 */
it('keeps every contract fixture in step with the code', function (string $name): void {
    $contents = ContractFixtures::all()[$name];
    $path = dirname(__DIR__).'/Fixtures/contract/'.$name;

    if (getenv('TRANSLATABLE_WRITE_CONTRACT') === '1') {
        file_put_contents($path, $contents);
    }

    expect(file_exists($path))->toBeTrue("Missing contract fixture {$name}: run with TRANSLATABLE_WRITE_CONTRACT=1")
        ->and(file_get_contents($path))->toBe($contents);
})->with(['read.json', 'storage.json', 'resolve.json', 'input.json', 'locales.json', 'status.json']);

it('reads legacy values the way the model does', function (): void {
    $cases = array_column(ContractFixtures::read(), 'map', 'raw');

    expect($cases['{"en":5,"sk":-3,"de":0,"fr":-0}'])->toBe([['en', '5'], ['sk', '-3'], ['de', '0'], ['fr', '0']])
        ->and($cases['{"en":"a","en":"b","sk":"c"}'])->toBe([['en', 'b'], ['sk', 'c']])
        ->and($cases['"legacy"'])->toBe([]);
});

it('covers every fallback mode in the resolver corpus', function (): void {
    $cases = ContractFixtures::resolve();

    expect(count($cases))->toBe(3 * 8 * 4 * 3 * 3)
        ->and(array_unique(array_column($cases, 'mode')))->toBe(['none', 'fallback', 'any']);
});

it('records both write errors in the storage corpus', function (): void {
    expect(array_count_values(array_filter(array_column(ContractFixtures::storage(), 'error'))))
        ->toBe(['invalid_locale' => 6, 'invalid_value' => 4]);
});
