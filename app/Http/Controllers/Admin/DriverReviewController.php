<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DriverProfile;
use App\Models\Review;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DriverReviewController extends Controller
{
    public function index(): View
    {
        abort_unless(auth()->user()->role === 'admin', 403);

        $drivers = DriverProfile::with('user')
            ->withCount('reviews')
            ->withAvg('reviews as average_rating', 'rating')
            ->orderBy('id')
            ->paginate(20);

        $recentReviews = Review::with(['booking.customer', 'booking.driver.user'])
            ->whereHas('booking', fn ($bookings) => $bookings->where('status', 'completed'))
            ->latest()->paginate(20, ['*'], 'reviews');

        return view('admin.drivers.index', compact('drivers', 'recentReviews'));
    }

    public function show(Request $request, DriverProfile $driverProfile): JsonResponse|View
    {
        if ($request->user()->role !== 'admin') {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }

            abort(403);
        }

        $driverProfile->load('user');
        $reviews = Review::forDriver($driverProfile->id)
            ->with('booking.customer')
            ->latest()
            ->paginate(20);

        if (! $request->expectsJson()) {
            return view('admin.drivers.reviews', compact('driverProfile', 'reviews'));
        }

        return response()->json([
            'reviews' => $reviews->getCollection()
                ->map(fn (Review $review) => [
                    'id' => $review->id,
                    'booking_id' => $review->booking_id,
                    'customer_name' => $review->booking->customer->name,
                    'rating' => $review->rating,
                    'comment' => $review->comment,
                    'created_at' => $review->created_at,
                ])
                ->values(),
            'pagination' => [
                'current_page' => $reviews->currentPage(),
                'last_page' => $reviews->lastPage(),
                'per_page' => $reviews->perPage(),
                'total' => $reviews->total(),
            ],
        ]);
    }
}
