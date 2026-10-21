<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Auth\GenericUser;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Repository\Contracts\MonitoringRepositoryInterface;
use RiseTechApps\Monitoring\Tests\TestCase;

/**
 * user e device só na primeira entrada do batch (e quando o contexto muda);
 * a API devolve as demais preenchidas pelo batch_id.
 */
class BatchContextTest extends TestCase
{
    /** @return array<int, \stdClass> na ordem de gravação */
    private function rows(): array
    {
        $rows = $this->storedEntries('log');
        usort($rows, fn ($a, $b) => strcmp($a->uuid, $b->uuid));

        return $rows;
    }

    public function test_only_the_first_entry_of_the_batch_stores_user_and_device(): void
    {
        logglyInfo()->log('um');
        logglyInfo()->log('dois');
        logglyInfo()->log('três');
        Monitoring::flushAll();

        $rows = $this->rows();

        $this->assertCount(3, $rows);
        $this->assertNotNull($rows[0]->device);
        $this->assertNull($rows[1]->device);
        $this->assertNull($rows[2]->device);
        $this->assertNull($rows[1]->user);
    }

    public function test_a_context_change_inside_the_batch_is_stored_again(): void
    {
        logglyInfo()->log('antes do login');
        logglyInfo()->log('ainda anônimo');

        $this->actingAs(new GenericUser(['id' => 7, 'name' => 'Maria', 'email' => 'maria@example.com']));

        logglyInfo()->log('logado');
        logglyInfo()->log('logado de novo');
        Monitoring::flushAll();

        $rows = $this->rows();

        $this->assertNotNull($rows[0]->device);
        $this->assertNull($rows[1]->device);
        $this->assertSame(7, json_decode((string) $rows[2]->user, true)['id']);
        $this->assertNull($rows[3]->user);
        $this->assertNull($rows[3]->device);
    }

    public function test_the_api_fills_entries_from_the_carrier_before_them(): void
    {
        logglyInfo()->log('antes do login');
        logglyInfo()->log('ainda anônimo');

        $this->actingAs(new GenericUser(['id' => 7, 'name' => 'Maria', 'email' => 'maria@example.com']));

        logglyInfo()->log('logado de novo');
        logglyInfo()->log('logado');
        Monitoring::flushAll();

        $page = app(MonitoringRepositoryInterface::class)->paginateEvents(['type' => 'log']);
        $byMessage = collect($page['data'])->keyBy(fn ($event) => $event['content']['message']);

        $this->assertNull($byMessage['ainda anônimo']['user']);
        $this->assertNotNull($byMessage['ainda anônimo']['device']);
        // hostname vai com o device (uma vez por batch); a API o devolve no content.
        $this->assertSame(gethostname(), $byMessage['ainda anônimo']['content']['hostname']);
        $this->assertArrayNotHasKey('hostname', $this->rows()[1]->content);
        $this->assertSame(7, $byMessage['logado']['user']['id']);
        $this->assertNotNull($byMessage['logado']['device']);

        $single = app(MonitoringRepositoryInterface::class)->getEventById($byMessage['logado']['id'])->all();

        $this->assertSame(7, $single['user']['id']);
    }

    public function test_dedupe_can_be_disabled(): void
    {
        config(['monitoring.dedupe_batch_context' => false]);

        logglyInfo()->log('um');
        logglyInfo()->log('dois');
        Monitoring::flushAll();

        foreach ($this->rows() as $row) {
            $this->assertNotNull($row->device);
        }
    }
}
