<?php

use Helper\HelperController;
use Helper\Speak;
use Illuminate\Support\Facades\Route;

// /api/client/servers/{server}/extensions/helper. The panel lets every person of a server through: each action checks its own rights.
Route::middleware(Speak::class)->group(function (): void {
    Route::get('/', [HelperController::class, 'index']);
    Route::post('/ask', [HelperController::class, 'ask'])->middleware('throttle:20,1,helpx-ask');
    Route::get('/finding', [HelperController::class, 'finding'])->middleware('throttle:30,1,helpx-look');
    Route::post('/preview', [HelperController::class, 'preview'])->middleware('throttle:20,1,helpx-look');
    Route::get('/messages/{message}/sent', [HelperController::class, 'sent'])->where('message', '[0-9]{1,18}');
    Route::get('/talks/{talk}', [HelperController::class, 'show'])->where('talk', '[0-9]{1,18}');
    Route::delete('/talks', [HelperController::class, 'clear']);
    Route::delete('/talks/{talk}', [HelperController::class, 'delete'])->where('talk', '[0-9]{1,18}');
    Route::post('/messages/{message}/stop', [HelperController::class, 'stop'])->where('message', '[0-9]{1,18}');
    Route::post('/proposals/{proposal}/run', [HelperController::class, 'run'])->where('proposal', '[0-9]{1,18}')->middleware('throttle:30,1,helpx-press');
    Route::post('/proposals/{proposal}/undo', [HelperController::class, 'undo'])->where('proposal', '[0-9]{1,18}')->middleware('throttle:30,1,helpx-press');
});
