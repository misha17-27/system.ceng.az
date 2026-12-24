<?php

use App\Http\Controllers\McpController;
use Illuminate\Support\Facades\Route;

// For programs and not for people: no session and no cookies, a key comes with every question.
Route::post('mcp', [McpController::class, 'answer'])->name('mcp');
Route::match(['GET', 'PUT', 'PATCH', 'DELETE'], 'mcp', [McpController::class, 'refuse']);
