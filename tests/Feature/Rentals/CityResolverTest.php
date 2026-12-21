<?php

namespace Tests\Feature\Rentals;

use App\Rentals\CityResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CityResolverTest extends TestCase
{
    private function geocode(array ...$components): array
    {
        return ['status' => 'OK', 'results' => [['address_components' => $components]]];
    }

    /** @test */
    public function the_city_is_the_locality_and_not_the_district()
    {
        Http::fake(['*' => Http::response($this->geocode(
            ['long_name' => 'Yopougon', 'types' => ['sublocality', 'political']],
            ['long_name' => 'Abidjan', 'types' => ['locality', 'political']],
        ))]);

        $this->assertSame('Abidjan', app(CityResolver::class)->cityAt(5.34, -4.07));
    }

    /** @test */
    public function a_city_is_asked_once()
    {
        Http::fake(['*' => Http::response($this->geocode(['long_name' => 'Abidjan', 'types' => ['locality']]))]);

        app(CityResolver::class)->cityAt(5.34, -4.07);
        app(CityResolver::class)->cityAt(5.34, -4.07);

        Http::assertSentCount(1);
    }

    /** @test */
    public function a_failure_gives_no_city_and_is_not_cached()
    {
        $answers = [
            fn () => Http::response('', 500),
            fn () => Http::response(['status' => 'REQUEST_DENIED', 'results' => []]),
            fn () => throw new ConnectionException('timeout'),
            fn () => Http::response($this->geocode(['long_name' => 'Abidjan', 'types' => ['locality']])),
        ];
        Http::fake(function () use (&$answers) {
            return array_shift($answers)();
        });
        $resolver = app(CityResolver::class);

        $this->assertNull($resolver->cityAt(5.34, -4.07));
        $this->assertNull($resolver->cityAt(5.34, -4.07));
        $this->assertNull($resolver->cityAt(5.34, -4.07));
        $this->assertSame('Abidjan', $resolver->cityAt(5.34, -4.07));
    }
}
