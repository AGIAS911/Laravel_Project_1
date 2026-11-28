<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class Booking extends Model
{
    use HasFactory;

    protected $fillable = [
        'customer_id',
        'vehicle_id',
        'booking_method',
        'preferred_vehicle_type_id',
        'driver_id',
        'pickup_latitude',
        'pickup_longitude',
        'destination_latitude',
        'destination_longitude',
        'distance_km',
        'pickup_floor',
        'pickup_has_elevator',
        'destination_floor',
        'destination_has_elevator',
        'scheduled_start_at',
        'scheduled_end_at',
        'deposit_due_at',
        'deposit_verified_at',
        'driver_offer_expires_at',
        'total_price',
        'deposit_amount',
        'commission_rate',
        'commission_amount',
        'status',
        'rejection_reason',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'pickup_latitude' => 'decimal:7',
            'pickup_longitude' => 'decimal:7',
            'destination_latitude' => 'decimal:7',
            'destination_longitude' => 'decimal:7',
            'distance_km' => 'decimal:2',
            'pickup_floor' => 'integer',
            'pickup_has_elevator' => 'boolean',
            'destination_floor' => 'integer',
            'destination_has_elevator' => 'boolean',
            'scheduled_start_at' => 'datetime',
            'scheduled_end_at' => 'datetime',
            'deposit_due_at' => 'datetime',
            'deposit_verified_at' => 'datetime',
            'driver_offer_expires_at' => 'datetime',
            'total_price' => 'decimal:3',
            'deposit_amount' => 'decimal:3',
            'commission_rate' => 'decimal:2',
            'commission_amount' => 'decimal:3',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // بنحسب نهاية الموعد 
    public static function slotEnd(Carbon $appointment): Carbon
    {
        return $appointment->copy()->addMinutes(config('booking.slot_minutes'));
    }

    public function scopeOccupyingWindow(Builder $query, $start, $end): Builder
    {
        return $query->where(fn ($states) => $states->whereIn('status', ['confirmed', 'in_progress'])
            ->orWhere(fn ($offer) => $offer->where('status', 'pending')
                ->whereNotNull('deposit_verified_at')->where('driver_offer_expires_at', '>', now()))
            ->orWhere(fn ($hold) => $hold->where('status', 'awaiting_deposit')
                ->where(fn ($active) => $active->where('deposit_due_at', '>', now())
                    ->orWhereHas('payments', fn ($payment) => $payment->where('purpose', Payment::PURPOSE_DEPOSIT)
                        ->whereIn('status', [Payment::STATUS_PENDING, Payment::STATUS_APPROVED])))))
            ->where('scheduled_start_at', '<', $end)
            ->where('scheduled_end_at', '>', $start);
    }

    public function scopeWithStatusTotals(Builder $query): Builder
    {
        return $query->selectRaw('status, COUNT(*) AS total')->groupBy('status');
    }

    public function scopeUpcomingForDriver(Builder $query): Builder
    {
        $now = now();

        return $query->where(fn ($bookings) => $bookings->where('status', 'in_progress')
            ->orWhere(fn ($confirmed) => $confirmed->where('status', 'confirmed')
                ->where(fn ($scheduled) => $scheduled->where('scheduled_start_at', '>=', $now)
                    ->orWhere('scheduled_end_at', '>=', $now))))
            ->orderByRaw("CASE WHEN status = 'in_progress' THEN 0 ELSE 1 END")
            ->orderBy('scheduled_start_at')
            ->orderBy('id');
    }

    /**
     * @param  Collection<int, Carbon>  $days  Start of each day in chronological order.
     * @return Collection<int, int>
     */
    public static function creationCountsByDay(Collection $days): Collection
    {
        if ($days->isEmpty()) {
            return collect();
        }

        $days = $days->values();
        $query = static::where('created_at', '>=', $days->first()->copy()->utc())
            ->where('created_at', '<', $days->last()->copy()->addDay()->utc());

        foreach ($days as $index => $day) {
            $query->selectRaw("COUNT(CASE WHEN created_at >= ? AND created_at < ? THEN 1 END) AS day_$index", [
                $day->copy()->utc(), $day->copy()->addDay()->utc(),
            ]);
        }

        $counts = $query->first();

        return $days->map(fn (Carbon $day, int $index) => (int) $counts->{"day_$index"});
    }

    public function needsInventory(): bool
    {
        return $this->booking_method !== 'quick';
    }

    public function depositDeadline(?array $settings = null): Carbon
    {
        $settings ??= PlatformSetting::values();
        $minutes = filter_var($settings['deposit_minutes'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_unless($minutes !== false, 503, 'Deposit deadline is not configured.');

        return now()->addMinutes($minutes)->min($this->scheduled_start_at);
    }

    public function remainingDeposit(): string
    {
        $approved = $this->approved_deposit_total ?? $this->payments()
            ->where('purpose', Payment::PURPOSE_DEPOSIT)->where('status', Payment::STATUS_APPROVED)->sum('amount');
        $remaining = (int) round((float) $this->deposit_amount * 1000) - (int) round((float) $approved * 1000);

        return number_format(max(0, $remaining) / 1000, 3, '.', '');
    }

    public function assignmentVisibleToCustomer(): bool
    {
        return in_array($this->status, ['confirmed', 'in_progress', 'completed'], true);
    }

    public function preferredVehicleType(): BelongsTo
    {
        return $this->belongsTo(VehicleType::class, 'preferred_vehicle_type_id');
    }

    public function hasRoute(): bool
    {
        return !in_array(null, $this->only([
            'pickup_latitude', 'pickup_longitude', 'destination_latitude', 'destination_longitude',
        ]), true);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class);
    }

    public function bookingServices(): HasMany
    {
        return $this->hasMany(BookingService::class);
    }

    public function servicesTotal(): string
    {
        $total = $this->bookingServices()->get()
            ->sum(fn ($item) => $item->quantity * $item->unit_price);

        return number_format($total, 3, '.', '');
    }

    public function scanSessions(): HasMany
    {
        return $this->hasMany(ScanSession::class);
    }

    public function inventoryItems(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }
}
