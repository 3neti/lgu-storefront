<?php

use App\Http\Controllers\BusinessPermitApplicationController;
use App\Http\Controllers\Domain\BusinessPermits\StaffReviewController;
use App\Http\Controllers\Domain\BusinessPermits\SubmitApplicationController;
use App\Http\Middleware\RememberPermitApplicationDestination;
use Illuminate\Support\Facades\Route;
use Webkul\Core\Http\Middleware\NoCacheMiddleware;
use Webkul\Shop\Http\Middleware\AuthenticateCustomer;

Route::get('/business-permits/new', [BusinessPermitApplicationController::class, 'create'])->middleware([NoCacheMiddleware::class, RememberPermitApplicationDestination::class, AuthenticateCustomer::class])->name('business-permits.create');
Route::middleware([AuthenticateCustomer::class, NoCacheMiddleware::class])->group(function () {
    Route::get('/business-permits', [BusinessPermitApplicationController::class, 'index'])->name('business-permits.index');
    Route::post('/business-permits', [BusinessPermitApplicationController::class, 'store'])->name('business-permits.store');
    Route::get('/business-permits/{businessPermit}/edit', [BusinessPermitApplicationController::class, 'edit'])->name('business-permits.edit');
    Route::put('/business-permits/{businessPermit}', [BusinessPermitApplicationController::class, 'update'])->name('business-permits.update');
    Route::post('/business-permits/{businessPermit}/submit', SubmitApplicationController::class)->name('business-permits.submit');
});

Route::prefix(config('app.admin_url'))->middleware(['admin', NoCacheMiddleware::class])->group(function () {
    Route::get('/business-permits', [StaffReviewController::class, 'index'])->name('admin.business-permits.index');
    Route::get('/business-permits/{businessPermit}', [StaffReviewController::class, 'show'])->name('admin.business-permits.show');
    Route::post('/business-permits/{businessPermit}/review', [StaffReviewController::class, 'update'])->name('admin.business-permits.review');
});
