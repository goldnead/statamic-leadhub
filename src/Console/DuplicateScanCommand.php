<?php

namespace Goldnead\Leadhub\Console;

use Goldnead\BrandContext\Concerns\RunsForEachBrand;
use Goldnead\BrandContext\Models\Brand;
use Goldnead\Leadhub\Models\Contact;
use Goldnead\Leadhub\Services\ContactMergeService;
use Goldnead\Leadhub\Support\PhoneNormalizer;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * "Which contacts are probably the same person?" — pairs with the reason.
 *
 * Read only: nothing is merged, written or dispatched. Merging stays a decision
 * of a person, through {@see ContactMergeService}.
 * Brands are scanned one by one, so no pair ever crosses them.
 */
class DuplicateScanCommand extends Command
{
    use RunsForEachBrand;

    /** How sure each reason is on its own; a pair keeps its highest. */
    private const CONFIDENCE = [
        'plus_address' => 0.95,
        'googlemail' => 0.95,
        'typo_domain' => 0.9,
        'phone' => 0.8,
        'name_domain' => 0.7,
    ];

    private const TYPO_DOMAINS = [
        'gmial.com' => 'gmail.com', 'gmai.com' => 'gmail.com', 'gamil.com' => 'gmail.com',
        'gnail.com' => 'gmail.com', 'gmail.de' => 'gmail.com', 'gmail.con' => 'gmail.com',
        'gmx.dee' => 'gmx.de', 'gmx.ed' => 'gmx.de', 'web.dee' => 'web.de', 'wbe.de' => 'web.de',
        'hotmial.com' => 'hotmail.com', 'hotmal.com' => 'hotmail.com', 't-onlien.de' => 't-online.de',
    ];

    /** Here "same domain" says nothing about two people with one name. */
    private const FREEMAIL = [
        'gmail.com', 'googlemail.com', 'gmx.de', 'gmx.net', 'gmx.at', 'gmx.ch', 'web.de', 't-online.de',
        'yahoo.com', 'yahoo.de', 'hotmail.com', 'hotmail.de', 'outlook.com', 'outlook.de', 'live.de',
        'icloud.com', 'me.com', 'aol.com', 'posteo.de', 'mailbox.org', 'freenet.de', 'arcor.de',
    ];

    /** A key shared by more contacts is a switchboard or a placeholder, not a person. */
    private const MAX_SHARED = 10;

    private int $sharedSkipped = 0;

    protected $signature = 'leadhub:dubletten
        {--json : Print JSON instead of text}
        {--brand= : Only this brand (handle or id)}';

    protected $description = 'List likely duplicate contacts with the reason. Read only, never merges.';

    /** The "Brand: x" line would break the JSON. */
    protected function shouldAnnounceBrand(): bool
    {
        return ! $this->option('json');
    }

    public function handle(): int
    {
        if (config('leadhub.storage.driver', 'eloquent') !== 'eloquent') {
            $this->error('The duplicate scan reads the database driver only.');

            return self::FAILURE;
        }

        $pairs = [];

        try {
            $this->forEachBrand(function (?Brand $brand) use (&$pairs): int {
                foreach ($this->scan() as $pair) {
                    $pairs[] = ['brand' => $brand?->handle] + $pair;
                }

                return self::SUCCESS;
            });
        } catch (ModelNotFoundException) {
            $this->error("Unknown brand [{$this->option('brand')}].");

            return self::FAILURE;
        }

        usort($pairs, fn (array $a, array $b) => $b['confidence'] <=> $a['confidence']);

        if ($this->option('json')) {
            $this->line((string) json_encode(
                ['total' => count($pairs), 'shared_keys_skipped' => $this->sharedSkipped, 'pairs' => $pairs],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            ));

            return self::SUCCESS;
        }

        foreach ($pairs as $pair) {
            [$a, $b] = $pair['contacts'];
            $this->line(sprintf(
                '%.2f  #%d %s  <>  #%d %s  (%s)',
                $pair['confidence'], $a['id'], $a['email'], $b['id'], $b['email'], implode(', ', $pair['reasons']),
            ));
        }

        $this->info(count($pairs).' pair(s). Nothing was merged.');

        if ($this->sharedSkipped > 0) {
            $this->line($this->sharedSkipped.' shared key(s) with more than '.self::MAX_SHARED.' contacts left out.');
        }

        return self::SUCCESS;
    }

    /**
     * The pairs inside the current brand.
     *
     * @return list<array{confidence: float, reasons: list<string>, contacts: list<array<string, mixed>>}>
     */
    private function scan(): array
    {
        $contacts = Contact::query()
            ->whereNull('merged_into_contact_id')
            ->orderBy('id')
            ->get(['id', 'email', 'email_normalized', 'phone_normalized', 'first_name', 'last_name', 'full_name']);

        /** @var array<string, array{0: Contact, 1: Contact, 2: array<string, true>}> $found */
        $found = [];
        $add = function (Contact $a, Contact $b, string $reason) use (&$found): void {
            [$a, $b] = $a->getKey() < $b->getKey() ? [$a, $b] : [$b, $a];
            $key = $a->getKey().'-'.$b->getKey();
            $found[$key] ??= [$a, $b, []];
            $found[$key][2][$reason] = true;
        };

        $this->pairUp($contacts, fn (Contact $c) => $this->phoneKey($c), 'phone', $add);

        // Same mailbox once the "+tag" is gone; only pairs that used one.
        $this->pairUp($contacts, fn (Contact $c) => $this->mailbox($c), 'plus_address', $add);

        $this->pairUp($contacts, function (Contact $c): ?string {
            [$local, $domain] = $this->parts($c);

            return $domain === null ? null : $local.'@'.(self::TYPO_DOMAINS[$domain] ?? $domain);
        }, 'typo_domain', $add);

        $this->pairUp($contacts, function (Contact $c): ?string {
            [$local, $domain] = $this->parts($c);

            return $domain === null ? null : $local.'@'.($domain === 'googlemail.com' ? 'gmail.com' : $domain);
        }, 'googlemail', $add);

        // ponytail: compares every pair within one company domain, fine for
        // some thousands per domain; block by first letter when it is not.
        // toBase(): on an Eloquent collection except() reads model keys.
        foreach ($contacts->toBase()->groupBy(fn (Contact $c) => $this->parts($c)[1] ?? '')->except(['', ...self::FREEMAIL]) as $group) {
            $named = $group->map(fn (Contact $c) => [$c, $this->nameKey($c)])
                ->filter(fn (array $row) => $row[1] !== null)->values();

            foreach ($named as $i => [$a, $name]) {
                foreach ($named->slice($i + 1) as [$b, $other]) {
                    if ($name === $other || (mb_strlen($name) >= 8 && levenshtein($name, $other) === 1)) {
                        $add($a, $b, 'name_domain');
                    }
                }
            }
        }

        return array_values(array_map(function (array $pair): array {
            [$a, $b, $reasons] = $pair;
            $reasons = array_keys($reasons);

            return [
                'confidence' => max(array_map(fn (string $r) => self::CONFIDENCE[$r], $reasons)),
                'reasons' => $reasons,
                'contacts' => array_map(fn (Contact $c) => [
                    'id' => $c->getKey(),
                    'email' => $c->email,
                    'name' => $c->displayName(),
                ], [$a, $b]),
            ];
        }, $found));
    }

    /**
     * Pair every two contacts that share a key. Two identical addresses cannot
     * exist (unique per brand), so a shared mailbox or typo key always means
     * two different spellings.
     *
     * @param  Collection<int, Contact>  $contacts
     */
    private function pairUp(Collection $contacts, callable $key, string $reason, callable $add): void
    {
        foreach ($contacts->toBase()->groupBy(fn (Contact $c) => $key($c) ?? '')->except('') as $group) {
            if ($group->count() > self::MAX_SHARED) {
                $this->sharedSkipped++;

                continue;
            }

            foreach ($group->values() as $i => $a) {
                foreach ($group->slice($i + 1) as $b) {
                    $add($a, $b, $reason);
                }
            }
        }
    }

    private function phoneKey(Contact $contact): ?string
    {
        $phone = PhoneNormalizer::normalize($contact->getAttribute('phone_normalized'));

        if ($phone === null) {
            return null;
        }

        // "0170 …", "0049 170 …" and "+49 (0) 170 …" are one number.
        // ponytail: a national number is read as German; a setting when sites abroad need it.
        $phone = (string) preg_replace(['/^00/', '/^0/', '/^\+490/'], ['+', '+49', '+49'], $phone);

        // Short entries are placeholders ("0", "123"), not a person.
        return strlen($phone) >= 7 ? $phone : null;
    }

    private function mailbox(Contact $contact): ?string
    {
        [$local, $domain] = $this->parts($contact);

        $base = explode('+', $local)[0];

        return $domain === null || $base === '' ? null : $base.'@'.$domain;
    }

    /** @return array{0: string, 1: string|null} */
    private function parts(Contact $contact): array
    {
        $email = (string) $contact->getAttribute('email_normalized');
        $at = strrpos($email, '@');

        return $at === false ? ['', null] : [substr($email, 0, $at), substr($email, $at + 1)];
    }

    /** First and last name as one lowercase string; a single word says too little. */
    private function nameKey(Contact $contact): ?string
    {
        $name = trim((string) $contact->getAttribute('full_name'))
            ?: trim($contact->getAttribute('first_name').' '.$contact->getAttribute('last_name'));
        $name = (string) preg_replace('/\s+/u', ' ', mb_strtolower($name));
        $name = strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);

        return str_contains($name, ' ') ? $name : null;
    }
}
