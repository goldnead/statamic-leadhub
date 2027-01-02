<?php

namespace Goldnead\Leadhub\Models;

use Goldnead\BrandContext\Concerns\HasBrand;
use Goldnead\Leadhub\Database\Factories\ContactFactory;
use Goldnead\Leadhub\Models\Concerns\ScopesPivotToBrand;
use Goldnead\Leadhub\Services\RevenueService;
use Goldnead\Leadhub\Support\EmailNormalizer;
use Goldnead\Leadhub\Support\PhoneNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Only the columns written after the baseline, declared for the analyser.
 *
 * The rest of this model's schema sits in the PHPStan baseline, which this
 * repo treats as a ratchet: shrink it when you touch a file, never grow it.
 * Declaring exactly the post-baseline columns keeps the frozen entries
 * matching while new code stays analysable.
 *
 * `do_not_contact` ist das, was eine Abmeldung setzt. Die Spalte gibt es seit
 * 2026-07-01, den Cast und den `contactable`-Scope auch — nur die Deklaration
 * fehlte, und damit sah die Analyse einen Zugriff auf eine Eigenschaft, die es
 * angeblich nicht gibt. Aufgefallen 2026-09-06 als roter Larastan-Lauf in
 * `statamic-marketing`, das `$contact->do_not_contact` liest, um niemanden
 * anzuschreiben, der sich abgemeldet hat. Der Fehler erschien dort, gehoerte
 * aber hierher: dieses Paket besitzt das Modell.
 *
 * Mit der Deklaration schrumpft die Baseline um drei Eintraege — die Ratsche in
 * die richtige Richtung.
 *
 * Nachtrag 2026-09-08: `email` und `status` sind aelter als die Baseline und
 * stehen trotzdem hier. Sobald `Company::contacts()` seine Generics behielt,
 * loeste sich `$contact` in den gemappten Closures von `Model` zu `Contact`
 * auf — und die eingefrorenen `Model::$…`-Eintraege trafen nichts mehr,
 * waehrend dieselben Zugriffe unter dem echten Klassennamen neu auftauchten.
 * Beide Spalten zu deklarieren loest das an der Wurzel und nimmt zwoelf
 * Baseline-Eintraege mit.
 *
 * Nachtrag 2026-09-30: `uuid`, `created_at`, `last_activity_at` und
 * `archived_at` aus demselben Grund. `leadhub:kontakt` und `leadhub:heute`
 * lesen sie, und die Baseline verliert dafuer die eingefrorenen Eintraege.
 *
 * @property int $brand_id
 * @property string $uuid
 * @property Carbon|null $created_at
 * @property Carbon|null $last_activity_at
 * @property Carbon|null $archived_at
 * @property string|null $email
 * @property string|null $source
 * @property string $status
 * @property array<string, mixed>|null $custom_fields
 * @property bool $do_not_contact
 * @property int $revenue_cent
 * @property int $revenue_refunded_cent
 * @property int $purchase_count
 * @property string|null $revenue_currency
 * @property Carbon|null $first_purchase_at
 * @property Carbon|null $last_purchase_at
 */
class Contact extends Model
{
    use HasBrand;

    use HasFactory;
    use ScopesPivotToBrand;

    protected $table = 'leadhub_contacts';

    protected $guarded = [];

    protected $casts = [
        'consent' => 'boolean',
        'consent_at' => 'datetime',
        'do_not_contact' => 'boolean',
        'engagement_score' => 'integer',
        'revenue_cent' => 'integer',
        'revenue_refunded_cent' => 'integer',
        'purchase_count' => 'integer',
        'first_purchase_at' => 'datetime',
        'last_purchase_at' => 'datetime',
        'metadata_json' => 'array',
        'custom_fields' => 'array',
        'last_activity_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $contact): void {
            if (empty($contact->uuid)) {
                $contact->uuid = (string) Str::uuid();
            }

            if ($contact->email && empty($contact->email_normalized)) {
                $contact->email_normalized = EmailNormalizer::normalize($contact->email);
            }

            if ($contact->phone && empty($contact->phone_normalized)) {
                $contact->phone_normalized = PhoneNormalizer::normalize($contact->phone);
            }
        });

        static::updating(function (self $contact): void {
            if ($contact->isDirty('email') && $contact->email) {
                $contact->email_normalized = EmailNormalizer::normalize($contact->email);
            }

            if ($contact->isDirty('phone')) {
                $contact->phone_normalized = PhoneNormalizer::normalize($contact->phone);
            }
        });

        // Write an opt-out onto every record of the person, so that queries on
        // the column agree with the attribute below.
        static::saved(function (self $contact): void {
            if (($contact->wasChanged(['do_not_contact', 'merged_into_contact_id']) || $contact->wasRecentlyCreated)
                && $contact->do_not_contact && $contact->isLinkedByMerge()) {
                $contact->mergeGroup()->where('do_not_contact', false)->update(['do_not_contact' => true]);
            }
        });
    }

    /**
     * An opt-out is about the person: true as soon as any record merged with
     * this one carries it. Resolved on read as well, so that merges made before
     * this existed are covered without a data migration.
     *
     * @return Attribute<bool, bool>
     */
    protected function doNotContact(): Attribute
    {
        return Attribute::get(fn ($value): bool => (bool) $value
            || ($this->isLinkedByMerge() && $this->mergeGroup()->where('do_not_contact', true)->exists()));
    }

    /**
     * One cheap query for the ordinary, never merged record. Never on the
     * flat-file driver: it has no merging and no table to ask.
     */
    protected function isLinkedByMerge(): bool
    {
        if (! $this->exists || config('leadhub.storage.driver', 'eloquent') !== 'eloquent') {
            return false;
        }

        return $this->brandTable()
            ->where(fn (QueryBuilder $query) => $query
                ->where('merged_into_contact_id', $this->getKey())
                ->orWhere(fn (QueryBuilder $own) => $own->where('id', $this->getKey())->whereNotNull('merged_into_contact_id')))
            ->exists();
    }

    /** A base query on the contacts of this record's own brand. */
    protected function brandTable(): QueryBuilder
    {
        $table = fn (): QueryBuilder => DB::connection($this->getConnectionName())->table($this->getTable());

        // A partial select may not have loaded the brand: ask, never assume none.
        $brandId = array_key_exists('brand_id', $this->attributes)
            ? $this->attributes['brand_id']
            : $table()->where('id', $this->getKey())->value('brand_id');

        return $table()->where('brand_id', $brandId);
    }

    /**
     * This record and everything connected to it through merges, in either
     * direction, within its own brand. Safe against cycles in the data.
     *
     * A base query on purpose: no global brand scope (the brand is filtered
     * explicitly), and no model accessors to recurse into.
     */
    protected function mergeGroup(): QueryBuilder
    {
        $ids = [$this->getKey()];
        $frontier = $ids;

        while ($frontier !== []) {
            $linked = $this->brandTable()
                ->whereIn('merged_into_contact_id', $frontier)
                ->pluck('id')
                ->merge($this->brandTable()->whereIn('id', $frontier)->whereNotNull('merged_into_contact_id')->pluck('merged_into_contact_id'))
                ->all();

            $frontier = array_values(array_unique(array_diff($linked, $ids)));
            $ids = array_merge($ids, $frontier);
        }

        return $this->brandTable()->whereIn('id', $ids);
    }

    /**
     * Display name preference: full_name → "first last" → email.
     */
    public function displayName(): string
    {
        if ($this->full_name) {
            return $this->full_name;
        }

        $combined = trim(($this->first_name ?? '').' '.($this->last_name ?? ''));

        if ($combined !== '') {
            return $combined;
        }

        return $this->email ?? __('leadhub::contacts.unnamed');
    }

    public function isArchived(): bool
    {
        return ! is_null($this->archived_at);
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class)->orderByDesc('created_at');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(Note::class)->orderByDesc('created_at');
    }

    /**
     * The money facts contributed about this person, newest first.
     *
     * The totals on the contact are a cache of exactly this; when the two
     * disagree, these rows are right — see {@see RevenueService::recalculate()}.
     */
    public function revenueEntries(): HasMany
    {
        return $this->hasMany(RevenueEntry::class, 'contact_id')->orderByDesc('occurred_at');
    }

    /** Paid minus refunded, in the minor unit. Never below zero. */
    public function netRevenueCent(): int
    {
        return max(0, (int) $this->revenue_cent - (int) $this->revenue_refunded_cent);
    }

    public function followups(): HasMany
    {
        return $this->hasMany(Followup::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->scopePivotToOwnBrand(
            $this->belongsToMany(
                Tag::class,
                'leadhub_contact_tag',
                'contact_id',
                'tag_id'
            )->withTimestamps()
        );
    }

    /** @return BelongsToMany<Company, $this> */
    public function companies(): BelongsToMany
    {
        return $this->scopePivotToOwnBrand(
            $this->belongsToMany(
                Company::class,
                'leadhub_contact_company',
                'contact_id',
                'company_id'
            )->withPivot(['relationship_label', 'is_primary', 'brand_id'])->withTimestamps()
        );
    }

    /** The surviving contact this one was merged into (if any). */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_contact_id');
    }

    /** Contacts that were merged into this one. */
    public function mergedContacts(): HasMany
    {
        return $this->hasMany(self::class, 'merged_into_contact_id');
    }

    public function isMerged(): bool
    {
        return ! is_null($this->merged_into_contact_id);
    }

    /** Only contacts that have not been merged away. */
    public function scopeUnmerged(Builder $query): Builder
    {
        return $query->whereNull('merged_into_contact_id');
    }

    /** Contacts that are reachable (not opted out). */
    public function scopeContactable(Builder $query): Builder
    {
        return $query->where('do_not_contact', false);
    }

    public function activeFollowup()
    {
        return $this->followups()
            ->whereNull('completed_at')
            ->orderBy('due_at')
            ->first();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function scopeArchived(Builder $query): Builder
    {
        return $query->whereNotNull('archived_at');
    }

    public function scopeWithStatus(Builder $query, string|array $status): Builder
    {
        return $query->whereIn('status', (array) $status);
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        if (! $term) {
            return $query;
        }

        $like = '%'.$term.'%';

        return $query->where(function (Builder $q) use ($like): void {
            $q->where('full_name', 'like', $like)
                ->orWhere('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('phone', 'like', $like)
                ->orWhere('company', 'like', $like);
        });
    }

    protected static function newFactory(): ContactFactory
    {
        return ContactFactory::new();
    }
}
