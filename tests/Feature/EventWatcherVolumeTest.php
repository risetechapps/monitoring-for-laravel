<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Support\Facades\Event;
use RiseTechApps\Monitoring\Entry\EntryType;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Tests\TestCase;
use RiseTechApps\Monitoring\Watchers\EventWatcher;

/**
 * O EventWatcher escuta '*': sem freio, todo evento disparado vira uma linha.
 * Só grava evento com listener da aplicação, até um teto por batch.
 */
class EventWatcherVolumeTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('monitoring.watchers.' . EventWatcher::class, [
            'enabled' => true,
            'options' => ['max_per_batch' => 3, 'max_payload_kb' => 1],
        ]);
    }

    /** @return array<int, string> nomes dos eventos gravados */
    private function names(): array
    {
        Monitoring::flushAll();

        return array_column(array_column($this->storedEntries(EntryType::EVENT), 'content'), 'name');
    }

    public function test_events_without_application_listeners_are_not_recorded(): void
    {
        // Só o '*' do próprio watcher escuta este.
        event(new VolumeEvent('sem listener'));
        event('app.evento-string-sem-listener');

        $this->assertSame([], $this->names());
    }

    public function test_events_with_application_listeners_are_recorded(): void
    {
        Event::listen(VolumeEvent::class, fn () => null);

        event(new VolumeEvent('com listener'));

        Monitoring::flushAll();
        $entries = $this->storedEntries(EntryType::EVENT);

        $this->assertCount(1, $entries);
        $this->assertSame(VolumeEvent::class, $entries[0]->content['name']);
        // A lista de listeners não mostra o '*' do monitoring.
        $this->assertCount(1, $entries[0]->content['listeners']);
        $this->assertStringStartsWith('Closure at', $entries[0]->content['listeners'][0]['name']);
    }

    public function test_batch_limit_records_a_single_warning_and_drops_the_rest(): void
    {
        Event::listen(VolumeEvent::class, fn () => null);

        foreach (range(1, 10) as $i) {
            event(new VolumeEvent("item {$i}"));
        }

        $names = $this->names();

        $this->assertCount(4, $names);
        $this->assertSame(3, count(array_keys($names, VolumeEvent::class, true)));
        $this->assertContains(EventWatcher::LIMIT_REACHED, $names);
    }

    public function test_large_payload_is_replaced_by_its_size(): void
    {
        Event::listen(VolumeEvent::class, fn () => null);

        event(new VolumeEvent(str_repeat('x', 4096)));
        Monitoring::flushAll();

        $payload = $this->storedEntries(EntryType::EVENT)[0]->content['payload'];

        $this->assertArrayHasKey('_purged', $payload);
        $this->assertStringContainsString('KB', $payload['_purged']);
    }
}

class VolumeEvent
{
    public function __construct(public string $value)
    {
    }
}
