<?php

use App\Http\Controllers\ReservationController;
use Illuminate\Support\Facades\Route;

Route::post('/reservations', [ReservationController::class, 'store']);
Route::get('/reservations/{id}', [ReservationController::class, 'show']);
Route::post('/reservations/{id}/confirm', [ReservationController::class, 'confirm']);
Route::post('/reservations/{id}/cancel', [ReservationController::class, 'cancel']);
