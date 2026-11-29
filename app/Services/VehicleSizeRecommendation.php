<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Vehicle;
use App\Models\VehicleType;
use Illuminate\Support\Collection;

class VehicleSizeRecommendation
{
    public function options(Booking $booking): array
    {
        $vehicleTypes = VehicleType::where('is_active', true)->orderBy('name')
            ->with(['vehicles' => fn ($query) => $query->eligibleForBooking()
                ->select('id', 'vehicle_type_id', 'capacity_kg', 'capacity_m3')])
            ->get();
        $estimate = $this->totals($booking->inventoryItems()->where('status', 'confirmed')->get());
        $recommendedTypeId = $booking->needsInventory() && $estimate['weight'] > 0 && $estimate['volume'] > 0
            ? $this->smallestFittingType($vehicleTypes, $estimate)
            : null;

        return compact('vehicleTypes', 'estimate', 'recommendedTypeId');
    }

    private function smallestFittingType(Collection $vehicleTypes, array $estimate): ?int
    {
        $limits = config('inventory.size_limits');

        $bestFit = $vehicleTypes->flatMap(fn (VehicleType $type) => $type->vehicles)
            ->map(fn (Vehicle $vehicle) => [
                'typeId' => $vehicle->vehicle_type_id,
                'weight' => $limits[$vehicle->capacity_kg][0] ?? 0,
                'volume' => $limits[$vehicle->capacity_m3][1] ?? 0,
            ])
            ->filter(fn (array $capacity) => $capacity['weight'] >= $estimate['weight']
                && $capacity['volume'] >= $estimate['volume'])
            ->sortBy([['volume', 'asc'], ['weight', 'asc'], ['typeId', 'asc']])
            ->first();

        return $bestFit['typeId'] ?? null;
    }

    private function totals(Collection $items): array
    {
        $weight = $volume = 0;
        foreach ($items as $item) {
            [$itemWeight, $itemVolume] = $item->estimate();
            $weight += $itemWeight * $item->quantity;
            $volume += $itemVolume * $item->quantity;
        }

        return ['weight' => round($weight, 2), 'volume' => round($volume, 3)];
    }
}
