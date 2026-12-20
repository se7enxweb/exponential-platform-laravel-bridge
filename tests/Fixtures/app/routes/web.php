<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/hello', fn () => response('Hello from Laravel ' . app()->version(), 200, ['X-Laravel' => '1']));
Route::get('/cookies', fn (Request $r) => ['cookies' => array_keys($r->cookies->all()), 'app_env' => env('APP_ENV'), 'path' => $r->path()]);
Route::get('/fail', function () {
    throw new RuntimeException('Laravel failure');
});
