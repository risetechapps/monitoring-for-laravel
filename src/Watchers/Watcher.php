<?php

namespace RiseTechApps\Monitoring\Watchers;

abstract class Watcher
{
    public function __construct(public array $options = [])
    {
    }

    /**
     * Assinatura sem tipos de propósito: tipar aqui quebraria (fatal) os
     * watchers customizados das aplicações que estendem esta classe.
     *
     * @param \Illuminate\Contracts\Foundation\Application $app
     * @return void
     */
    abstract public function register($app);
}
