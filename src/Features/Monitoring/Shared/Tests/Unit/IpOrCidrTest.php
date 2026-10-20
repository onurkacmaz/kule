<?php

use Features\Monitoring\Shared\Rules\IpOrCidr;

it('accepts addresses and ranges', function (string $value): void {
    expect(IpOrCidr::isValid($value))->toBeTrue();
})->with(['203.0.113.10', '2001:db8::1', '10.0.0.0/8', '2001:db8::/32', '0.0.0.0/0']);

it('rejects anything else', function (string $value): void {
    expect(IpOrCidr::isValid($value))->toBeFalse();
})->with(['example.com', '10.0.0.0/33', '2001:db8::/129', '10.0.0.1/', '10.0.0.1/a', 'nope/8', '']);
