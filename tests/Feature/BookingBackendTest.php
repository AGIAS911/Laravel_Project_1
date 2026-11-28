<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

use App\Models\VehicleType;
use App\Models\PlatformSetting;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use App\Models\ScanSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;
class BookingBackendTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_payment_page_only_lists_bookings_awaiting_a_deposit(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $pending = Booking::factory()->for($customer, 'customer')->create(['status' => 'pending']);

        $this->actingAs($customer)->get(route('payments.index'))
            ->assertOk()
            ->assertSee('No deposits currently due.')
            ->assertDontSee(route('booking.show', $pending));

        $awaiting = Booking::factory()->for($customer, 'customer')->create([
            'status' => 'awaiting_deposit',
            'deposit_amount' => '4.000',
            'deposit_due_at' => now()->addHour(),
        ]);

        $this->get(route('payments.index'))
            ->assertOk()
            ->assertSee(route('payments.create', ['booking_id' => $awaiting->id]))
            ->assertDontSee(route('booking.show', $pending));
    }

    public function test_driver_dashboard_highlights_the_new_request_count(): void
    {
        $driver = DriverProfile::factory()->create(['status' => 'approved']);
        Booking::factory()->for($driver, 'driver')->create(['status' => 'pending']);

        $this->actingAs($driver->user)->get(route('driver.dashboard'))
            ->assertOk()
            ->assertSee('aria-label="New requests: 1"', false)
            ->assertSee('<span class="badge text-bg-light text-primary ms-1" aria-hidden="true">1</span>', false);
    }

    public function test_draft_booking_stepper_highlights_inventory_until_confirmed(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->for($customer, 'customer')->create(['status' => 'draft']);

        $page = $this->actingAs($customer)->get(route('booking.show', $booking))->assertOk();
        $this->assertMatchesRegularExpression(
            '/<li\b[^>]*class="is-current"[^>]*aria-current="step"[^>]*>\s*<span[^>]*>1<\/span>\s*<a[^>]*>Inventory<\/a>/s',
            $page->getContent(),
        );
        $this->get(route('booking.edit', $booking))->assertOk()
            ->assertSee(route('booking.show', $booking).'#services');

        $this->postJson(route('bookings.inventory.store', $booking), [
            'item_type' => 'sofa', 'quantity' => 1,
        ])->assertCreated();
        $page = $this->get(route('booking.show', $booking))->assertOk();
        $this->assertMatchesRegularExpression(
            '/<li\b[^>]*class="is-current"[^>]*aria-current="step"[^>]*>\s*<span[^>]*>2<\/span>\s*<a[^>]*>Route, time and vehicle type<\/a>/s',
            $page->getContent(),
        );
    }

    public function test_contact_messages_and_platform_settings_are_available_only_to_admins(): void
    {
        $this->from(route('info.contact'))->post(route('info.contact.store'), [
            'name' => 'Test Customer', 'email' => 'customer@example.test',
            'subject' => 'Availability', 'message' => 'Do you serve Amman?',
        ])->assertRedirect(route('info.contact'));
        $customer = User::factory()->create();
        $this->actingAs($customer)->get(route('admin.inbox'))->assertForbidden();
        $this->get(route('notifications.index'))->assertOk();

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->get(route('admin.inbox'))->assertOk()->assertSee('Do you serve Amman?');
        $booking = Booking::factory()->for($customer, 'customer')->create(['created_at' => now()]);
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Pending receipts')
            ->assertSee('Bookings in the last 7 days')
            ->assertSee(now('Asia/Amman')->format('d M Y') . ': 1 bookings')
            ->assertSee('Latest bookings')
            ->assertSee(route('booking.show', $booking));
        $this->get(route('admin.reports'))->assertOk()->assertSee('Approved deposits');
        $pending = DriverProfile::factory()->create(['status' => 'pending']);
        $this->get(route('admin.driver-approvals', ['status' => 'pending']))
            ->assertOk()->assertSee($pending->user->name)->assertSee('Reject driver');
        $this->get(route('admin.driver-approvals', ['status' => 'approved']))
            ->assertOk()->assertDontSee($pending->user->name);
        $this->get(route('admin.reports.export'))->assertDownload('moveit-commissions.csv');

        $type = \App\Models\VehicleType::factory()->create(['is_active' => true]);
        $this->patch(route('admin.vehicle-types.status', $type), ['is_active' => 0])->assertRedirect();
        $this->assertFalse((bool) $type->refresh()->is_active);
        foreach ([
            'admin.users.index', 'admin.driver-approvals', 'vehicle-types.index', 'vehicles.index',
            'services.index', 'booking.index', 'admin.payments.index', 'admin.driver-reviews.index',
            'admin.reports', 'admin.settings', 'admin.inbox', 'notifications.index',
        ] as $screen) {
            $this->get(route($screen))->assertOk()
                ->assertSee('id="admin-sidebar"', false)
                ->assertSee('class="admin-topbar"', false);
        }
        $this->get(route('admin.pricing-rules.index'))->assertOk()->assertSee('New pricing rule');
        $this->from(route('admin.settings'))->put(route('admin.settings.update'), [
            'deposit_percent' => '20', 'commission_percent' => '10', 'deposit_minutes' => '30',
            'clik_name' => 'Test Beneficiary', 'clik_id' => 'TEST',
        ])->assertRedirect(route('admin.settings'))->assertSessionHasNoErrors();
        $this->get(route('admin.settings'))->assertOk()->assertSee('Test Beneficiary');
        $this->assertSame('TEST', \App\Models\PlatformSetting::values()['clik_id']);
    }

    public function test_admin_booking_activity_counts_bookings_by_amman_day(): void
    {
        $today = now('Asia/Amman')->startOfDay();
        $firstDay = $today->copy()->subDays(6)->utc();
        $todayStart = $today->copy()->utc();
        $tomorrow = $today->copy()->addDay()->utc();

        foreach ([$firstDay->copy()->subSecond(), $firstDay, $todayStart->copy()->subSecond(), $todayStart, $tomorrow] as $createdAt) {
            Booking::factory()->create(['created_at' => $createdAt]);
        }

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas('activity', fn ($activity) => $activity->pluck('count')->all() === [1, 0, 0, 0, 0, 1, 1]);
    }

    public function test_expiry_releases_only_holds_without_a_pending_receipt(): void
    {
        [$expired, $underReview] = Booking::factory()->count(2)->create([
            'status' => 'awaiting_deposit', 'deposit_due_at' => now()->subMinute(),
        ]);
        $overdueProof = $underReview->payments()->create([
            'purpose' => 'deposit', 'amount' => '10.000',
            'receipt_image' => 'receipts/pending.jpg', 'status' => 'pending',
        ]);

        $this->artisan('bookings:expire-deposits')->assertSuccessful();
        $this->assertSame('cancelled', $expired->refresh()->status);
        $this->assertSame('awaiting_deposit', $underReview->refresh()->status);
        $this->assertSame(1, $expired->customer->notifications()->count());

        $onTime = Booking::factory()->create(['status' => 'awaiting_deposit', 'deposit_due_at' => now()->addHour()]);
        $onTimeProof = $onTime->payments()->create([
            'purpose' => 'deposit', 'amount' => '10.000',
            'receipt_image' => 'receipts/new.jpg', 'status' => 'pending',
        ]);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.payments.index', ['overdue' => 1]))->assertOk()
            ->assertSee('Show all under review')
            ->assertSee(route('admin.payments.show', $overdueProof))
            ->assertDontSee(route('admin.payments.show', $onTimeProof));
    }

    public function test_admin_pricing_rules_reject_overlapping_windows(): void
    {
        $rule = [
            'name' => 'Morning', 'day_of_week' => null, 'start_time' => '08:00',
            'end_time' => '10:00', 'multiplier' => '1.250', 'is_active' => true,
        ];
        $this->actingAs(User::factory()->create())
            ->postJson(route('admin.pricing-rules.store'), $rule)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson(route('admin.pricing-rules.store'), $rule)->assertCreated();
        $this->postJson(route('admin.pricing-rules.store'), array_replace($rule, [
            'day_of_week' => 1, 'start_time' => '09:00',
        ]))->assertUnprocessable();
        $this->postJson(route('admin.pricing-rules.store'), array_replace($rule, [
            'day_of_week' => 1, 'start_time' => '10:00', 'end_time' => '12:00',
        ]))->assertCreated();
    }

    public function test_booking_cannot_skip_payment_or_double_book_a_driver(): void
    {
        config([
            'booking.osrm_base_url' => 'https://router.project-osrm.org',
            'booking.deposit_percent' => '20',
            'booking.commission_percent' => '10',
            'booking.deposit_minutes' => '30',
            'payments.clik_name' => 'Test Beneficiary',
            'payments.clik_id' => 'TEST',
        ]);
        Http::fake(['router.project-osrm.org/*' => Http::response(['code' => 'Ok', 'routes' => [['distance' => 2500]]])]);
        $customer = User::factory()->create();
        $driver = DriverProfile::factory()->create();
        $vehicle = Vehicle::factory()->for($driver, 'driver')->create([
            'status' => 'active', 'base_price' => '12.000', 'price_per_km' => '2.000',
        ]);
        $vehicle->vehicleType->update(['is_active' => true]);
        $booking = Booking::factory()->for($customer, 'customer')->for($vehicle)->create([
            'driver_id' => null, 'status' => 'draft',
            'pickup_latitude' => 31, 'pickup_longitude' => 35,
            'destination_latitude' => 32, 'destination_longitude' => 35,
            'scheduled_start_at' => now()->addDay(),
            'scheduled_end_at' => now()->addDay()->addHour(),
        ]);
        $transport = Service::factory()->create(['type' => 'transport', 'is_active' => true, 'unit' => 'fixed']);
        $booking->bookingServices()->create([
            'service_id' => $transport->id, 'service_name' => $transport->name,
            'unit' => 'fixed', 'quantity' => 1, 'unit_price' => '3.000',
        ]);
        $window = ['start' => $booking->scheduled_start_at->toISOString()];

        $this->actingAs($customer)->postJson(route('bookings.inventory.store', $booking), [
            'item_type' => 'sofa', 'quantity' => 1,
        ])->assertCreated();
        $this->get(route('booking.show', $booking))->assertOk()->assertSee('data-workflow-form="quote"', false)->assertDontSee('Calculate quote');
        $this->postJson(route('bookings.quote', $booking))
            ->assertOk()->assertJsonPath('status', 'draft')->assertJsonPath('total_price', '20.000');
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_contains($request->url(), '/route/v1/driving/35.0000000,31.0000000;35.0000000,32.0000000'));
        $this->postJson(route('bookings.submit', $booking), ['expected_total' => '19.000'])->assertConflict();
        $this->getJson(route('bookings.vehicles', $window))->assertOk()->assertExactJson(['available' => true]);
        $this->postJson(route('bookings.submit', $booking))
            ->assertOk()->assertJsonPath('status', 'awaiting_deposit')->assertJsonPath('total_price', '20.000');
        $this->actingAs($driver->user)->patchJson(route('driver.bookings.accept', $booking))->assertNotFound();
        $this->get(route('driver.bookings.index', ['view' => 'requests']), ['Accept' => 'text/html'])
            ->assertOk()->assertSee('New requests')->assertDontSee(route('booking.show', $booking));

        $this->actingAs($customer)->get(route('booking.index', ['status' => 'awaiting_deposit', 'q' => $booking->id]))
            ->assertOk()->assertSee('My bookings')->assertSee(route('booking.show', $booking));
        $this->get(route('booking.index', ['status' => 'draft', 'q' => $booking->id]))
            ->assertOk()->assertDontSee(route('booking.show', $booking));
        $this->get(route('booking.create'))->assertOk()->assertSee('How would you like to move?');
        $this->get(route('payments.index'))->assertOk()->assertSee('Payment proof history');

        $this->actingAs($customer)->get(route('booking.show', $booking))
            ->assertOk()->assertSee(route('payments.create', ['booking_id' => $booking->id]));
        $this->get(route('payments.create', ['booking_id' => $booking->id]))
            ->assertOk()->assertSee('Transfer via CliQ')->assertSee('Copy alias')
            ->assertSee('Upload receipt')->assertSee(route('payments.store'));

        config(['payments.clik_id' => null]);
        $this->get(route('payments.create', ['booking_id' => $booking->id]))
            ->assertOk()->assertSee('CliQ is temporarily unavailable')->assertDontSee('Submit receipt');
        config(['payments.clik_id' => 'TEST']);


        Storage::fake('local');
        $receipt = new UploadedFile(base_path('ai-service/chair.jpg'), 'receipt.jpg', 'image/jpeg', null, true);
        $this->actingAs($customer)->post(route('payments.store'), [
            'booking_id' => $booking->id, 'amount' => '4.000',
            'transfer_reference' => 'Test-123', 'receipt_image' => $receipt,
        ])->assertRedirect(route('payments.index'))->assertSessionHasNoErrors();
        $this->assertSame('awaiting_deposit', $booking->refresh()->status);
        $this->assertTrue(Payment::referenceInUse('test-123'));
        $payment = $booking->payments()->firstOrFail();
        Storage::disk('local')->assertExists($payment->receipt_image);
        $receiptUrl = route('payments.receipt', $payment);
        $this->get($receiptUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs(User::factory()->create())->get($receiptUrl)->assertNotFound();
        $this->actingAs($customer);
        $this->get(route('booking.show', $booking))->assertOk()
            ->assertSee('Receipt under review')->assertSee('View payment status')
            ->assertDontSee('Confirm cancellation');
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.payments.show', $payment))->assertOk()
            ->assertSee('Receipt image')->assertSee('Transfer details')->assertSee('Verified amount')
            ->assertSee($receiptUrl);
        $this->get($receiptUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get(route('admin.payments.index', ['q' => 'Test-123']))
            ->assertOk()->assertSee('Under review (1)')->assertSee(route('admin.payments.show', $payment));
        $this->get(route('admin.payments.index', ['q' => 'no-matching-reference']))
            ->assertOk()->assertSee('No proofs match this search.');
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.payments.approve', $payment), ['amount' => '4.000'])
            ->assertRedirect(route('admin.payments.index'))->assertSessionHasNoErrors();
        $this->postJson(route('admin.payments.approve', $payment), ['amount' => '4.000'])
            ->assertUnprocessable();
        $this->assertSame('pending', $booking->refresh()->status);
        $this->assertEquals($vehicle->id, $booking->vehicle_id);

        $other = Booking::factory()->for($vehicle)->create([
            'driver_id' => $driver->id, 'status' => 'pending', 'deposit_amount' => '4.000',
            'scheduled_start_at' => $booking->scheduled_start_at, 'scheduled_end_at' => $booking->scheduled_end_at,
        ]);
        $this->actingAs($driver->user)->patchJson(route('driver.bookings.start', $booking))->assertConflict();
        $this->patchJson(route('driver.bookings.complete', $booking))->assertConflict();
        $this->patchJson(route('driver.bookings.accept', $other))->assertConflict();

        $this->patchJson(route('driver.bookings.accept', $booking))->assertOk()->assertJsonPath('status', 'confirmed');
        $this->get(route('driver.schedule'))->assertOk()->assertSee(route('booking.show', $booking));
        $this->patchJson(route('driver.bookings.start', $booking))->assertOk();
        $this->patchJson(route('driver.bookings.complete', $booking))->assertOk()
            ->assertJsonPath('status', 'completed');
    }

    public function test_driver_accepting_an_unpaid_booking_sets_the_deposit_deadline(): void
    {
        $this->freezeTime();
        config(['booking.deposit_minutes' => 30]);
        $vehicle = Vehicle::factory()->for(VehicleType::factory()->state(['is_active' => true]))
            ->create(['status' => 'active']);
        $start = now()->addMinutes(15)->startOfSecond();
        $booking = Booking::factory()->for($vehicle)->for($vehicle->driver, 'driver')->create([
            'status' => 'pending',
            'deposit_amount' => '4.000',
            'scheduled_start_at' => $start,
            'scheduled_end_at' => Booking::slotEnd($start),
        ]);

        $this->actingAs($booking->customer)->patchJson(route('driver.bookings.accept', $booking))
            ->assertForbidden();
        $this->actingAs($vehicle->driver->user)->patchJson(route('driver.bookings.accept', $booking))
            ->assertOk()
            ->assertJsonPath('status', 'awaiting_deposit');

        $this->assertTrue($booking->refresh()->deposit_due_at->equalTo($start));
    }

    public function test_scanner_pairing_is_single_use_and_close_revokes_device(): void
    {
        config(['scanner.base_url' => 'https://scanner.example.test']);
        $customer = User::factory()->create();
        $booking = Booking::factory()->for($customer, 'customer')->create(['status' => 'draft']);
        $this->actingAs($customer)->get(route('scan-sessions.workspace', $booking))
            ->assertOk()->assertSee('Generate QR code')->assertDontSee('name="room_name"', false);
        $session = $this->postJson(route('scan-sessions.store', $booking))
            ->assertCreated()->assertJsonPath('room_name', 'Furniture scan')->json();
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $session['qr_code']);
        $token = substr(parse_url($session['scan_url'], PHP_URL_FRAGMENT), 6);
        $device = $this->postJson('/api/scanner/pair', ['pairing_token' => $token])->assertOk()->json('device_token');
        $this->postJson('/api/scanner/pair', ['pairing_token' => $token])->assertNotFound();
        $items = ['items' => [['item_type' => 'sofa', 'quantity' => 1]]];
        $this->putJson('/api/scanner/inventory', $items)->assertUnauthorized();
        $this->withToken($device);
        for ($frame = 0; $frame < 120; $frame++) {
            $this->getJson('/api/scanner/device')->assertNoContent();
        }
        $this->putJson('/api/scanner/inventory', $items)->assertNoContent();
        $this->putJson('/api/scanner/inventory', ['items' => [['item_type' => 'chair', 'quantity' => 1]]])->assertNoContent();
        $this->assertDatabaseHas('inventory_items', ['booking_id' => $booking->id, 'item_type' => 'sofa', 'status' => 'suggested']);
        $this->get(route('scan-sessions.inventory', ['booking' => $booking, 'scan_only' => 1]))
            ->assertOk()->assertSee('2 suggested')->assertSee('chair')->assertSee('sofa');
        $item = $booking->inventoryItems()->firstOrFail();
        $this->assertSame('suggested', $item->status);
        $this->putJson(route('bookings.inventory.update', [$booking, $item]), [
            'item_type' => 'sofa', 'quantity' => 2,
        ])->assertOk()->assertJsonPath('status', 'confirmed');
        $this->putJson('/api/scanner/inventory', $items)->assertNoContent();
        $this->assertSame(2, $item->refresh()->quantity);

        $scannable = collect(config('inventory.items'))->filter(fn ($entry) => isset($entry['model_class']))->keys();
        $allDetected = $scannable->map(fn ($type) => ['item_type' => $type, 'quantity' => 1])->all();
        $this->putJson('/api/scanner/inventory', ['items' => $allDetected])->assertNoContent();
        $this->assertDatabaseHas('inventory_items', [
            'booking_id' => $booking->id, 'item_type' => 'teddy bear', 'source' => 'ai', 'status' => 'suggested',
        ]);
        $this->get(route('scan-sessions.inventory', ['booking' => $booking, 'scan_only' => 1]))
            ->assertOk()->assertSee('value="teddy bear" selected', false)->assertSee('Teddy bear');
        $this->get(route('booking.show', $booking))->assertOk()->assertSee('More household items')->assertSee('value="toaster"', false);
        $this->postJson(route('bookings.inventory.store', $booking), ['item_type' => 'vase', 'quantity' => 2])
            ->assertCreated()->assertJsonPath('item_type', 'vase')->assertJsonPath('source', 'manual');

        $this->deleteJson(route('scan-sessions.close', [$booking, $session['scan_session_id']]))->assertNoContent();
        $this->getJson('/api/scanner/device')->assertUnauthorized();

        $direct = $this->postJson(route('scan-sessions.store', $booking), [
            'direct' => true,
        ])->assertCreated()->assertJsonPath('qr_code', null)->json();
        parse_str(parse_url($direct['scan_url'], PHP_URL_FRAGMENT), $fragment);
        $this->assertSame((string) $booking->id, $fragment['booking']);
        $this->postJson('/api/scanner/pair', ['pairing_token' => $fragment['token']])->assertOk();
    }

    public function test_commission_report_export_respects_booking_search(): void
    {
        $included = Booking::factory()->create([
            'status' => 'completed', 'total_price' => '100.000', 'commission_rate' => '10.00', 'commission_amount' => '10.000',
        ]);
        $excluded = Booking::factory()->create([
            'status' => 'completed', 'total_price' => '200.000', 'commission_amount' => '20.000',
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $query = ['q' => $included->id];
        $this->get(route('admin.reports', $query))->assertOk()
            ->assertSee(route('booking.show', $included))
            ->assertDontSee(route('booking.show', $excluded))
            ->assertSee('10.00%')->assertSee(route('admin.reports.export', $query));

        $csv = $this->get(route('admin.reports.export', $query))
            ->assertDownload('moveit-commissions.csv')->streamedContent();
        $this->assertStringContainsString($included->id.',100.000,10.000', $csv);
        $this->assertStringNotContainsString($excluded->id.',200.000,20.000', $csv);
    }

    public function test_customer_pages_share_workspace_and_draft_opens_at_inventory(): void
    {
        $customer = User::factory()->create();
        $this->actingAs($customer);

        foreach (['home', 'booking.index', 'booking.create', 'payments.index', 'notifications.index', 'profile.edit'] as $page) {
            $this->get(route($page))->assertOk()
                ->assertSee('Customer workspace')->assertSee('Customer account')
                ->assertSee('id="customer-menu"', false)->assertDontSee('id="admin-sidebar"', false);
        }

        $this->post(route('booking.store'))->assertRedirect();
        $draft = $customer->bookings()->sole();
        $page = $this->get(route('booking.show', $draft))->assertOk()->assertSee('Furniture inventory')->assertSee('Confirm furniture')->assertSee('Draft checklist');
        $page->assertSee(route('scan-sessions.workspace', $draft));
        $this->assertSame(1, substr_count($page->getContent(), 'id="inventory"'));
        $edit = route('booking.edit', $draft);
        $this->get($edit)->assertOk()->assertSee('Preferred type')->assertSee('Save draft');
        $this->from($edit)->put(route('booking.update', $draft), ['pickup_latitude' => '999'])
            ->assertRedirect($edit)->assertSessionHasErrors('pickup_latitude');
        $this->get($edit)->assertOk()->assertSee('pickup_latitude-error');
        $this->put(route('booking.update', $draft), [
            'pickup_latitude' => '31.9500000', 'pickup_longitude' => '35.9100000',
            'notes' => 'Use the side entrance.',
        ])->assertRedirect(route('booking.show', $draft))->assertSessionHasNoErrors();
        $this->assertSame('Use the side entrance.', $draft->refresh()->notes);

        $moveDate = now('Asia/Amman')->addDay()->toDateString();
        $this->put(route('booking.update', $draft), [
            'scheduled_start_at' => $moveDate.'T10:00',

        ])->assertRedirect(route('booking.show', $draft))->assertSessionHasNoErrors();
        $this->assertSame($moveDate.' 07:00', $draft->refresh()->scheduled_start_at->utc()->format('Y-m-d H:i'));
        $this->assertSame($moveDate.' 09:00', $draft->scheduled_end_at->utc()->format('Y-m-d H:i'));
        $this->get($edit)->assertOk()->assertSee($moveDate.'T10:00:00')
            ->assertDontSee('name="scheduled_end_at"', false);
        $this->get(route('booking.show', $draft))->assertOk()->assertSee('10:00');
    }

    public function test_inventory_tiles_create_a_draft_and_phone_scan_can_open(): void
    {
        Storage::fake('local');
        $customer = User::factory()->create();
        $this->actingAs($customer)->get(route('booking.create'))->assertOk()
            ->assertSee('Choose a vehicle size')->assertSee('Add furniture manually')->assertSee('Scan with your phone');

        $this->post(route('bookings.inventory.start'), [
            'item_type' => 'mirror', 'quantity' => 2, 'notes' => 'Handle with care',
            'image' => new UploadedFile(base_path('ai-service/chair.jpg'), 'inventory.jpg', 'image/jpeg', null, true),
        ])->assertRedirect();
        $draft = $customer->bookings()->sole();
        $item = $draft->inventoryItems()->sole();
        $this->assertSame('mirror', $item->item_type);
        $this->assertEquals(2, $item->quantity);
        Storage::disk('local')->assertExists($item->image);

        $response = $this->post(route('booking.store'), ['open_phone_scan' => 1]);
        $scanDraft = $customer->bookings()->latest('id')->firstOrFail();
        $response->assertRedirect(route('scan-sessions.workspace', $scanDraft));
        $this->get(route('scan-sessions.workspace', $scanDraft))->assertOk()
            ->assertSee('Use your phone camera')->assertSee('Detected items')
            ->assertSee('Continue to locations and schedule')
            ->assertSee(route('booking.edit', $scanDraft))
            ->assertDontSee('scan-demo-video')
            ->assertSee(route('scan-sessions.store', $scanDraft, false));
        $this->get(route('booking.edit', $scanDraft))->assertOk();

        $scanDraft->inventoryItems()->create([
            'source' => 'ai', 'status' => 'suggested', 'item_type' => 'sofa', 'quantity' => 2,
        ]);
        $this->get(route('scan-sessions.workspace', $scanDraft))->assertOk()
            ->assertSee('Suggested')->assertSee('Confirm');
        $this->actingAs(User::factory()->create())
            ->get(route('scan-sessions.workspace', $scanDraft))->assertNotFound();
    }
}
