<?php

/*
 * Console routes.
 *
 * Only Laravel's demo "inspire" command is registered; the prototype has no
 * custom scheduled jobs or Artisan commands.
 */

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
