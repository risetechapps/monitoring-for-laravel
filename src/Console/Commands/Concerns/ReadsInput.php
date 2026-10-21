<?php

namespace RiseTechApps\Monitoring\Console\Commands\Concerns;

/**
 * option()/argument() devolvem mixed (string, array, bool ou null). Opção que
 * não veio como texto — ex.: `--format` repetido vira array — conta como vazia,
 * em vez de virar "Array" num cast.
 */
trait ReadsInput
{
    protected function stringOption(string $name, string $default = ''): string
    {
        $value = $this->option($name);

        return is_string($value) || is_numeric($value) ? (string) $value : $default;
    }

    protected function stringArgument(string $name, string $default = ''): string
    {
        $value = $this->argument($name);

        return is_string($value) ? $value : $default;
    }
}
