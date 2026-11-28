<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\ContributionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\FineController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\MeetingController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MpesaController;
use App\Http\Controllers\PaymentRequestController;
use App\Http\Controllers\RotationController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StatementController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:10,1')->name('login.store');
    Route::post('/demo-login/{id}', [LoginController::class, 'demo'])->whereNumber('id')->name('demo-login');
});
Route::post('/logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

Route::middleware(['auth', 'chama'])->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::get('/group', GroupController::class)->name('group');

    Route::get('/statement', [StatementController::class, 'mine'])->name('statement.mine');
    Route::get('/members/{member}/statement', [StatementController::class, 'show'])->name('statement.show');

    Route::get('/members', [MemberController::class, 'index'])->name('members.index');
    Route::get('/members/create', [MemberController::class, 'create'])->name('members.create');
    Route::post('/members', [MemberController::class, 'store'])->name('members.store');
    Route::get('/members/{member}/edit', [MemberController::class, 'edit'])->name('members.edit');
    Route::put('/members/{member}', [MemberController::class, 'update'])->name('members.update');

    Route::get('/contributions', [ContributionController::class, 'index'])->name('contributions.index');
    Route::post('/contributions', [ContributionController::class, 'store'])->name('contributions.store');
    Route::post('/contributions/{contribution}/void', [ContributionController::class, 'void'])->name('contributions.void');

    Route::get('/fines', [FineController::class, 'index'])->name('fines.index');
    Route::post('/fines', [FineController::class, 'store'])->name('fines.store');
    Route::post('/fines/{fine}/pay', [FineController::class, 'pay'])->name('fines.pay');
    Route::post('/fines/{fine}/waive', [FineController::class, 'waive'])->name('fines.waive');

    Route::get('/loans', [LoanController::class, 'index'])->name('loans.index');
    Route::get('/loans/create', [LoanController::class, 'create'])->name('loans.create');
    Route::post('/loans', [LoanController::class, 'store'])->name('loans.store');
    Route::get('/loans/{loan}', [LoanController::class, 'show'])->name('loans.show');
    Route::post('/loans/{loan}/decide', [LoanController::class, 'decide'])->name('loans.decide');
    Route::post('/loans/{loan}/disburse', [LoanController::class, 'disburse'])->name('loans.disburse');
    Route::post('/loans/{loan}/repay', [LoanController::class, 'repay'])->name('loans.repay');
    Route::post('/loans/{loan}/settle', [LoanController::class, 'settle'])->name('loans.settle');

    Route::get('/merry-go-round', [RotationController::class, 'index'])->name('rotation.index');
    Route::post('/merry-go-round/generate', [RotationController::class, 'generate'])->name('rotation.generate');
    Route::post('/merry-go-round/{slot}/payout', [RotationController::class, 'payout'])->name('rotation.payout');
    Route::post('/merry-go-round/swaps', [RotationController::class, 'requestSwap'])->name('rotation.swap');
    Route::post('/merry-go-round/swaps/{swap}/decide', [RotationController::class, 'decideSwap'])->name('rotation.swap.decide');

    Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses.index');
    Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
    Route::post('/expenses/{expense}/void', [ExpenseController::class, 'void'])->name('expenses.void');

    Route::get('/meetings', [MeetingController::class, 'index'])->name('meetings.index');
    Route::get('/meetings/create', [MeetingController::class, 'create'])->name('meetings.create');
    Route::post('/meetings', [MeetingController::class, 'store'])->name('meetings.store');
    Route::get('/meetings/{meeting}', [MeetingController::class, 'show'])->name('meetings.show');

    Route::get('/mpesa', [MpesaController::class, 'index'])->name('mpesa.index');
    Route::post('/mpesa/import', [MpesaController::class, 'import'])->name('mpesa.import');
    Route::get('/mpesa/prompts', [PaymentRequestController::class, 'index'])->name('mpesa.prompts.index');
    Route::post('/mpesa/prompts', [PaymentRequestController::class, 'store'])->name('mpesa.prompts.store');
    Route::post('/mpesa/prompts/check-all', [PaymentRequestController::class, 'checkAll'])->name('mpesa.prompts.check-all');
    Route::post('/mpesa/prompts/{prompt}/check', [PaymentRequestController::class, 'check'])->name('mpesa.prompts.check');
    Route::post('/mpesa/prompts/{prompt}/dismiss', [PaymentRequestController::class, 'dismiss'])->name('mpesa.prompts.dismiss');
    Route::get('/mpesa/unmatched', [MpesaController::class, 'unmatched'])->name('mpesa.unmatched');
    Route::post('/mpesa/{tx}/resolve', [MpesaController::class, 'resolve'])->name('mpesa.resolve');
    Route::post('/mpesa/{tx}/ignore', [MpesaController::class, 'ignore'])->name('mpesa.ignore');

    Route::get('/ledger', [LedgerController::class, 'index'])->name('ledger.index');
    Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
});
