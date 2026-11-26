<?php

declare(strict_types=1);

use App\Support\Phone;

it('normalises every common way of writing a Kenyan mobile number', function (string $raw) {
    expect(Phone::normalise($raw))->toBe('+254700000001');
})->with(['0700 000 001', '0700000001', '700000001', '254700000001', '+254 700 000 001', '+254-700-000-001']);

it('handles the 01xx range and rejects non-mobiles', function () {
    expect(Phone::normalise('0110 000 001'))->toBe('+254110000001')
        ->and(Phone::normalise('020 123 4567'))->toBeNull()
        ->and(Phone::normalise('12345'))->toBeNull()
        ->and(Phone::normalise(null))->toBeNull()
        ->and(Phone::normalise('+44 7700 900123'))->toBeNull();
});

it('formats for display', function () {
    expect(Phone::display('+254700000001'))->toBe('0700 000 001');
});
