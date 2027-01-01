<?php

use Goldnead\Leadhub\Integrations\WebhookManager\WebhookManagerBridge;

it('keeps every trigger handle as it is, receivers depend on them', function (): void {
    expect(array_column(array_values(WebhookManagerBridge::TRIGGERS), 0))->toBe([
        'leadhub.contact.created',
        'leadhub.contact.updated',
        'leadhub.status.changed',
        'leadhub.submission.attached',
        'leadhub.followup.set',
        'leadhub.followup.completed',
        'leadhub.tag.added',
        'leadhub.tag.removed',
        'leadhub.note.added',
        'leadhub.contact.archived',
        'leadhub.contact.deleted',
        'leadhub.source.ingested',
        'leadhub.contacts.merged',
        'leadhub.followup.due',
        'leadhub.score.changed',
        'leadhub.task.assigned',
        'leadhub.segment.entered',
        'leadhub.segment.left',
    ]);
});

it('labels every trigger as "LeadHub: moment" in both languages', function (string $locale): void {
    app()->setLocale($locale);

    foreach (WebhookManagerBridge::TRIGGERS as [$handle, $key]) {
        expect(app('translator')->hasForLocale($key, $locale))->toBeTrue()
            ->and(__($key))->toStartWith('LeadHub: ');
    }
})->with(['de', 'en']);
