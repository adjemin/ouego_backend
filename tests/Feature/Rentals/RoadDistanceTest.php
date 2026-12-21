<?php

namespace Tests\Feature\Rentals;

use App\Rentals\RoadDistance;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\Support\CreatesRentals;
use Tests\TestCase;

class RoadDistanceTest extends TestCase
{
    use CreatesRentals;

    private function distances(array $origins): array
    {
        return app(RoadDistance::class)->toSite($origins, 5.36, -3.98);
    }

    private function matrix(array ...$elements): array
    {
        return ['status' => 'OK', 'rows' => array_map(fn ($e) => ['elements' => [$e]], $elements)];
    }

    /** @test */
    public function twenty_origins_make_one_request()
    {
        $this->fakeGoogle(12.3);
        $origins = [];
        for ($id = 1; $id <= 20; $id++) {
            $origins[$id] = [5.30 + $id / 100, -4.00];
        }

        $this->assertSame(array_fill_keys(range(1, 20), 12.3), $this->distances($origins));
        Http::assertSentCount(1);
    }

    /** @test */
    public function each_distance_goes_back_to_its_own_origin()
    {
        Http::fake(['*' => Http::response($this->matrix(
            ['status' => 'OK', 'distance' => ['value' => 5000]],
            ['status' => 'ZERO_RESULTS'],
            ['status' => 'OK', 'distance' => ['value' => 9000]],
        ))]);

        $this->assertSame([7 => 5.0, 3 => null, 9 => 9.0], $this->distances([7 => [5.1, -4.0], 3 => [5.2, -4.0], 9 => [5.3, -4.0]]));
    }

    /** @test */
    public function only_missing_origins_are_requested()
    {
        $this->fakeGoogle();
        $this->distances([1 => [5.30, -4.00]]);
        $this->distances([1 => [5.30, -4.00], 2 => [5.31, -4.00]]);
        $this->distances([1 => [5.30001, -4.00001], 2 => [5.31, -4.00]]);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['origins'] === '5.3100,-4.0000');
    }

    /** @test */
    public function no_origin_makes_no_request()
    {
        Http::fake();

        $this->assertSame([], $this->distances([]));
        Http::assertNothingSent();
    }

    /**
     * @test
     * @dataProvider failures
     */
    public function failures_return_null_and_are_not_cached(callable $failure)
    {
        $answers = [$failure, fn () => Http::response($this->matrix(['status' => 'OK', 'distance' => ['value' => 12000]]))];
        Http::fake(function () use (&$answers) {
            return array_shift($answers)();
        });

        $this->assertSame([1 => null], $this->distances([1 => [5.30, -4.00]]));
        $this->assertSame([1 => 12.0], $this->distances([1 => [5.30, -4.00]]));
    }

    public static function failures(): array
    {
        return [
            'erreur 500' => [fn () => Http::response('', 500)],
            'délai dépassé' => [fn () => throw new ConnectionException('timeout')],
            'clé refusée' => [fn () => Http::response(['status' => 'REQUEST_DENIED'])],
            'aucune route' => [fn () => Http::response(['status' => 'OK', 'rows' => [['elements' => [['status' => 'ZERO_RESULTS']]]]])],
            'réponse vide' => [fn () => Http::response(['status' => 'OK', 'rows' => []])],
        ];
    }
}
