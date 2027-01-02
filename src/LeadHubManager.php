<?php

namespace Goldnead\Leadhub;

use Goldnead\EmailTemplates\Facades\EmailTemplates;
use Goldnead\Leadhub\Contracts\Repositories\ContactRepository;
use Goldnead\Leadhub\Contracts\Repositories\FollowupRepository;
use Goldnead\Leadhub\Contracts\Repositories\NoteRepository;
use Goldnead\Leadhub\Contracts\Repositories\SegmentRepository;
use Goldnead\Leadhub\Contracts\Repositories\TagRepository;
use Goldnead\Leadhub\Contracts\SourceProjector;
use Goldnead\Leadhub\Contracts\TimelineSource;
use Goldnead\Leadhub\Events\LeadHubContactScoreChanged;
use Goldnead\Leadhub\Events\LeadHubNoteAdded;
use Goldnead\Leadhub\Events\LeadHubStatusChanged;
use Goldnead\Leadhub\Facades\LeadHub;
use Goldnead\Leadhub\Jobs\RemoveContactFromCrmJob;
use Goldnead\Leadhub\Models\Company;
use Goldnead\Leadhub\Models\Contact;
use Goldnead\Leadhub\Models\Event;
use Goldnead\Leadhub\Models\Opportunity;
use Goldnead\Leadhub\Models\Pipeline;
use Goldnead\Leadhub\Models\RevenueEntry;
use Goldnead\Leadhub\Models\Stage;
use Goldnead\Leadhub\Models\Task;
use Goldnead\Leadhub\Services\CompanyResolver;
use Goldnead\Leadhub\Services\ContactMergeService;
use Goldnead\Leadhub\Services\ContactResolver;
use Goldnead\Leadhub\Services\CrmSyncService;
use Goldnead\Leadhub\Services\FollowupService;
use Goldnead\Leadhub\Services\IngestionService;
use Goldnead\Leadhub\Services\OpportunityService;
use Goldnead\Leadhub\Services\RevenueService;
use Goldnead\Leadhub\Services\ScoringService;
use Goldnead\Leadhub\Services\SegmentService;
use Goldnead\Leadhub\Services\StageTransitionService;
use Goldnead\Leadhub\Services\TagService;
use Goldnead\Leadhub\Services\TaskService;
use Goldnead\Leadhub\Services\TimelineService;
use Goldnead\Leadhub\Support\ContactDto;
use Goldnead\Leadhub\Support\ContactPanels;
use Goldnead\Leadhub\Support\EmailNormalizer;
use Goldnead\Leadhub\Support\SourceEvent;
use Goldnead\Leadhub\Support\Timeline\ContactTimeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The public, stable API surface for LeadHub. Resolved through the
 * {@see LeadHub} facade and consumed by sibling
 * addons (statamic-automations, statamic-webhook-manager) as well as host apps.
 *
 * Every mutating method returns a normalized array representation of the
 * affected contact so callers never need to touch Eloquent models directly.
 */
class LeadHubManager
{
    public function __construct(
        protected ContactRepository $contacts,
        protected TagRepository $tags,
        protected NoteRepository $notes,
        protected FollowupRepository $followups,
        protected ContactResolver $resolver,
        protected TagService $tagService,
        protected FollowupService $followupService,
        protected TimelineService $timeline,
        protected IngestionService $ingestion,
        protected SegmentRepository $segmentRepository,
        protected SegmentService $segmentService,
    ) {}

    // -- Reads --------------------------------------------------------------

    /** Configured status key => label map. */
    public function statuses(): array
    {
        return (array) config('leadhub.statuses', []);
    }

    /** All tags as [id, name, slug] arrays. */
    public function tags(): array
    {
        return $this->tags->all()
            ->map(fn ($tag) => ['id' => $tag->id, 'name' => $tag->name, 'slug' => $tag->slug])
            ->values()
            ->all();
    }

    /**
     * All segments as [id, name, handle, is_active, members_count] arrays.
     *
     * @return array<int,array{id:mixed,name:string,handle:string,is_active:bool,members_count:int}>
     */
    public function segments(): array
    {
        return $this->segmentRepository->all()
            ->map(fn ($segment) => [
                'id' => $segment->uuid,
                'name' => $segment->name,
                'handle' => $segment->handle,
                'is_active' => (bool) $segment->is_active,
                'members_count' => $this->segmentRepository->membersCount($segment),
            ])
            ->values()
            ->all();
    }

    /**
     * Member contact UUIDs for a segment handle, resolved LIVE from the
     * segment's rules (not the materialized pivot). Returns [] for an unknown
     * or inactive segment. This is the stable contract consumers (e.g.
     * statamic-marketing campaign audience narrowing) build on.
     *
     * @return array<int,string>
     */
    public function segmentMemberIds(string $handle): array
    {
        return $this->segmentService->resolveMemberIds($handle);
    }

    /**
     * Is a contact (by model, id, or uuid) a member of the segment identified
     * by $handle? Cheap, reactive path — evaluates the contact's fields against
     * the segment rules without scanning the whole contact set.
     */
    public function contactInSegment(Contact|int|string $contactOrId, string $handle): bool
    {
        return $this->segmentService->contactInSegment($contactOrId, $handle);
    }

    /** Find a contact by id or uuid, normalized to an array (or null). */
    public function find(int|string $id): ?array
    {
        $contact = $this->contacts->find($id);

        return $contact ? $this->present($contact) : null;
    }

    /** Find a contact by (un-normalized) email, normalized to an array (or null). */
    public function findByEmail(string $email): ?array
    {
        $contact = $this->contacts->findByEmailNormalized(
            EmailNormalizer::normalize($email)
        );

        return $contact ? $this->present($contact) : null;
    }

    // -- Writes -------------------------------------------------------------

    /**
     * Create — or update the existing match by email — a contact.
     *
     * @param  array<string,mixed>  $attributes  email, first_name, last_name,
     *                                           full_name, phone, company, status, source,
     *                                           source_form, tags[]
     */
    public function create(array $attributes): array
    {
        $dto = new ContactDto(
            email: $attributes['email'] ?? null,
            firstName: $attributes['first_name'] ?? null,
            lastName: $attributes['last_name'] ?? null,
            fullName: $attributes['full_name'] ?? null,
            phone: $attributes['phone'] ?? null,
            company: $attributes['company'] ?? null,
            tags: (array) ($attributes['tags'] ?? []),
            source: $attributes['source'] ?? null,
            sourceForm: $attributes['source_form'] ?? null,
            defaultStatus: $attributes['status'] ?? null,
        );

        [$contact] = $this->resolver->resolveOrCreate($dto);

        if (! empty($attributes['status']) && $contact->status !== $attributes['status']) {
            $this->applyStatus($contact, (string) $attributes['status']);
        }

        if (! empty($attributes['tags'])) {
            $this->tagService->attachMany($contact, (array) $attributes['tags'], silent: true);
        }

        return $this->present($this->reload($contact));
    }

    /**
     * Update an existing contact by id/uuid. Status changes route through the
     * status workflow (timeline + event).
     */
    public function update(int|string $id, array $attributes): array
    {
        $contact = $this->mustFind($id);

        $fillable = ['email', 'first_name', 'last_name', 'full_name', 'phone', 'company', 'source'];

        foreach ($fillable as $key) {
            if (array_key_exists($key, $attributes)) {
                $contact->setAttribute($key, $attributes[$key]);
            }
        }

        $this->contacts->save($contact);

        if (! empty($attributes['status']) && $contact->status !== $attributes['status']) {
            $this->applyStatus($contact, (string) $attributes['status']);
        }

        return $this->present($this->reload($contact));
    }

    public function addTag(int|string $id, string $tag): array
    {
        $contact = $this->mustFind($id);
        $this->tagService->attach($contact, $tag);

        return $this->present($this->reload($contact));
    }

    /**
     * Relative engagement-score change — the target of the automations
     * "change score" action. Resolves the contact by id/uuid (or accepts a
     * Contact), applies $delta (clamped at 0), persists, and returns the new
     * score — or null if the contact can't be found. Routes through
     * {@see ScoringService::adjust} so {@see LeadHubContactScoreChanged}
     * fires on the same mutation path as activity-based scoring.
     */
    public function adjustScore(string|Contact $contact, int $delta, ?string $reason = null): ?int
    {
        $model = $contact instanceof Contact ? $contact : $this->contacts->find($contact);

        if (! $model instanceof Contact) {
            return null;
        }

        return app(ScoringService::class)->adjust($model, $delta, $reason);
    }

    /**
     * Absolute engagement-score set. Same resolution + return contract as
     * {@see adjustScore}; fires LeadHubContactScoreChanged on a real change.
     */
    public function setScore(string|Contact $contact, int $score, ?string $reason = null): ?int
    {
        $model = $contact instanceof Contact ? $contact : $this->contacts->find($contact);

        if (! $model instanceof Contact) {
            return null;
        }

        return app(ScoringService::class)->set($model, $score, $reason);
    }

    public function removeTag(int|string $id, string $tag): array
    {
        $contact = $this->mustFind($id);
        $this->tagService->detach($contact, $tag);

        return $this->present($this->reload($contact));
    }

    public function changeStatus(int|string $id, string $status): array
    {
        $contact = $this->mustFind($id);
        $this->applyStatus($contact, $status);

        return $this->present($this->reload($contact));
    }

    /**
     * Mark a contact as opted-out: sets do_not_contact and actively removes /
     * unsubscribes them from any CRM destination that supports removal.
     *
     * The result carries an `opt_out` report: when the opt-out happened, which
     * destinations removed the contact, which failed (a retry job is queued
     * for exactly those) and which cannot remove anyone (to be done by hand).
     */
    public function optOut(int|string $id): array
    {
        $contact = $this->mustFind($id);
        $optedOutAt = null;

        // The stored column, not the attribute: that one already reads true when
        // only a merged sibling said no, and this record still has to be written.
        // A sibling's opt-out also fills the column, hence the second question.
        $stored = (bool) ($contact->getAttributes()['do_not_contact'] ?? false);

        // Driver first: the flat-file driver has no table to ask.
        if (! $stored || (config('leadhub.storage.driver', 'eloquent') === 'eloquent'
            && ($contact->isMerged() || $contact->mergedContacts()->exists())
            && $this->optedOutAt($contact) === null)) {
            $contact->do_not_contact = true;
            $this->contacts->save($contact);

            $optedOutAt = now();
            $this->timeline->record(
                $contact,
                Event::TYPE_CONTACT_OPTED_OUT,
                __('leadhub::timeline.contact_opted_out', ['date' => $optedOutAt->toDateTimeString()]),
                ['opted_out_at' => $optedOutAt->toIso8601String()],
            );
        }

        $sync = app(CrmSyncService::class);
        $results = $sync->removeContact($contact);
        $unsupported = $sync->reportUnsupportedRemovals($contact, record: $optedOutAt !== null);

        $removed = [];
        $failed = [];
        foreach ($results as $key => $result) {
            if ($result->success) {
                $removed[] = (string) $key;
            } else {
                $failed[(string) $key] = $result->message;
            }
        }

        $retryQueued = false;
        if ($failed !== []) {
            try {
                RemoveContactFromCrmJob::dispatch((string) $contact->uuid, array_keys($failed));
                $retryQueued = true;
            } catch (\Throwable $e) {
                // The opt-out itself stands whatever the queue does with the
                // retry; a failure to queue it must not undo the request.
                Log::warning('[LeadHub] Opt-out removal retry failed inline', ['message' => $e->getMessage()]);
            }
        }

        return array_merge($this->present($this->reload($contact)), [
            'opt_out' => [
                'opted_out_at' => ($optedOutAt ?? $this->optedOutAt($contact))?->toIso8601String(),
                'removed' => $removed,
                'failed' => $failed,
                'unsupported' => $unsupported,
                'retry_queued' => $retryQueued,
            ],
        ]);
    }

    /** When an earlier optOut() call recorded the opt-out, if it did. */
    protected function optedOutAt(Contact $contact): ?Carbon
    {
        // The flat-file driver keeps the timeline outside the events table.
        if (config('leadhub.storage.driver', 'eloquent') !== 'eloquent') {
            return null;
        }

        $event = Event::query()
            ->where('contact_id', $contact->id)
            ->where('type', Event::TYPE_CONTACT_OPTED_OUT)
            ->latest('id')
            ->first();

        $at = data_get($event?->getAttribute('payload'), 'opted_out_at');

        return is_string($at) ? Carbon::parse($at) : null;
    }

    public function addNote(int|string $id, string $body, ?string $userId = null): array
    {
        $contact = $this->mustFind($id);

        $note = $this->notes->create($contact, $body, $userId);
        $this->timeline->recordNoteAdded($contact, $body);
        event(new LeadHubNoteAdded($contact, metadata: ['note_id' => $note->id]));

        return $this->present($this->reload($contact));
    }

    /**
     * @param  array{due_at?:string,due_in_days?:int,note?:string,created_by?:string}  $data
     */
    public function createFollowUp(int|string $id, array $data): array
    {
        $contact = $this->mustFind($id);

        $dueAt = isset($data['due_at'])
            ? Carbon::parse($data['due_at'])
            : now()->addDays((int) ($data['due_in_days'] ?? 1));

        $followup = $this->followupService->set(
            $contact,
            $dueAt,
            $data['note'] ?? null,
            $data['created_by'] ?? null,
        );

        $result = $this->present($this->reload($contact));
        $result['followup_id'] = $followup->id;

        return $result;
    }

    public function completeFollowUp(int|string $id, int|string $followUpId): array
    {
        $contact = $this->mustFind($id);

        $followup = $this->followups->find($followUpId);

        if ($followup && (string) $followup->contact_id === (string) $contact->id) {
            $this->followupService->complete($followup);
        }

        return $this->present($this->reload($contact));
    }

    // -- Pipelines & opportunities -----------------------------------------

    /**
     * Create a pipeline with its stages in one call.
     *
     * @param  array<int,array{name:string,slug?:string,is_terminal?:bool,terminal_outcome?:string}>  $stages
     */
    public function createPipeline(string $name, array $stages = [], ?string $slug = null): array
    {
        $pipeline = Pipeline::query()->create([
            'name' => $name,
            'slug' => $slug ?: Str::slug($name),
        ]);

        foreach (array_values($stages) as $index => $stage) {
            $pipeline->stages()->create([
                'name' => $stage['name'],
                'slug' => $stage['slug'] ?? Str::slug($stage['name']),
                'sort_order' => $stage['sort_order'] ?? $index,
                'is_terminal' => $stage['is_terminal'] ?? false,
                'terminal_outcome' => $stage['terminal_outcome'] ?? null,
            ]);
        }

        return $this->presentPipeline($pipeline->refresh());
    }

    /**
     * Create or update an opportunity for a contact within a pipeline (by slug
     * or id). Deduped by (contact, pipeline, source) when source_* are given.
     */
    public function upsertOpportunity(int|string $contactId, int|string $pipeline, array $attributes = []): array
    {
        $contact = $this->mustFind($contactId);
        $pipelineModel = $this->resolvePipeline($pipeline);

        $opportunity = app(OpportunityService::class)
            ->createOrUpdate($contact, $pipelineModel, $attributes);

        return $this->presentOpportunity($opportunity);
    }

    /** Move an opportunity to a stage (by slug or id) within its pipeline. */
    public function moveStage(int|string $opportunityId, int|string $stage, ?string $note = null): array
    {
        $opportunity = Opportunity::query()->findOrFail($opportunityId);

        $stageModel = is_numeric($stage)
            ? Stage::query()->findOrFail($stage)
            : Stage::query()
                ->where('pipeline_id', $opportunity->pipeline_id)
                ->where('slug', $stage)
                ->firstOrFail();

        app(StageTransitionService::class)
            ->transition($opportunity, $stageModel, $note);

        return $this->presentOpportunity($opportunity->refresh());
    }

    protected function resolvePipeline(int|string $pipeline): Pipeline
    {
        return is_numeric($pipeline)
            ? Pipeline::query()->findOrFail($pipeline)
            : Pipeline::query()->where('slug', $pipeline)->firstOrFail();
    }

    protected function presentPipeline(Pipeline $pipeline): array
    {
        return [
            'id' => $pipeline->id,
            'uuid' => $pipeline->uuid,
            'name' => $pipeline->name,
            'slug' => $pipeline->slug,
            'is_active' => (bool) $pipeline->is_active,
            'stages' => $pipeline->stages->map(fn ($s) => [
                'id' => $s->id,
                'name' => $s->name,
                'slug' => $s->slug,
                'is_terminal' => (bool) $s->is_terminal,
                'terminal_outcome' => $s->terminal_outcome,
            ])->all(),
        ];
    }

    protected function presentOpportunity(Opportunity $opportunity): array
    {
        return [
            'id' => $opportunity->id,
            'uuid' => $opportunity->uuid,
            'contact_id' => $opportunity->contact_id,
            'pipeline_id' => $opportunity->pipeline_id,
            'stage_id' => $opportunity->stage_id,
            'title' => $opportunity->title,
            'value_estimate' => $opportunity->value_estimate,
            'confidence' => $opportunity->confidence,
            'status' => $opportunity->status,
            'outcome' => $opportunity->outcome,
            'owner_id' => $opportunity->owner_id,
        ];
    }

    // -- Tasks --------------------------------------------------------------

    /**
     * Create a task, optionally bound to a contact (by id/uuid).
     *
     * @param  array{title:string,description?:string,priority?:string,due_at?:string,assignee_id?:string,opportunity_id?:int,created_by?:string}  $attributes
     */
    public function createTask(array $attributes, int|string|null $contactId = null): array
    {
        $contact = $contactId !== null ? $this->mustFind($contactId) : null;

        $task = app(TaskService::class)->create($attributes, $contact);

        return $this->presentTask($task);
    }

    public function completeTask(int|string $taskId, ?string $completedBy = null): array
    {
        $task = Task::query()->findOrFail($taskId);
        $completed = app(TaskService::class)->complete($task, $completedBy);

        return $this->presentTask($completed);
    }

    protected function presentTask(Task $task): array
    {
        return [
            'id' => $task->id,
            'uuid' => $task->uuid,
            'contact_id' => $task->contact_id,
            'opportunity_id' => $task->opportunity_id,
            'title' => $task->title,
            'status' => $task->status,
            'priority' => $task->priority,
            'due_at' => optional($task->due_at)->toIso8601String(),
            'assignee_id' => $task->assignee_id,
            'completed_at' => optional($task->completed_at)->toIso8601String(),
        ];
    }

    // -- Companies ----------------------------------------------------------

    /**
     * Create (or dedupe to an existing) company and return it as an array.
     */
    public function createCompany(array $attributes): array
    {
        [$company] = app(CompanyResolver::class)->resolveOrCreate($attributes);

        return $this->presentCompany($company);
    }

    /**
     * Link a company to a contact. $company may be an existing company id or an
     * array of company attributes (which will be resolved/created).
     */
    public function linkCompany(int|string $contactId, int|string|array $company, ?string $label = null, bool $primary = false): array
    {
        $contact = $this->mustFind($contactId);
        $resolver = app(CompanyResolver::class);

        if (is_array($company)) {
            [$companyModel] = $resolver->resolveOrCreate($company);
        } else {
            $companyModel = Company::query()->findOrFail($company);
        }

        $resolver->link($contact, $companyModel, $label, $primary);

        return $this->presentCompany($companyModel);
    }

    protected function presentCompany(Company $company): array
    {
        return [
            'id' => $company->id,
            'uuid' => $company->uuid,
            'name' => $company->name,
            'domain' => $company->domain,
            'website' => $company->website,
            'industry' => $company->industry,
            'employee_range' => $company->employee_range,
            'status' => $company->status,
        ];
    }

    /**
     * Merge a duplicate contact into a surviving one. Both are resolved by
     * id/uuid. Returns the surviving contact.
     */
    public function merge(int|string $loserId, int|string $winnerId): array
    {
        $loser = $this->mustFind($loserId);
        $winner = $this->mustFind($winnerId);

        $merged = app(ContactMergeService::class)->merge($loser, $winner);

        return $this->present($merged);
    }

    // -- Email templates ----------------------------------------------------

    /**
     * Resolve an email template by slug. Email templates are owned by the
     * standalone goldnead/statamic-email-templates addon (the shared
     * `et_templates` collection); this method is a thin seam that delegates to
     * that addon's public resolver facade. A managed entry always wins; the
     * caller-supplied $fallback (the old file-based template) is only used when
     * no entry exists.
     *
     * Consumed by sibling addons (automations, marketing) via the class_exists
     * coupling on {@see LeadHub}. Returns the stable
     * array shape [slug, title, subject, body, plain_text, description, source]
     * or null when neither an entry nor a fallback yields a template — and also
     * null (never fatal) when the email-templates addon isn't installed.
     *
     * @param  (callable(string):(array<string,mixed>|object|null))|null  $fallback
     * @return array<string,mixed>|null
     */
    public function resolveEmailTemplate(string $slug, ?callable $fallback = null): ?array
    {
        $facade = EmailTemplates::class;

        // Guard gracefully: the email-templates addon is an optional, soft
        // dependency. Without it there are no managed templates to resolve.
        if (! class_exists($facade)) {
            return null;
        }

        return $facade::resolve($slug, $fallback)?->toArray();
    }

    // -- Ingestion ----------------------------------------------------------

    /** Ingest a generic source event (purchase, booking, login, webhook, …). */
    public function ingest(SourceEvent|array $event): ?Event
    {
        $event = $event instanceof SourceEvent ? $event : SourceEvent::fromArray($event);

        return $this->ingestion->ingest($event);
    }

    /** Register a host-app SourceProjector so its model auto-projects on ingest. */
    public function registerSourceProjector(SourceProjector $projector): void
    {
        $this->ingestion->registerProjector($projector);
    }

    /** Project + ingest a raw model through its registered projector. */
    public function projectAndIngest(mixed $model): ?Event
    {
        return $this->ingestion->projectAndIngest($model);
    }

    // -- Revenue ------------------------------------------------------------

    /**
     * Record money this person paid.
     *
     * The counterpart to `ingest()`: that says what somebody did, this says
     * what it was worth. Split on purpose — a signal is not always money, and
     * money does not always arrive with a story.
     *
     * **The contact has to exist.** This never creates one, so that a
     * mis-addressed webhook cannot populate the CRM with strangers. Callers
     * that legitimately create on purchase — a checkout does — call `ingest()`
     * first, which resolves or creates, and then this.
     *
     * Idempotent on `$reference`, which the contributor namespaces with its own
     * name (`payments:payment:41`). The same reference twice returns the first
     * entry and changes nothing.
     *
     * Returns the contact's array shape with the new totals, or null when there
     * is no such contact — never throws for that, because this hangs off
     * payment webhooks where an exception costs a redelivery.
     *
     * @param  array<string,mixed>  $meta
     * @return array<string,mixed>|null
     */
    public function recordRevenue(
        string $email,
        string $reference,
        int $amountCent,
        string $currency = 'EUR',
        ?\DateTimeInterface $occurredAt = null,
        ?string $source = null,
        array $meta = [],
    ): ?array {
        $contact = $this->contacts->findByEmailNormalized(
            EmailNormalizer::normalize($email)
        );

        if (! $contact instanceof Contact) {
            return null;
        }

        $entry = app(RevenueService::class)->record(
            $contact,
            $reference,
            $amountCent,
            $currency,
            $occurredAt,
            $source,
            $meta,
        );

        return $entry === null ? null : $this->present($this->reload($contact));
    }

    /**
     * Money that went back on an entry already recorded.
     *
     * Takes the running total refunded for that reference, not one movement —
     * see {@see RevenueService::refund()} for why that is the idempotent shape.
     *
     * @return array<string,mixed>|null
     */
    public function refundRevenue(string $reference, int $refundedCent): ?array
    {
        $entry = app(RevenueService::class)->refund($reference, $refundedCent);

        if (! $entry instanceof RevenueEntry) {
            return null;
        }

        $contact = $this->contacts->find($entry->contact_id);

        return $contact instanceof Contact ? $this->present($this->reload($contact)) : null;
    }

    /**
     * The ledger behind a contact's totals, newest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public function revenueFor(int|string $contactId, int $limit = 50): array
    {
        $contact = $this->contacts->find($contactId);

        if (! $contact instanceof Contact) {
            return [];
        }

        return app(RevenueService::class)->forContact($contact, $limit)
            ->map(fn (RevenueEntry $entry) => [
                'reference' => $entry->reference,
                'source' => $entry->source,
                'amount_cent' => $entry->amount_cent,
                'refunded_cent' => $entry->refunded_cent,
                'net_cent' => $entry->netCent(),
                'currency' => $entry->currency,
                'occurred_at' => $entry->occurred_at?->toIso8601String(),
                'meta' => $entry->meta,
            ])
            ->all();
    }

    // -- What we know about one person --------------------------------------
    //
    // The reads behind the contact screen, public so that the screen, the
    // `leadhub:kontakt` command and any sibling ask the same question the same
    // way. Each takes a Contact, an id or a uuid; an unknown contact is null or
    // an empty list, never an exception.

    /**
     * The merged timeline: LeadHub's own events plus every registered
     * {@see TimelineSource}, newest first, with the headline numbers.
     * Null when there is no such contact.
     *
     * @return array{entries: list<array<string, mixed>>, sources: array<string, bool>, failed: list<string>, stats: array<string, mixed>, total: int}|null
     */
    public function timelineFor(Contact|int|string $contact, ?int $limit = null): ?array
    {
        $model = $this->resolveContact($contact);

        return $model ? app(ContactTimeline::class)->build($model, $limit) : null;
    }

    /**
     * Follow-ups not yet completed, soonest first.
     *
     * @return list<array{id: mixed, uuid: mixed, due_at: string|null, note: string|null, is_overdue: bool}>
     */
    public function followupsFor(Contact|int|string $contact): array
    {
        $model = $this->resolveContact($contact);

        if (! $model) {
            return [];
        }

        return $this->followups->activeFor($model)
            ->map(fn ($followup) => [
                'id' => $followup->id,
                'uuid' => $followup->uuid,
                'due_at' => optional($followup->due_at)->toIso8601String(),
                'note' => $followup->note,
                'is_overdue' => method_exists($followup, 'isOverdue') && $followup->isOverdue(),
            ])
            ->values()
            ->all();
    }

    /**
     * The contact's tasks: open before completed, then by due date, undated
     * last. Empty while `features.tasks` is off or under the flat-file driver,
     * which the CRM-core modules do not support.
     *
     * @return list<array<string, mixed>>
     */
    public function tasksFor(Contact|int|string $contact, bool $openOnly = false): array
    {
        $model = $this->resolveContact($contact);

        if (! $model || ! $this->crmAvailable('tasks', $model)) {
            return [];
        }

        return Task::query()
            ->where('contact_id', $model->id)
            ->when($openOnly, fn ($query) => $query->open())
            ->orderByRaw('completed_at is not null')
            ->orderByRaw('due_at is null, due_at asc')
            ->get()
            ->map(fn (Task $task) => $this->presentTask($task) + [
                'is_overdue' => $task->isOverdue(),
                'is_completed' => $task->isCompleted(),
            ])
            ->values()
            ->all();
    }

    /**
     * The contact's deals with pipeline and stage, most recently active first.
     * Empty while `features.pipelines` is off or under the flat-file driver.
     *
     * @return list<array<string, mixed>>
     */
    public function opportunitiesFor(Contact|int|string $contact, bool $openOnly = false): array
    {
        $model = $this->resolveContact($contact);

        if (! $model || ! $this->crmAvailable('pipelines', $model)) {
            return [];
        }

        return Opportunity::query()
            ->where('contact_id', $model->id)
            ->when($openOnly, fn ($query) => $query->open())
            ->with(['pipeline', 'stage'])
            ->orderByDesc('last_activity_at')
            ->get()
            ->map(fn (Opportunity $opportunity) => array_merge($this->presentOpportunity($opportunity), [
                'value_estimate' => $opportunity->value_estimate !== null ? (float) $opportunity->value_estimate : null,
                'stage_name' => $opportunity->stage?->name,
                'stage_slug' => $opportunity->stage?->slug,
                'pipeline_name' => $opportunity->pipeline?->name,
                'closed_at' => $opportunity->closed_at?->toIso8601String(),
                'last_activity_at' => $opportunity->last_activity_at?->toIso8601String(),
            ]))
            ->values()
            ->all();
    }

    protected function resolveContact(Contact|int|string $contact): ?Contact
    {
        if ($contact instanceof Contact) {
            return $contact;
        }

        $model = $this->contacts->find($contact);

        return $model instanceof Contact ? $model : null;
    }

    /** A CRM-core module is on, and the contact lives where its tables can see it. */
    protected function crmAvailable(string $feature, Contact $contact): bool
    {
        return (bool) config('leadhub.features.'.$feature, false)
            && config('leadhub.storage.driver', 'eloquent') === 'eloquent'
            && $contact->exists;
    }

    // -- Contact screen -----------------------------------------------------

    /**
     * Contribute a panel to the contact screen.
     *
     * The way a sibling addon puts what it knows about a person on the page
     * where somebody looks for it, without this addon learning that the sibling
     * exists. See {@see ContactPanels} for the shape and the reasoning; the
     * resolver receives the contact and returns a panel or null.
     */
    public function registerContactPanel(string $key, \Closure $resolver): void
    {
        app(ContactPanels::class)->register($key, $resolver);
    }

    /**
     * Add a feed to the merged timeline on the contact screen.
     *
     * The four sibling readers (payments, entitlements, booking, consent) are
     * built in; this is for a host or another addon with events about a person
     * that live somewhere else. See {@see TimelineSource} for the contract and
     * {@see ContactTimeline} for how entries are merged.
     */
    public function registerTimelineSource(TimelineSource $source): void
    {
        app(ContactTimeline::class)->register($source);
    }

    // -- Internals ----------------------------------------------------------

    protected function applyStatus(Contact $contact, string $status): void
    {
        $from = (string) $contact->status;

        if ($from === $status) {
            return;
        }

        $contact->status = $status;
        $this->contacts->save($contact);

        $this->timeline->recordStatusChanged($contact, $from, $status);
        event(new LeadHubStatusChanged($contact, null, ['from' => $from, 'to' => $status]));
    }

    protected function mustFind(int|string $id): Contact
    {
        $contact = $this->contacts->find($id);

        if (! $contact instanceof Contact) {
            throw new \RuntimeException("LeadHub contact [{$id}] not found.");
        }

        return $contact;
    }

    /**
     * Re-fetch a contact through the repository so presenter output reflects
     * the latest persisted state. Works across both storage drivers (the
     * Eloquent model's refresh() would not, under the flat-file driver).
     */
    protected function reload(Contact $contact): Contact
    {
        return $this->contacts->find($contact->id) ?? $contact;
    }

    /**
     * Normalize a Contact to the stable public array shape. Tags are pulled
     * through the TagRepository so this is driver-agnostic.
     */
    public function present(Contact $contact): array
    {
        $tagNames = $this->tags->forContact($contact)
            ->map(fn ($tag) => is_array($tag) ? ($tag['name'] ?? null) : $tag->name)
            ->filter()
            ->values()
            ->all();

        return [
            'id' => $contact->id,
            'uuid' => $contact->uuid,
            'email' => $contact->email,
            'first_name' => $contact->first_name,
            'last_name' => $contact->last_name,
            'full_name' => $contact->displayName(),
            'phone' => $contact->phone,
            'company' => $contact->company,
            'status' => $contact->status,
            'source' => $contact->source,
            'tags' => $tagNames,
            'owner_id' => $contact->assigned_to,
            'created_at' => optional($contact->created_at)->toIso8601String(),
            'last_activity_at' => optional($contact->last_activity_at)->toIso8601String(),
            // Always present, zero when nobody contributed any — a caller that
            // has to check whether the key exists ends up guessing that a
            // missing total means nothing was paid, which is the one reading
            // that must never be a guess.
            'revenue_cent' => (int) $contact->revenue_cent,
            'revenue_refunded_cent' => (int) $contact->revenue_refunded_cent,
            'net_revenue_cent' => $contact->netRevenueCent(),
            'revenue_currency' => $contact->revenue_currency,
            'purchase_count' => (int) $contact->purchase_count,
            'first_purchase_at' => optional($contact->first_purchase_at)->toIso8601String(),
            'last_purchase_at' => optional($contact->last_purchase_at)->toIso8601String(),
        ];
    }
}
