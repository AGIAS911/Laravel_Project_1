<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Service;
use App\Models\VehicleType;
use App\Services\VehicleSizeRecommendation;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon as LaravelCarbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BookingController extends Controller
{
    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        abort_unless($request->user()->role === 'customer', 403);
        return view("booking.create");
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        abort_unless($request->user()->role === 'customer', 403);
        $request->validate(['vehicle_id' => ['prohibited'], 'driver_id' => ['prohibited']]);
        $data = $request->validate($this->bookingRules() + [
            'booking_method' => ['sometimes', Rule::in(['quick', 'manual', 'scan'])],
        ]);
        $data['customer_id'] = $request->user()->id;
        $data['status'] = BookingStatus::Draft->value;
        $data = $this->draftValues($data);

        $booking = Booking::create($data);

        $destination = match ($booking->booking_method) {
            'quick' => route('booking.edit', ['booking' => $booking, 'step' => 'type']),
            'manual' => route('booking.show', $booking).'#inventory',
            'scan' => route('scan-sessions.workspace', $booking),
            default => route($request->boolean('open_phone_scan') ? 'scan-sessions.workspace' : 'booking.show', $booking),
        };

        return redirect($destination)->with('success', 'Booking draft created.');
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, string $id, VehicleSizeRecommendation $recommendation)
    {
        abort_unless($request->user()->role === 'customer', 403);
        $booking = $request->user()->bookings()->where('status', BookingStatus::Draft->value)->findOrFail($id);
        $step = null;

        if ($booking->booking_method) {
            if ($booking->needsInventory() && !$booking->inventoryItems()->where('status', 'confirmed')->exists()) {
                return redirect(route('booking.show', $booking).'#inventory');
            }
            $next = match (true) {
                !$booking->preferredVehicleType?->is_active => 'type',
                !$booking->hasRoute() => 'route',
                !$booking->scheduled_start_at?->isFuture() => 'time',
                default => 'review',
            };
            $requested = $request->query('step');
            $steps = ['type', 'route', 'time', 'review'];
            $step = in_array($requested, array_slice($steps, 0, array_search($next, $steps, true) + 1), true)
                ? $requested : $next;

            if ($step === 'type') {
                return view('booking.vehicle-type', ['booking' => $booking] + $recommendation->options($booking));
            }

            if ($step === 'review') {
                return redirect(route('booking.show', $booking).'#services');
            }
        }

        $vehicleTypes = $step === null ? VehicleType::where('is_active', true)->orderBy('name')->pluck('name', 'id') : collect();

        return view('booking.edit', compact('booking', 'step', 'vehicleTypes'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        abort_unless($request->user()->role === 'customer', 403);

        $step = $request->validate([
            'booking_step' => ['sometimes', Rule::in(['type', 'route', 'time'])],
            'vehicle_id' => ['prohibited'],
            'driver_id' => ['prohibited'],
        ])['booking_step'] ?? null;
        $rules = $this->bookingRules();
        $coordinates = ['pickup_latitude', 'pickup_longitude', 'destination_latitude', 'destination_longitude'];
        $rules = match ($step) {
            'type' => ['preferred_vehicle_type_id' => ['required', ...$rules['preferred_vehicle_type_id']]],
            'route' => array_map(fn ($rules) => ['required', ...$rules], array_intersect_key($rules, array_flip($coordinates)))
                + array_diff_key($rules, array_flip(['scheduled_start_at', 'preferred_vehicle_type_id', ...$coordinates])),
            'time' => ['scheduled_start_at' => ['required', ...$rules['scheduled_start_at']]],

            default => $rules,
        };
        $data = $this->draftValues($request->validate($rules));

        DB::transaction(function () use ($request, $id, $data, $step) {
            $booking = $request->user()->bookings()->where('status', BookingStatus::Draft->value)->lockForUpdate()->findOrFail($id);
            if ($booking->booking_method && !$step) {
                throw ValidationException::withMessages(['booking_step' => 'Continue from the current booking step.']);
            }
            if ($booking->booking_method && $booking->needsInventory()
                && !$booking->inventoryItems()->where('status', 'confirmed')->exists()) {
                throw ValidationException::withMessages(['booking_step' => 'Confirm at least one item before choosing a vehicle.']);
            }
            if (in_array($step, ['route', 'time'], true) && !$booking->preferredVehicleType?->is_active) {
                throw ValidationException::withMessages(['preferred_vehicle_type_id' => 'Choose an active vehicle type first.']);
            }
            if ($step === 'time' && !$booking->hasRoute()) {
                throw ValidationException::withMessages(['pickup_latitude' => 'Set both locations first.']);
            }
            $booking->fill($data);
            if ($booking->isDirty('preferred_vehicle_type_id')) {
                $booking->fill(['vehicle_id' => null, 'driver_id' => null]);
            }

            if ($step === 'time' && !$booking->bookingServices()->whereHas('service', fn ($query) => $query->where('type', Service::TYPE_TRANSPORT))->exists()) {
                $transport = Service::where('is_active', true)->where('type', Service::TYPE_TRANSPORT)->limit(2)->get();
                if ($transport->count() === 1) {
                    $service = $transport->first();
                    $booking->bookingServices()->create([
                        'service_id' => $service->id, 'service_name' => $service->name,
                        'unit' => $service->unit, 'quantity' => 1, 'unit_price' => $service->price,
                    ]);
                }
            }
            if ($booking->isDirty([
                'vehicle_id', 'preferred_vehicle_type_id', 'pickup_latitude', 'pickup_longitude',
                'destination_latitude', 'destination_longitude', 'scheduled_start_at', 'scheduled_end_at',
            ])) {
                $booking->fill([
                    'distance_km' => null, 'total_price' => null, 'deposit_amount' => null,
                    'commission_rate' => null, 'commission_amount' => null,
                ]);
            }
            $booking->save();
        });

        $next = ['type' => 'route', 'route' => 'time'][$step] ?? null;

        if ($next) {
            return redirect()->route('booking.edit', ['booking' => $id, 'step' => $next]);
        }

        return redirect(route('booking.show', $id).($step === 'time' ? '#services' : ''))
            ->with('success', 'Booking draft saved.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id)
    {
        abort_unless($request->user()->role === 'customer', 403);
        DB::transaction(function () use ($request, $id) {
            $booking = $request->user()->bookings()->where('status', BookingStatus::Draft->value)->lockForUpdate()->findOrFail($id);
            $images = $booking->inventoryItems()->whereNotNull('image')->pluck('image')->all();
            $booking->inventoryItems()->delete();
            $booking->scanSessions()->delete();
            $booking->bookingServices()->delete();
            $booking->delete();
            if ($images) {
                DB::afterCommit(fn () => Storage::disk('local')->delete($images));
            }
        });
        return redirect()->route('booking.index')
            ->with('success', 'Booking deleted successfully');
    }

    private function bookingRules(): array
    {
        return [
            'preferred_vehicle_type_id' => ['nullable', 'integer', Rule::exists(VehicleType::class, 'id')->where('is_active', true)],
            'pickup_latitude' => ['required_with:pickup_longitude', 'nullable', 'numeric', 'decimal:0,7', 'between:-90,90'],
            'pickup_longitude' => ['required_with:pickup_latitude', 'nullable', 'numeric', 'decimal:0,7', 'between:-180,180'],
            'destination_latitude' => ['required_with:destination_longitude', 'nullable', 'numeric', 'decimal:0,7', 'between:-90,90'],
            'destination_longitude' => ['required_with:destination_latitude', 'nullable', 'numeric', 'decimal:0,7', 'between:-180,180'],
            'pickup_floor' => ['sometimes', 'required', 'integer', 'between:-32768,32767'],
            'pickup_has_elevator' => ['sometimes', 'required', 'boolean'],
            'destination_floor' => ['sometimes', 'required', 'integer', 'between:-32768,32767'],
            'destination_has_elevator' => ['sometimes', 'required', 'boolean'],
            'scheduled_start_at' => ['nullable', 'bail', 'date', function ($attribute, $value, $fail) {
                if (!LaravelCarbon::parse($value, config('booking.timezone'))->isFuture()) {
                    $fail('Choose a booking time in the future (Amman time).');
                }
            }],

            'notes' => ['nullable', 'string', 'max:16383'],
        ];
    }

    private function draftValues(array $data): array
    {

        if (array_key_exists('scheduled_start_at', $data)) {
            $appointment = $data['scheduled_start_at'] === null
                ? null
                : LaravelCarbon::parse($data['scheduled_start_at'], config('booking.timezone'))->utc();

            $data['scheduled_start_at'] = $appointment;
            $data['scheduled_end_at'] = $appointment ? Booking::slotEnd($appointment) : null;
        }

        return $data;
    }
}
