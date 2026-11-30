<?php

namespace Tests\Unit\Payments;

use App\Payments\PhoneNumber;
use PHPUnit\Framework\TestCase;

class PhoneNumberTest extends TestCase
{
    /** @test */
    public function it_normalizes_ivorian_numbers()
    {
        foreach (['07 00 00 00 01', '0700000001', '2250700000001', '+225 07 00 00 00 01'] as $raw) {
            $this->assertSame('+2250700000001', PhoneNumber::normalizeCi($raw), $raw);
        }
    }

    /** @test */
    public function it_rejects_invalid_numbers()
    {
        foreach (['070000000', '07000000011', 'abc', '+33612345678'] as $raw) {
            $this->assertNull(PhoneNumber::normalizeCi($raw), $raw);
        }
    }
}
