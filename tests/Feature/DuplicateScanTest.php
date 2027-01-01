<?php

use Goldnead\BrandContext\Facades\BrandContext;
use Goldnead\BrandContext\Models\Brand;
use Goldnead\Leadhub\Models\Contact;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * `leadhub:dubletten` only reports. It never merges, writes or fires.
 */
function dubletten(array $arguments = []): array
{
    $exit = Artisan::call('leadhub:dubletten', $arguments + ['--json' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(0, $output);

    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function person(string $email, array $more = []): Contact
{
    return Contact::create($more + ['email' => $email, 'status' => 'new']);
}

/** @return array<string, list<string>> "1-2" => reasons */
function pairs(array $result): array
{
    return collect($result['pairs'])
        ->mapWithKeys(fn (array $p) => [$p['contacts'][0]['id'].'-'.$p['contacts'][1]['id'] => $p['reasons']])
        ->all();
}

beforeEach(function (): void {
    if (config('leadhub.storage.driver', 'eloquent') !== 'eloquent') {
        $this->markTestSkipped('Duplicate scan reads the database driver only.');
    }
});

it('finds the four kinds of likely duplicate and says why', function (): void {
    $phoneA = person('a@one.test', ['phone' => '+49 170 1234567']);
    $phoneB = person('b@two.test', ['phone' => '0049 170 1234567']);
    $plusA = person('carla@firm.test');
    $plusB = person('carla+news@firm.test');
    $typoA = person('dora@gmail.com');
    $typoB = person('dora@gmial.com');
    $nameA = person('j.meier@chor.test', ['first_name' => 'Johanna', 'last_name' => 'Meier']);
    $nameB = person('johanna@chor.test', ['full_name' => 'Johanna Meyer']);

    // Same name, other domain: not enough on its own.
    person('johanna@else.test', ['full_name' => 'Johanna Meier']);
    // Same domain, other person.
    person('peter@chor.test', ['full_name' => 'Peter Anders']);

    $found = pairs(dubletten());

    expect($found)->toHaveCount(4)
        ->and($found["{$phoneA->id}-{$phoneB->id}"])->toBe(['phone'])
        ->and($found["{$plusA->id}-{$plusB->id}"])->toBe(['plus_address'])
        ->and($found["{$typoA->id}-{$typoB->id}"])->toBe(['typo_domain'])
        ->and($found["{$nameA->id}-{$nameB->id}"])->toBe(['name_domain']);
});

it('leaves out merged contacts and changes nothing', function (): void {
    $winner = person('x@firm.test');
    person('x+1@firm.test', ['merged_into_contact_id' => $winner->id]);
    person('y@firm.test', ['phone' => '+49 171 7654321']);
    person('z@firm.test', ['phone' => '+49 171 7654321']);

    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });

    $result = dubletten();

    expect($result['total'])->toBe(1)->and($writes)->toBe([]);
});

it('never pairs across brands', function (): void {
    config()->set('brand-context.multi_brand', true);
    $first = Brand::create(['handle' => 'eins', 'name' => 'Eins']);
    $second = Brand::create(['handle' => 'zwei', 'name' => 'Zwei']);

    BrandContext::runFor($first, fn () => person('k@a.test', ['phone' => '+49 30 1111111']));
    BrandContext::runFor($second, fn () => person('l@b.test', ['phone' => '+49 30 1111111']));

    expect(dubletten()['total'])->toBe(0);
});
