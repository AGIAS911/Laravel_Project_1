<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\MoveItNotification;
use App\Models\Vehicle;
use App\Services\PaidBookingMatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BookingWorkflowController extends Controller
{
    public function accept(Request $request, Booking $booking)
    {
        return DB::transaction(function () use ($request, $booking) {
            $booking = $this->assignedBooking($request, $booking);
            if ($booking->status === 'awaiting_deposit' || ($booking->status === 'confirmed' && $booking->deposit_verified_at)) {
                return response()->json($booking->only(['id', 'status', 'deposit_due_at']));
            }
            abort_unless($booking->status === 'pending' && $booking->scheduled_start_at?->isFuture()
                && $booking->deposit_amount !== null, 409);
            abort_if($booking->deposit_verified_at && !$booking->driver_offer_expires_at?->isFuture(),
                409, 'This booking offer expired.');
            $driver = DriverProfile::with('user')->lockForUpdate()->findOrFail($booking->driver_id);
            $vehicle = Vehicle::with('vehicleType')->lockForUpdate()->findOrFail($booking->vehicle_id);
            abort_unless($vehicle->driver_id === $driver->id, 409);
            $this->ensureAvailable($booking, $driver, $vehicle);

            if ($booking->deposit_verified_at) {
                $booking->update(['status' => 'confirmed', 'driver_offer_expires_at' => null]);
                MoveItNotification::bookingEvent($booking->customer_id, $booking, 'Your driver accepted. Vehicle and driver details are now available.');
            } else {
                $booking->update(['status' => 'awaiting_deposit', 'deposit_due_at' => $booking->depositDeadline()]);
                MoveItNotification::bookingEvent($booking->customer_id, $booking, 'The driver accepted your booking.');
            }

            return response()->json($booking->only(['id', 'status', 'deposit_due_at']));
        }, 3);
    }

    public function reject(Request $request, Booking $booking, PaidBookingMatcher $matcher)
    {
        $data = $request->validate(['rejection_reason' => 'required|string|max:1000']);
        if (!$booking->deposit_verified_at) {
            return $this->transition($request, $booking, 'pending', 'rejected', $data);
        }

        DB::transaction(function () use ($request, $booking, $matcher) {
            $current = $this->assignedBooking($request, $booking);
            abort_unless($current->status === 'pending', 409);
            $matcher->skipCurrentDriver($current);
        }, 3);
        $matcher->findDriver($booking->id);

        return response()->json(['booking_id' => $booking->id, 'status' => 'pending']);
    }

    public function start(Request $request, Booking $booking)
    {
        return $this->transition($request, $booking, 'confirmed', 'in_progress');
    }

    public function complete(Request $request, Booking $booking)
    {
        return $this->transition($request, $booking, 'in_progress', 'completed');
    }

    private function transition(Request $request, Booking $booking, string $from, string $to, array $data = [])
    {
        return DB::transaction(function () use ($request, $booking, $from, $to, $data) {
            $booking = $this->assignedBooking($request, $booking);
            abort_unless($booking->status === $from || $booking->status === $to, 409);
            if ($booking->status === $from) {
                $booking->update($data + ['status' => $to]);
                $message = match ($to) {
                    'rejected' => 'The driver declined your booking.',
                    'in_progress' => 'Your move has started.',
                    'completed' => 'Your move is complete.',
                };
                MoveItNotification::bookingEvent($booking->customer_id, $booking, $message);
            }

            return response()->json(['booking_id' => $booking->id, 'status' => $booking->status]);
        }, 3);
    }

    private function assignedBooking(Request $request, Booking $booking): Booking
    {
        $driver = $request->user()->driverProfile;
        abort_unless($driver?->status === 'approved', 403);

        return $driver->bookings()->lockForUpdate()->findOrFail($booking->id);
    }

    private function ensureAvailable(Booking $booking, DriverProfile $driver, Vehicle $vehicle): void
    {
        abort_unless($driver->status === 'approved' && $driver->user?->is_active
            && $vehicle->status === 'active' && $vehicle->vehicleType?->is_active, 422, 'The vehicle is unavailable.');
        $conflict = Booking::whereKeyNot($booking->id)
            ->where(fn ($query) => $query->where('vehicle_id', $vehicle->id)->orWhere('driver_id', $driver->id))
            ->occupyingWindow($booking->scheduled_start_at, $booking->scheduled_end_at)
            ->lockForUpdate()->first(['id']);
        abort_if($conflict !== null, 409, 'The vehicle or driver is booked for that time.');
    }
}
