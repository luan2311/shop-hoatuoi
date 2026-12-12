<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

require __DIR__.'/nosql.php';

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
