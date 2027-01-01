<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:api')->get('/user', function (Request $request) {
    return $request->user();
});

// Authenticated private Aidos intake; independent of the WAHA bridge.
Route::post('/integrations/aidos/intake', [\App\Http\Controllers\AidosIntakeController::class, 'intake']);
Route::post('/integrations/aidos/receipt', [\App\Http\Controllers\AidosIntakeController::class, 'receipt']);

// Explicit trusted-owner qualification only; independent of client intake.
Route::post('/integrations/owner-qualification/{action}', [\App\Http\Controllers\OwnerQualificationController::class, 'handle'])->where('action','status|submit|pending|claim|result|receipt|lead|resolve');

Route::post('/integrations/aidos/native-flow-control', [\App\Http\Controllers\NativeFlowControlController::class, 'receive']);
