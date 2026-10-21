<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Http\Request;
use RiseTechApps\Monitoring\Entry\EntryType;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Tests\TestCase;

/** monitoring.max_field_kb: nenhum campo do content passa do teto. */
class FieldCapTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('monitoring.max_field_kb', 1);
    }

    private function log(): \stdClass
    {
        Monitoring::flushAll();

        return $this->storedEntries(EntryType::LOG)[0];
    }

    public function test_large_context_is_replaced_by_its_size(): void
    {
        logglyInfo()->withContext(['itens' => array_fill(0, 200, 'produto-com-nome-longo')])->log('importação');

        $this->assertStringStartsWith('Too large', $this->log()->content['context']['_purged']);
    }

    public function test_large_input_is_cut_but_method_and_uri_stay(): void
    {
        $request = Request::create('/api/v1/importar', 'POST', ['arquivo' => str_repeat('A', 5000)]);

        logglyInfo()->withRequest($request)->log('importação');

        $request = $this->log()->content['request'];

        $this->assertSame('POST', $request['method']);
        $this->assertSame('/api/v1/importar', $request['uri']);
        $this->assertLessThan(1024, strlen((string) json_encode($request['input'])));
    }

    public function test_long_message_is_truncated(): void
    {
        logglyInfo()->log(str_repeat('x', 3000));

        $message = $this->log()->content['message'];

        $this->assertStringContainsString('[truncated', $message);
        $this->assertLessThan(1100, strlen($message));
    }

    public function test_exception_trace_is_never_cut(): void
    {
        logglyError()->exception(new \RuntimeException('falha'))->log('falha');

        $this->assertNotEmpty($this->log()->content['exception']['trace']);
    }
}
