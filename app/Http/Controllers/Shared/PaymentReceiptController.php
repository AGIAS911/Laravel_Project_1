<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PaymentReceiptController extends Controller
{
    /**
     * Stream the receipt image to its owner or an admin only.
     */
    public function show(Request $request, string $id)
    {
        $payment = Payment::with('booking')->findOrFail($id);
        $user = $request->user();

        abort_unless($user->role === 'admin' || $payment->booking->customer_id === $user->id, 404);
        abort_unless(Storage::disk('local')->exists($payment->receipt_image), 404);

        return Storage::disk('local')->response($payment->receipt_image);
    }
}
