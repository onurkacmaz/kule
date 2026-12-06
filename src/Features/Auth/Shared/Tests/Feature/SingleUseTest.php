<?php

use Features\Auth\Shared\Support\SingleUse;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

uses(TestCase::class);

it('hands a stored value out once', function (): void {
    Cache::put('single-use-test', ['a' => 1], 60);

    expect(SingleUse::take('single-use-test'))->toBe(['a' => 1])
        ->and(SingleUse::take('single-use-test'))->toBeNull();
});

it('gives nothing to a request that arrives while another is taking the value', function (): void {
    Cache::put('single-use-test', ['a' => 1], 60);
    $other = Cache::lock(SingleUse::lockName('single-use-test'), 5);
    $other->get();

    expect(SingleUse::take('single-use-test'))->toBeNull();

    $other->release();
});

it('runs exclusive work once at a time and answers busy otherwise', function (): void {
    expect(SingleUse::exclusive('single-use-test', fn () => 'done', busy: 'busy'))->toBe('done');

    $other = Cache::lock(SingleUse::lockName('single-use-test'), 5);
    $other->get();

    expect(SingleUse::exclusive('single-use-test', fn () => 'done', busy: 'busy'))->toBe('busy');

    $other->release();
});
