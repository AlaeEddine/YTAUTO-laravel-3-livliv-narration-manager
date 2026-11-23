<?php

use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Command classes in app/Console/Commands are registered
| automatically by the framework.
|
*/

Artisan::command('narration:hello', function () {
    $this->comment('Livliv Narration Manager - see README.md for the full workflow.');
})->purpose('Sanity check that console routing works');
