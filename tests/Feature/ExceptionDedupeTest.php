<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Support\Facades\Log;
use RiseTechApps\Monitoring\Entry\EntryType;
use RiseTechApps\Monitoring\Entry\IncomingEntry;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Repository\Contracts\MonitoringRepositoryInterface;
use RiseTechApps\Monitoring\Tests\TestCase;

/**
 * Exceção repetida: trace gravado uma vez, as demais apontam para a primeira
 * (occurrence_of) e a API devolve o trace completo.
 */
class ExceptionDedupeTest extends TestCase
{
    private function sameFailure(string $message): \RuntimeException
    {
        return new \RuntimeException($message);
    }

    private function report(\Throwable $e): void
    {
        Log::error($e->getMessage(), ['exception' => $e]);
    }

    /** @return array<int, \stdClass> */
    private function exceptions(): array
    {
        Monitoring::flushAll();

        $rows = $this->storedEntries(EntryType::EXCEPTION);
        usort($rows, fn ($a, $b) => strcmp($a->uuid, $b->uuid));

        return $rows;
    }

    public function test_repeated_exception_stores_the_trace_once(): void
    {
        foreach (['Pedido 1 não encontrado', 'Pedido 2 não encontrado'] as $message) {
            $this->report($this->sameFailure($message));
        }

        [$first, $second] = $this->exceptions();

        $this->assertNotEmpty($first->content['trace']);
        $this->assertSame($first->content['fingerprint'], $second->content['fingerprint']);
        $this->assertArrayNotHasKey('trace', $second->content);
        $this->assertArrayNotHasKey('line_preview', $second->content);
        $this->assertSame($first->uuid, $second->content['occurrence_of']);
        // A mensagem é de cada ocorrência.
        $this->assertSame('Pedido 2 não encontrado', $second->content['message']);
    }

    public function test_the_same_exception_through_loggly_and_the_watcher_is_stored_once(): void
    {
        $e = $this->sameFailure('Falha no pagamento');

        logglyError()->exception($e)->log('Falha no pagamento');
        $this->report($e);

        Monitoring::flushAll();
        $log = $this->storedEntries(EntryType::LOG)[0];
        $exception = $this->storedEntries(EntryType::EXCEPTION)[0];

        $this->assertNotEmpty($log->content['exception']['trace']);
        $this->assertArrayNotHasKey('trace', $exception->content);
        $this->assertSame($log->uuid, $exception->content['occurrence_of']);
    }

    public function test_api_returns_the_trace_of_the_first_occurrence(): void
    {
        foreach (['um', 'dois'] as $message) {
            $this->report($this->sameFailure($message));
        }

        [$first, $second] = $this->exceptions();
        $repository = app(MonitoringRepositoryInterface::class);

        $single = $repository->getEventById($second->uuid)->all();
        $this->assertSame($first->content['trace'], $single['content']['trace']);

        $page = $repository->paginateEvents(['type' => 'exception']);
        foreach ($page['data'] as $event) {
            $this->assertSame($first->content['trace'], $event['content']['trace']);
        }
    }

    public function test_the_window_survives_the_end_of_the_request(): void
    {
        foreach (['um', 'dois'] as $message) {
            $this->report($this->sameFailure($message));
            Monitoring::flushAll();

            // Fim do request: memória do processo zerada, a marca fica no cache.
            IncomingEntry::resetDeviceCache();
        }

        [$first, $second] = $this->exceptions();
        $this->assertSame($first->uuid, $second->content['occurrence_of']);
    }

    public function test_different_places_are_different_fingerprints(): void
    {
        $this->report(new \RuntimeException('aqui'));
        $this->report(new \RuntimeException('ali'));

        [$first, $second] = $this->exceptions();

        $this->assertNotSame($first->content['fingerprint'], $second->content['fingerprint']);
        $this->assertNotEmpty($second->content['trace']);
    }

    public function test_dedupe_can_be_disabled(): void
    {
        config(['monitoring.exceptions.dedupe_window_minutes' => 0]);

        foreach (['um', 'dois'] as $message) {
            $this->report($this->sameFailure($message));
        }

        foreach ($this->exceptions() as $row) {
            $this->assertNotEmpty($row->content['trace']);
            $this->assertArrayHasKey('fingerprint', $row->content);
        }
    }
}
