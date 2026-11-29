<?php

use App\Http\Controllers\Admin\DriverReviewController;
use App\Http\Controllers\Admin\PaymentReviewController;
use App\Http\Controllers\Admin\PricingRuleController;
use App\Http\Controllers\Admin\ServiceController as AdminServiceController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VehicleTypeController as AdminVehicleTypeController;
use App\Http\Controllers\Admin\WorkspaceController;
use App\Http\Controllers\Auth\VerificationController;
use App\Http\Controllers\Customer\BookingController as CustomerBookingController;
use App\Http\Controllers\Customer\BookingWorkflowController as CustomerBookingWorkflowController;
use App\Http\Controllers\Customer\InventoryController;
use App\Http\Controllers\Customer\PaymentController;
use App\Http\Controllers\Customer\ReviewController;
use App\Http\Controllers\Customer\ScanSessionController;
use App\Http\Controllers\Driver\BookingWorkflowController as DriverBookingWorkflowController;
use App\Http\Controllers\Driver\DriverBookingController;
use App\Http\Controllers\Driver\DriverController;
use App\Http\Controllers\Driver\DriverProfileController;
use App\Http\Controllers\Shared\BookingController;
use App\Http\Controllers\Shared\BookingServiceController;
use App\Http\Controllers\Shared\ChatbotController;
use App\Http\Controllers\Shared\ContactController;
use App\Http\Controllers\Shared\HomeController;
use App\Http\Controllers\Shared\NotificationController;
use App\Http\Controllers\Shared\PaymentReceiptController;
use App\Http\Controllers\Shared\ProfileController;
use App\Http\Controllers\Shared\ServiceController;
use App\Http\Controllers\Shared\VehicleController;
use App\Http\Controllers\Shared\VehicleTypeController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::view('/how-it-works', 'info.how-it-works')->name('info.how-it-works');
Route::view('/faq', 'info.faq')->name('info.faq');
Route::view('/contact', 'info.contact')->name('info.contact');
Route::post('/contact', [ContactController::class, 'store'])->name('info.contact.store');
Route::view('/policies', 'info.policies')->name('info.policies');

Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth', 'active', 'verified'])->name('dashboard');

Route::get('/home', [HomeController::class, 'index'])->middleware('active')->name('home');

Route::resource('vehicles', VehicleController::class)->middleware(['auth', 'active']);
Route::resource('vehicle-types', AdminVehicleTypeController::class)->except(['index', 'show'])
    ->middleware(['auth', 'active', 'role:admin']);
Route::resource('vehicle-types', VehicleTypeController::class)->only(['index', 'show']);
Route::get('/drivers/{driverProfile}', [DriverProfileController::class, 'show'])->name('drivers.show');
Route::get('/drivers/{driverProfile}/license', [DriverController::class, 'license'])
    ->middleware(['auth', 'active'])->name('drivers.license');
Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/booking/{booking}/review', [ReviewController::class, 'show'])
        ->name('booking.reviews.show');
    Route::post('/booking/{booking}/review', [ReviewController::class, 'store'])
        ->name('booking.reviews.store');
    Route::put('/booking/{booking}/review', [ReviewController::class, 'update'])
        ->name('booking.reviews.update');
    Route::delete('/booking/{booking}/review', [ReviewController::class, 'destroy'])
        ->name('booking.reviews.destroy');
    Route::get('/admin/driver-reviews', [DriverReviewController::class, 'index'])
        ->name('admin.driver-reviews.index');
    Route::get('/admin/drivers/{driverProfile}/reviews', [DriverReviewController::class, 'show'])
        ->name('admin.drivers.reviews.index');
});
Route::middleware(['auth', 'active'])->group(function () {
    Route::resource('booking', CustomerBookingController::class)->except(['index', 'show']);
    Route::resource('booking', BookingController::class)->only(['index', 'show']);
});

Route::middleware(['auth', 'active', 'role:customer'])->scopeBindings()->group(function () {
    Route::get('/bookings/available-vehicles', [CustomerBookingWorkflowController::class, 'vehicles'])->name('bookings.vehicles');
    Route::post('/bookings/{booking}/submit', [CustomerBookingWorkflowController::class, 'submit'])->name('bookings.submit');
    Route::post('/bookings/{booking}/quote', [CustomerBookingWorkflowController::class, 'quote'])->name('bookings.quote');
    Route::post('/bookings/{booking}/match-driver', [CustomerBookingWorkflowController::class, 'retryDriverMatch'])
        ->middleware('throttle:6,1')->name('bookings.match-driver');
    Route::patch('/bookings/{booking}/cancel', [CustomerBookingWorkflowController::class, 'cancel'])->name('bookings.cancel');
    Route::get('/bookings/{booking}/scan', [ScanSessionController::class, 'workspace'])
        ->name('scan-sessions.workspace');
    Route::post('/bookings/{booking}/scan-sessions', [ScanSessionController::class, 'store'])
        ->name('scan-sessions.store');
    Route::get('/bookings/{booking}/scan/inventory', [ScanSessionController::class, 'inventory'])
        ->name('scan-sessions.inventory');
    Route::get('/bookings/{booking}/scan-sessions/{scanSession}', [ScanSessionController::class, 'show'])
        ->name('scan-sessions.show');
    Route::delete('/bookings/{booking}/scan-sessions/{scanSession}', [ScanSessionController::class, 'close'])
        ->name('scan-sessions.close');
    Route::get('/bookings/{booking}/inventory', [InventoryController::class, 'index'])->name('bookings.inventory.index');
    Route::get('/bookings/{booking}/inventory/{inventoryItem}/image', [InventoryController::class, 'image'])->name('bookings.inventory.image');
    Route::post('/bookings/start-inventory', [InventoryController::class, 'startBooking'])->name('bookings.inventory.start');
    Route::post('/bookings/{booking}/inventory', [InventoryController::class, 'store'])->name('bookings.inventory.store');
    Route::put('/bookings/{booking}/inventory/{inventoryItem}', [InventoryController::class, 'update'])->name('bookings.inventory.update');
    Route::patch('/bookings/{booking}/inventory/{inventoryItem}', [InventoryController::class, 'updateQuantity'])->name('bookings.inventory.quantity');
    Route::delete('/bookings/{booking}/inventory/{inventoryItem}', [InventoryController::class, 'destroy'])->name('bookings.inventory.destroy');
});

Route::resource('booking-services', BookingServiceController::class)
    ->middleware(['auth', 'active']);

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/{id}/open', [NotificationController::class, 'open'])
        ->name('notifications.open');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead'])
        ->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])
        ->name('notifications.read-all');
});

Auth::routes(['verify' => true]);
Route::view('/driver/application-pending', 'driver.application-pending')->name('driver.application.pending');
Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/email/verification-notification', [VerificationController::class, 'resend'])
        ->name('verification.send');
    Route::put('/password', [ProfileController::class, 'updatePassword']);
    Route::put('/password/reset', [ProfileController::class, 'updatePassword']);
});
Route::resource('services', AdminServiceController::class)->except(['index', 'show'])
    ->middleware(['auth', 'active', 'role:admin']);
Route::resource('services', ServiceController::class)->only(['index', 'show']);

//--------------------------------------------------------
Route::middleware(['auth', 'active', 'role:driver'])->prefix('driver')->name('driver.')->group(function () {
    Route::get('/bookings', [DriverBookingController::class, 'index'])->name('bookings.index');
    Route::get('/schedule', [DriverBookingController::class, 'schedule'])->name('schedule');
    Route::patch('/bookings/{booking}/accept', [DriverBookingWorkflowController::class, 'accept'])->name('bookings.accept');
    Route::patch('/bookings/{booking}/reject', [DriverBookingWorkflowController::class, 'reject'])->name('bookings.reject');
    Route::patch('/bookings/{booking}/start', [DriverBookingWorkflowController::class, 'start'])->name('bookings.start');
    Route::patch('/bookings/{booking}/complete', [DriverBookingWorkflowController::class, 'complete'])->name('bookings.complete');
    Route::get('/dashboard', [DriverController::class, 'dashboard'])->name('dashboard');
    Route::get('/profile', [DriverController::class, 'show'])->name('profile.show');
    Route::get('/profile/edit', [DriverController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [DriverController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [DriverController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', 'active', 'role:admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/dashboard', [WorkspaceController::class, 'index'])->name('dashboard');
        Route::get('/driver-approvals', [UserController::class, 'index'])->name('driver-approvals');
        Route::patch('/vehicle-types/{vehicleType}/status', [AdminVehicleTypeController::class, 'setStatus'])->name('vehicle-types.status');
        Route::patch('/services/{service}/status', [AdminServiceController::class, 'setStatus'])->name('services.status');
        Route::get('/reports/export', [WorkspaceController::class, 'exportReports'])->name('reports.export');
        Route::get('/reports', [WorkspaceController::class, 'reports'])->name('reports');
        Route::get('/settings', [WorkspaceController::class, 'settings'])->name('settings');
        Route::put('/settings', [WorkspaceController::class, 'updateSettings'])->name('settings.update');
        Route::get('/inbox', [WorkspaceController::class, 'inbox'])->name('inbox');
        Route::get('/payments', [PaymentReviewController::class, 'index'])->name('payments.index');
        Route::get('/payments/{id}', [PaymentReviewController::class, 'show'])->name('payments.show');
        Route::post('/payments/{id}/approve', [PaymentReviewController::class, 'approve'])->name('payments.approve');
        Route::post('/payments/{id}/reject', [PaymentReviewController::class, 'reject'])->name('payments.reject');
        Route::patch('/users/{user}/driver-status', [UserController::class, 'reviewDriver'])->name('users.driver-status');
        Route::apiResource('pricing-rules', PricingRuleController::class)->except('show');
        Route::resource('users', UserController::class)
            ->only(['index', 'store', 'update', 'destroy']);
    });

Auth::routes();

Route::get('/home', [HomeController::class, 'index'])->name('home');

Route::get('/chatbot', [ChatbotController::class, 'index'])->name('chatbot.index');
Route::get('/chatbot/conversations/{conversation}', [ChatbotController::class, 'history'])
    ->whereNumber('conversation')
    ->name('chatbot.history');

Route::post('/chatbot/message', [ChatbotController::class, 'send'])
    ->name('chatbot.message');
Route::middleware(['auth', 'active', 'role:customer'])->group(function () {
    Route::get('/payments', [PaymentController::class, 'index'])
        ->name('payments.index');
    Route::get('/payments/create', [PaymentController::class, 'create'])
        ->name('payments.create');
    Route::post('/payments', [PaymentController::class, 'store'])
        ->name('payments.store');
});

Route::middleware(['auth', 'active'])->get('/payments/{id}/receipt', [PaymentReceiptController::class, 'show'])
    ->name('payments.receipt');

