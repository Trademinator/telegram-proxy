<?php

declare(strict_types=1);

use App\Http\Controllers\InstanceControl;
use Illuminate\Support\Facades\Route;

Route::post('v1/control', InstanceControl::class);
