<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Models\VehicleType;

class VehicleTypeController extends Controller
{
    public function index()
    {
        if (request()->user()?->role !== 'admin') {
            $vehicleTypes = VehicleType::where('is_active', true)->paginate(12);

            return view('info.vehicles', compact('vehicleTypes'));
        }
        $vehicleTypes = VehicleType::withCount('vehicles')->latest()->paginate(10);

        return view('vehicle-types.index', compact('vehicleTypes'));
    }

    public function show(VehicleType $vehicleType)
    {
        $vehicleType->loadCount('vehicles');

        return view('vehicle-types.show', compact('vehicleType'));
    }
}
