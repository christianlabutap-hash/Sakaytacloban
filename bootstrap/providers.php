<?php

/*
 * Application service providers.
 *
 * Only AppServiceProvider is registered; the prototype has no extra packages
 * or providers to bootstrap.
 */

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
];
