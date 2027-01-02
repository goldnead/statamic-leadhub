<?php

use Goldnead\Leadhub\Contracts\Repositories\ContactRepository;
use Goldnead\Leadhub\Facades\LeadHub;
use Goldnead\Leadhub\Models\Contact;
use Goldnead\Leadhub\Services\ContactMergeService;
use Illuminate\Support\Facades\DB;

/**
 * statamic-marketing decides whether to send by looking up the ADDRESS
 * (findByEmailNormalized, then do_not_contact). After a merge both addresses
 * must still answer "no" when the person said no under either one.
 */
beforeEach(function (): void {
    // One test is about the flat driver and must run under it.
    if (config('leadhub.storage.driver') === 'flat' && ! str_contains(test()->name(), 'second_time')) {
        test()->markTestSkipped('Merging targets the eloquent driver.');
    }
});

it('opts out a second time on the flat driver without asking for the table', function (): void {
    if (config('leadhub.storage.driver') !== 'flat') {
        test()->markTestSkipped('Needs the flat repositories, see the flat run.');
    }
    $contact = LeadHub::create(['email' => 'flat@example.com']);
    LeadHub::optOut($contact['id']);

    DB::enableQueryLog();
    LeadHub::optOut($contact['id']);

    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'leadhub_contacts"'))->all())->toBe([]);
});

it('keeps the opt-out of the winner valid for the loser address', function (): void {
    $verlierer = Contact::factory()->create(['email' => 'alt@example.com', 'do_not_contact' => false]);
    $gewinner = Contact::factory()->create(['email' => 'neu@example.com', 'do_not_contact' => true]);

    app(ContactMergeService::class)->merge($verlierer, $gewinner);

    $found = app(ContactRepository::class)->findByEmailNormalized('alt@example.com');

    expect((bool) $found->do_not_contact)->toBeTrue();
});

it('carries a later opt-out under the loser address to the winner', function (): void {
    $verlierer = Contact::factory()->create(['email' => 'alt2@example.com', 'do_not_contact' => false]);
    $gewinner = Contact::factory()->create(['email' => 'neu2@example.com', 'do_not_contact' => false]);

    app(ContactMergeService::class)->merge($verlierer, $gewinner);

    $found = app(ContactRepository::class)->findByEmailNormalized('alt2@example.com');
    LeadHub::optOut($found->uuid);

    expect((bool) $gewinner->refresh()->do_not_contact)->toBeTrue();
});

/** The link the way earlier releases left it: no opt-out copied anywhere. */
function linkAsMerged(Contact $loser, Contact $winner): void
{
    DB::table('leadhub_contacts')->where('id', $loser->id)->update(['merged_into_contact_id' => $winner->id]);
}

it('covers contacts merged before the fix, through a chain and across siblings', function (): void {
    [$a, $b, $c, $d] = Contact::factory()->count(4)->create(['do_not_contact' => false]);
    linkAsMerged($a, $b);
    linkAsMerged($b, $c);
    linkAsMerged($d, $c);
    DB::table('leadhub_contacts')->where('id', $a->id)->update(['do_not_contact' => true]);

    foreach ([$b, $c, $d] as $member) {
        expect($member->refresh()->do_not_contact)->toBeTrue();
    }
});

it('writes a later opt-out down a chain of merges', function (): void {
    [$a, $b, $c] = Contact::factory()->count(3)->create(['do_not_contact' => false]);
    app(ContactMergeService::class)->merge($a, $b);
    app(ContactMergeService::class)->merge($b->refresh(), $c);

    LeadHub::optOut($a->uuid);

    expect(Contact::query()->contactable()->whereKey([$a->id, $b->id, $c->id])->count())->toBe(0);
});

it('still writes and records an opt-out on a record a merged sibling already blocks', function (bool $columnFilled): void {
    [$a, $b] = Contact::factory()->count(2)->create(['do_not_contact' => false]);
    linkAsMerged($a, $b);
    DB::table('leadhub_contacts')->whereIn('id', $columnFilled ? [$a->id, $b->id] : [$a->id])->update(['do_not_contact' => true]);

    $report = LeadHub::optOut($b->uuid);

    expect((bool) DB::table('leadhub_contacts')->where('id', $b->id)->value('do_not_contact'))->toBeTrue()
        ->and($report['opt_out']['opted_out_at'])->not->toBeNull();
})->with([false, true]);

it('sees the opt-out through a select that did not load the brand', function (): void {
    [$a, $b] = Contact::factory()->count(2)->create(['do_not_contact' => false]);
    linkAsMerged($a, $b);
    DB::table('leadhub_contacts')->where('id', $a->id)->update(['do_not_contact' => true]);

    expect(Contact::query()->select(['id', 'do_not_contact'])->find($b->id)->do_not_contact)->toBeTrue();
});

it('asks the database nothing on the flat-file driver', function (): void {
    config()->set('leadhub.storage.driver', 'flat');
    $contact = (new Contact)->forceFill(['id' => 'flat-uuid', 'do_not_contact' => false]);
    $contact->exists = true;

    DB::enableQueryLog();

    expect($contact->do_not_contact)->toBeFalse()->and(DB::getQueryLog())->toBe([]);
});

it('terminates on a cycle', function (): void {
    [$a, $b] = Contact::factory()->count(2)->create(['do_not_contact' => false]);
    linkAsMerged($a, $b);
    linkAsMerged($b, $a);

    expect($a->refresh()->do_not_contact)->toBeFalse();

    LeadHub::optOut($a->uuid);

    expect($b->refresh()->do_not_contact)->toBeTrue();
});

it('never reaches across brands', function (): void {
    $other = Contact::factory()->create(['do_not_contact' => false]);
    $own = Contact::factory()->create(['do_not_contact' => false]);
    DB::table('leadhub_contacts')->where('id', $other->id)->update(['brand_id' => 999]);
    linkAsMerged($other, $own);

    $own->refresh()->forceFill(['do_not_contact' => true])->save();

    expect((bool) DB::table('leadhub_contacts')->where('id', $other->id)->value('do_not_contact'))->toBeFalse();

    DB::table('leadhub_contacts')->where('id', $own->id)->update(['do_not_contact' => false]);
    DB::table('leadhub_contacts')->where('id', $other->id)->update(['do_not_contact' => true]);

    expect($own->refresh()->do_not_contact)->toBeFalse();
});
