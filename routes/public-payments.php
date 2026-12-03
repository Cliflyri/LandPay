<?php
use App\Http\Controllers\PublicPaymentController;
use App\Http\Middleware\PublicPaymentBoundary;
use Illuminate\Support\Facades\Route;
Route::prefix('pay')->middleware([PublicPaymentBoundary::class, 'throttle:60,1,public-page'])->group(function () {
    Route::get('/', [PublicPaymentController::class,'create']);
    Route::get('form.js', fn () => response()->file(resource_path('js/public-payments.js'), ['Content-Type'=>'text/javascript']));
    Route::post('quote', [PublicPaymentController::class,'quote'])->middleware('throttle:15,1,public-quote');
    Route::post('charge', [PublicPaymentController::class,'store'])->middleware('throttle:5,1,public-charge');
    Route::post('status', [PublicPaymentController::class,'status']);
});
