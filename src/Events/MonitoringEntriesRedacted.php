<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Events;

/**
 * O `monitoring:redact` rodou. A ocultação é irreversível e o comando roda no
 * terminal, sem usuário: o evento leva o que se sabe da execução.
 */
class MonitoringEntriesRedacted
{
    /**
     * @param int      $scanned registros examinados
     * @param int      $changed registros alterados (ou que seriam, no dry-run)
     * @param int|null $days    janela em dias; null = tabela inteira
     */
    public function __construct(
        public readonly int $scanned,
        public readonly int $changed,
        public readonly ?int $days,
        public readonly bool $dryRun,
    ) {}
}
