<?php

namespace Goldnead\Leadhub\Integrations\WebhookManager;

use Goldnead\Leadhub\Events\LeadHubContactArchived;
use Goldnead\Leadhub\Events\LeadHubContactCreated;
use Goldnead\Leadhub\Events\LeadHubContactDeleted;
use Goldnead\Leadhub\Events\LeadHubContactEnteredSegment;
use Goldnead\Leadhub\Events\LeadHubContactLeftSegment;
use Goldnead\Leadhub\Events\LeadHubContactScoreChanged;
use Goldnead\Leadhub\Events\LeadHubContactsMerged;
use Goldnead\Leadhub\Events\LeadHubContactUpdated;
use Goldnead\Leadhub\Events\LeadHubFollowupCompleted;
use Goldnead\Leadhub\Events\LeadHubFollowupDue;
use Goldnead\Leadhub\Events\LeadHubFollowupSet;
use Goldnead\Leadhub\Events\LeadHubNoteAdded;
use Goldnead\Leadhub\Events\LeadHubSourceIngested;
use Goldnead\Leadhub\Events\LeadHubStatusChanged;
use Goldnead\Leadhub\Events\LeadHubSubmissionAttached;
use Goldnead\Leadhub\Events\LeadHubTagAdded;
use Goldnead\Leadhub\Events\LeadHubTagRemoved;
use Goldnead\Leadhub\Events\LeadHubTaskAssigned;
use Goldnead\Leadhub\Support\BulkWrite;
use Goldnead\WebhookManager\Events\TriggerDetected;
use Goldnead\WebhookManager\Facades\WebhookManager;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Log;

/**
 * Optional integration with goldnead/statamic-webhook-manager.
 *
 * When that addon is installed, this bridge registers every LeadHub lifecycle
 * event as a webhook-manager trigger and re-emits it as the addon's internal
 * {@see TriggerDetected} event, so the events
 * become selectable triggers in the Webhook Manager CP and can fire outbound
 * webhooks — without LeadHub ever depending on the addon.
 *
 * If the webhook manager is not installed (or the feature is disabled), boot()
 * is a no-op. Nothing here references the addon's classes until after the
 * class_exists() guard passes, so the bridge is safe to wire unconditionally.
 */
class WebhookManagerBridge
{
    /**
     * LeadHub event class => [trigger handle, lang key of the CP label].
     *
     * @var array<class-string, array{0: string, 1: string}>
     */
    public const TRIGGERS = [
        LeadHubContactCreated::class => ['leadhub.contact.created', 'leadhub::webhooks.contact_created'],
        LeadHubContactUpdated::class => ['leadhub.contact.updated', 'leadhub::webhooks.contact_updated'],
        LeadHubStatusChanged::class => ['leadhub.status.changed', 'leadhub::webhooks.status_changed'],
        LeadHubSubmissionAttached::class => ['leadhub.submission.attached', 'leadhub::webhooks.submission_attached'],
        LeadHubFollowupSet::class => ['leadhub.followup.set', 'leadhub::webhooks.followup_set'],
        LeadHubFollowupCompleted::class => ['leadhub.followup.completed', 'leadhub::webhooks.followup_completed'],
        LeadHubTagAdded::class => ['leadhub.tag.added', 'leadhub::webhooks.tag_added'],
        LeadHubTagRemoved::class => ['leadhub.tag.removed', 'leadhub::webhooks.tag_removed'],
        LeadHubNoteAdded::class => ['leadhub.note.added', 'leadhub::webhooks.note_added'],
        LeadHubContactArchived::class => ['leadhub.contact.archived', 'leadhub::webhooks.contact_archived'],
        LeadHubContactDeleted::class => ['leadhub.contact.deleted', 'leadhub::webhooks.contact_deleted'],
        LeadHubSourceIngested::class => ['leadhub.source.ingested', 'leadhub::webhooks.source_ingested'],
        LeadHubContactsMerged::class => ['leadhub.contacts.merged', 'leadhub::webhooks.contacts_merged'],
        LeadHubFollowupDue::class => ['leadhub.followup.due', 'leadhub::webhooks.followup_due'],
        // A new event type is a public surface. Registering it here is what
        // makes "score crossed a threshold" usable from outside the addon
        // instead of a line in a timeline nobody polls.
        LeadHubContactScoreChanged::class => ['leadhub.score.changed', 'leadhub::webhooks.score_changed'],
        // Same reasoning for reassignment: "this task is now yours" is the
        // moment an outside system (a chat notification, a rota, a dashboard)
        // wants to hear about, and a timeline entry alone cannot tell it.
        LeadHubTaskAssigned::class => ['leadhub.task.assigned', 'leadhub::webhooks.task_assigned'],
        LeadHubContactEnteredSegment::class => ['leadhub.segment.entered', 'leadhub::webhooks.segment_entered'],
        LeadHubContactLeftSegment::class => ['leadhub.segment.left', 'leadhub::webhooks.segment_left'],
    ];

    /**
     * Whether boot() has already run its registrations. Guards against
     * double-registering triggers/listeners when the bridge is booted more
     * than once (the ServiceProvider binds the bridge as a singleton so this
     * guard holds across container resolutions).
     */
    protected bool $booted = false;

    /**
     * Whether the webhook-manager addon is installed and the integration is on.
     */
    public static function available(): bool
    {
        return (bool) config('leadhub.features.webhook_manager', true)
            && class_exists(WebhookManager::class);
    }

    /**
     * Register LeadHub triggers and wire each LeadHub event to the webhook
     * manager. No-op when the addon is absent or the feature is disabled.
     */
    public function boot(Dispatcher $events): void
    {
        if ($this->booted || ! static::available()) {
            return;
        }

        // The 'webhook-manager' container binding only appears once that
        // addon's own provider has booted (sibling boot order is not
        // guaranteed). Bail WITHOUT marking booted so a later boot attempt
        // can still succeed instead of silently registering nothing.
        if (! app()->bound('webhook-manager')) {
            return;
        }

        $this->booted = true;

        foreach (static::TRIGGERS as $eventClass => [$handle, $label]) {
            // Fail-safe: resolving the webhook-manager facade touches a binding
            // that the addon sets up in its own boot. Addon boot order between
            // two sibling addons is not guaranteed, so registration must never
            // be allowed to break LeadHub's own boot.
            try {
                WebhookManager::registerTrigger(
                    new LeadhubTrigger($handle, $label)
                );
            } catch (\Throwable $e) {
                Log::warning('LeadHub → Webhook Manager bridge could not register trigger ['.$handle.']: '.$e->getMessage());

                continue;
            }

            $events->listen($eventClass, function ($event) use ($handle): void {
                $this->dispatch($handle, $event);
            });
        }
    }

    /**
     * Normalize a LeadHub event into a TriggerEvent and hand it to the webhook
     * manager. Fail-safe: a webhook-manager error must never break the LeadHub
     * pipeline (mirrors the addon's fail-safe submission listener).
     */
    protected function dispatch(string $handle, object $event): void
    {
        // A contact import fires these per row; a webhook per imported contact
        // is not what the person who set the webhook up meant. See BulkWrite.
        if (BulkWrite::active()) {
            return;
        }

        try {
            $trigger = WebhookManager::triggers()->get($handle);

            if (! $trigger) {
                return;
            }

            event(new TriggerDetected(
                $trigger->build($event)
            ));
        } catch (\Throwable $e) {
            Log::warning('LeadHub → Webhook Manager bridge failed for ['.$handle.']: '.$e->getMessage());
        }
    }
}
