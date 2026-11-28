<?php

namespace App\Http\Controllers\Driver;

use App\Http\Controllers\Controller;

use App\Models\DriverProfile;
use App\Models\Review;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DriverProfileController extends Controller
{
    public function show(Request $request, DriverProfile $driverProfile): JsonResponse
    {
        $user = $request->user();
        $canSeeDriver = $user && ($user->role === 'admin' || $user->id === $driverProfile->user_id
            || $user->bookings()->where('driver_id', $driverProfile->id)
                ->whereIn('status', ['confirmed', 'in_progress', 'completed'])->exists());

        $driverProfile->loadAvg('reviews as average_rating', 'rating');
        $ratings = $driverProfile->reviews()
            ->latest('reviews.created_at')
            ->paginate(20);

        return response()->json([
            'driver' => $canSeeDriver ? [
                'id' => $driverProfile->id,
                'name' => $driverProfile->user->name,
            ] : null,
            'average_rating' => round((float) ($driverProfile->average_rating ?? 0), 1),
            'reviews_count' => $ratings->total(),
            'ratings' => $ratings->getCollection()
                ->map(fn (Review $review) => [
                    'rating' => $review->rating,
                    'created_at' => $review->created_at,
                ])
                ->values(),
            'pagination' => [
                'current_page' => $ratings->currentPage(),
                'last_page' => $ratings->lastPage(),
                'per_page' => $ratings->perPage(),
                'total' => $ratings->total(),
            ],
        ]);
    }
}
