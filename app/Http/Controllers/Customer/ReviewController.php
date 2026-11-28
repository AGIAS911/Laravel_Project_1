<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function show(Request $request, Booking $booking): JsonResponse
    {
        $booking = $request->user()->bookings()
            ->with(['review', 'vehicle'])
            ->findOrFail($booking->id);
        $driverProfileId = $booking->driver_id ?? $booking->vehicle?->driver_id;

        return response()->json([
            'booking_id' => $booking->id,
            'status' => $booking->status,
            'can_review' => $booking->status === 'completed' && $booking->review === null,
            'driver_profile_url' => $driverProfileId !== null && in_array($booking->status, ['confirmed', 'in_progress', 'completed'], true)
                ? route('drivers.show', $driverProfileId) : null,
            'review' => $booking->review === null ? null : [
                'id' => $booking->review->id,
                'rating' => $booking->review->rating,
            ],
        ]);
    }

    public function store(Request $request, Booking $booking): JsonResponse
    {
        $booking = $request->user()->bookings()
            ->with(['review', 'vehicle'])
            ->findOrFail($booking->id);

        if ($booking->status !== 'completed') {
            return response()->json(['message' => 'Reviews are available after the booking is completed.'], 409);
        }

        if ($booking->review !== null) {
            return response()->json(['message' => 'This booking already has a review.'], 409);
        }

        if (($booking->driver_id ?? $booking->vehicle?->driver_id) === null) {
            return response()->json(['message' => 'This booking has no assigned driver.'], 409);
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $review = $booking->review()->create($validated);
        $request->session()->flash('success', 'Thank you for your review.');

        return response()->json([
            'review' => [
                'id' => $review->id,
                'rating' => $review->rating,
                'created_at' => $review->created_at,
            ],
        ], 201);
    }

    public function update(Request $request, Booking $booking): JsonResponse
    {
        $booking = $request->user()->bookings()
            ->with('review')
            ->where('status', 'completed')
            ->findOrFail($booking->id);

        if ($booking->review === null) {
            return response()->json(['message' => 'No review exists for this booking.'], 404);
        }

        return response()->json(['message' => 'Submitted reviews cannot be changed.'], 409);
    }

    public function destroy(Request $request, Booking $booking): JsonResponse
    {
        $booking = $request->user()->bookings()
            ->with('review')
            ->where('status', 'completed')
            ->findOrFail($booking->id);

        if ($booking->review === null) {
            return response()->json(['message' => 'No review exists for this booking.'], 404);
        }

        return response()->json(['message' => 'Submitted reviews cannot be removed.'], 409);
    }
}
