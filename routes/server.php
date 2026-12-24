<?php

use Helper\HelperController;
use Helper\Speak;
use Illuminate\Support\Facades\Route;

// /api/client/servers/{server}/extensions/helper. The panel lets every person of a server through: each action checks its own rights.
Route::middleware(Speak::class)->group(function (): void {
    Route::get('/', [HelperController::class, 'index']);
    Route::post('/ask', [HelperController::class, 'ask'])->middleware('throttle:20,1,helpx-ask');
    Route::get('/talks/{talk}', [HelperController::class, 'show'])->whereNumber('talk');
    Route::delete('/talks', [HelperController::class, 'clear']);
    Route::delete('/talks/{talk}', [HelperController::class, 'delete'])->whereNumber('talk');
    Route::post('/messages/{message}/stop', [HelperController::class, 'stop'])->whereNumber('message');
    Route::post('/proposals/{proposal}/run', [HelperController::class, 'run'])->whereNumber('proposal')->middleware('throttle:30,1,helpx-press');
    Route::post('/proposals/{proposal}/undo', [HelperController::class, 'undo'])->whereNumber('proposal')->middleware('throttle:30,1,helpx-press');
});
