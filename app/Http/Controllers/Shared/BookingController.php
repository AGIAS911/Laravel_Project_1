<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\PlatformSetting;
use App\Models\Service;
use Illuminate\Http\Request;

class BookingController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $statuses = [];
        foreach (BookingStatus::cases() as $case) {
            $statuses[$case->value] = $case->filterLabel();
        }
        $requestedStatus = $request->query('status');
        $status = is_string($requestedStatus) ? BookingStatus::tryFrom($requestedStatus)?->value : null;
        $search = $request->query('q', '');
        $search = is_string($search) ? trim(substr($search, 0, 40)) : '';
        $query = $user->role === 'admin' ? Booking::query() : $user->bookings();
        $drivers = $user->role === 'admin'
            ? DriverProfile::with('user:id,name')->orderBy('id')->get(['id', 'user_id'])
            : collect();
        $driverFilter = $request->query('driver');
        $driverFilter = is_string($driverFilter) && $drivers->contains('id', $driverFilter) ? $driverFilter : null;
        $relations = $user->role === 'admin' ? ['customer', 'driver.user'] : ['vehicle.vehicleType', 'preferredVehicleType'];
        $bookings = $query->with($relations)
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($driverFilter, fn ($query) => $query->where('driver_id', $driverFilter))
            ->when($search !== '', fn ($query) => $query->where('id', ctype_digit($search) && strlen($search) <= 18 ? $search : 0))
            ->latest('id')->paginate(10)->appends(array_filter(['status' => $status, 'q' => $search, 'driver' => $driverFilter]));

        return view('booking.index', compact('bookings', 'statuses', 'status', 'search', 'drivers', 'driverFilter'));
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $id)
    {
        $user = $request->user();
        $booking = match ($user->role) {
            'admin' => Booking::findOrFail($id),
            'driver' => $user->driverProfile?->bookings()->where('status', '!=', BookingStatus::Draft->value)->findOrFail($id),
            default => $user->bookings()->findOrFail($id),
        };
        abort_unless($booking, 404);

        if ($request->expectsJson()) {
            $details = $booking->only([
                'id', 'status', 'distance_km', 'scheduled_start_at', 'scheduled_end_at',
                'total_price', 'deposit_amount', 'deposit_due_at', 'rejection_reason', 'notes',
                'pickup_floor', 'pickup_has_elevator', 'destination_floor', 'destination_has_elevator',
            ]);
            foreach (['pickup', 'destination'] as $stop) {
                $lat = $booking->{ $stop.'_latitude' };
                $lng = $booking->{ $stop.'_longitude' };
                $details[$stop] = $lat === null || $lng === null ? null : [
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'navigation_url' => 'https://www.google.com/maps/dir/?'.http_build_query([
                        'api' => 1, 'destination' => $lat.','.$lng, 'travelmode' => 'driving',
                    ]),
                ];
            }
            if ($user->role === 'admin' || $booking->assignmentVisibleToCustomer()) {
                $details['driver'] = $booking->driver?->user?->only(['name', 'phone']);
                $vehicle = $booking->vehicle;
                $details['vehicle'] = $vehicle ? [
                    'name' => $vehicle->name,
                    'plate_number' => $vehicle->plate_number,
                    'type' => $vehicle->vehicleType?->name,
                    'photo_url' => $vehicle->image ? asset($vehicle->image) : null,
                ] : null;
            }

            return response()->json($details);
        }

        $booking->load(['inventoryItems', 'bookingServices.service', 'review', 'preferredVehicleType']);
        $services = $user->id === $booking->customer_id && $booking->status === BookingStatus::Draft->value
            ? Service::where('is_active', true)->orderBy('name')->get()
            : collect();

        $receiptUnderReview = $user->id === $booking->customer_id && $booking->status === BookingStatus::AwaitingDeposit->value
            && $booking->payments()->where('status', 'pending')->where('purpose', 'deposit')->exists();

        $cancellationRequiresReview = $user->id === $booking->customer_id
            && in_array($booking->status, [BookingStatus::Pending->value, BookingStatus::AwaitingDeposit->value], true)
            && ($receiptUnderReview || $booking->payments()->whereIn('status', ['pending', 'approved'])->exists());

        $cliqConfigured = $booking->status === BookingStatus::AwaitingDeposit->value && PlatformSetting::cliqConfigured();

        return view('booking.show', compact('booking', 'services', 'receiptUnderReview', 'cancellationRequiresReview', 'cliqConfigured'));
    }
}
