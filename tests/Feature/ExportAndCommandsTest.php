<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Services\ExportService;
use RiseTechApps\Monitoring\Tests\TestCase;

/** ExportService, POST /export e os comandos export, report, diagnose e test-watchers. */
class ExportAndCommandsTest extends TestCase
{
    public function test_export_service_streams_csv_and_json(): void
    {
        $this->row('request', ['uri' => '/pedidos'], ['user_id' => 'u-1']);
        $this->row('exception', ['class' => 'RuntimeException'], ['user_id' => 'u-2']);

        $service = app(ExportService::class);

        $csv = $this->stream(fn ($h) => $service->streamTo('csv', [], $h));
        $lines = array_values(array_filter(explode("\n", trim($csv))));
        $this->assertCount(3, $lines); // cabeçalho + 2
        $this->assertStringContainsString('/pedidos', $csv);

        $json = json_decode($this->stream(fn ($h) => $service->streamTo('json', ['type' => 'exception'], $h)), true);
        $this->assertSame(1, $json['total']);
        $this->assertSame(['type' => 'exception'], $json['filters']);
        // O export usa o rótulo legível do tipo
        $this->assertSame('Exceção', $json['data'][0]['type']);

        $this->assertTrue($service->hasResults(['type' => 'request']));
        $this->assertFalse($service->hasResults(['type' => 'mail']));
        $this->assertStringEndsWith('.csv', $service->filenameFor('csv'));
    }

    public function test_export_endpoint_streams_a_download_or_404_when_empty(): void
    {
        // Sem `authorize` as rotas exigem viewMonitoring, que nega por padrão.
        Gate::define('viewMonitoring', fn ($user) => true);
        Monitoring::routes();
        $this->actingAs(new GenericUser(['id' => 7]), 'sanctum');

        $this->postJson('/monitoring/export', ['type' => 'request'])->assertNotFound();

        $this->row('request', ['uri' => '/pedidos']);

        $response = $this->postJson('/monitoring/export', ['type' => 'request', 'format' => 'json']);
        $response->assertOk()->assertDownload();
        $this->assertStringContainsString('/pedidos', $response->streamedContent());
    }

    public function test_export_command_writes_the_file_to_the_disk(): void
    {
        Storage::fake('local');
        $this->row('request', ['uri' => '/pedidos']);

        $this->artisan('monitoring:export', ['--format' => 'json', '--output' => 'local'])
            ->expectsOutputToContain('Exportação concluída')
            ->assertSuccessful();

        $files = Storage::disk('local')->files('monitoring/exports');
        $this->assertCount(1, $files);
        $this->assertStringContainsString('/pedidos', Storage::disk('local')->get($files[0]));
    }

    public function test_export_command_rejects_invalid_input(): void
    {
        $this->artisan('monitoring:export', ['--format' => 'xml'])->assertFailed();
        $this->artisan('monitoring:export', ['--from' => '31/01/2025'])->assertFailed();
    }

    public function test_report_command_generates_and_sends_by_email(): void
    {
        Mail::fake();
        config(['monitoring.reports.email' => ['enabled' => true, 'to' => ['ops@test.local'], 'from' => 'monitoring@test.local']]);

        $this->row('request', ['duration' => 120]);

        $this->artisan('monitoring:report', ['period' => 'daily', '--preview' => true])->assertSuccessful();
        $this->artisan('monitoring:report', ['period' => 'weekly', '--send' => true, '--channels' => 'email'])->assertSuccessful();
    }

    public function test_diagnose_command_writes_and_reads_back_a_test_log(): void
    {
        // O diagnose reprova se houver erro interno registrado; o storage do
        // Testbench é compartilhado entre testes (AlertDeliveryTest grava lá).
        @unlink(storage_path('logs/monitoring-internal.log'));

        $this->artisan('monitoring:diagnose', ['--write' => true])
            ->expectsOutputToContain('Log gravado com sucesso')
            ->assertSuccessful();
    }

    public function test_test_watchers_command_runs_and_cleans_up(): void
    {
        Mail::fake();

        $this->artisan('monitoring:test-watchers', ['--wait' => 0])->run();

        // --no-cleanup ausente: nada do teste fica na tabela
        $leftovers = DB::table('monitoring')
            ->where('content', 'like', '%monitoring:test-watchers%')
            ->count();

        $this->assertSame(0, $leftovers);
    }

    private function row(string $type, array $content, array $tags = []): void
    {
        DB::table('monitoring')->insert([
            'id' => (string) Str::orderedUuid(),
            'uuid' => (string) Str::uuid(),
            'batch_id' => (string) Str::uuid(),
            'type' => $type,
            'content' => json_encode($content),
            'tags' => json_encode((object) $tags),
            'created_at' => now()->toDateTimeString(),
        ]);
    }

    private function stream(callable $write): string
    {
        $handle = fopen('php://temp', 'r+b');
        $write($handle);
        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content;
    }
}
