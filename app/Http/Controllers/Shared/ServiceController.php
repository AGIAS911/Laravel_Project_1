<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Models\Service;
use Illuminate\Http\Request;

class ServiceController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        if ($user?->role === 'customer') {
            return redirect()->route('home');
        }

        $isAdmin = $user?->role === 'admin';

        if ($user === null) {
            $services = Service::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->paginate(12);

            return view('info.services', compact('services'));
        }

        $services = Service::query()
            ->when(!$isAdmin, fn ($query) => $query->where('is_active', true))
            ->latest()
            ->paginate($isAdmin ? 10 : 12);

        return view('services.index', compact('services'));
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Service $service)
    {
        if ($request->user()?->role === 'customer') {
            return redirect()->route('home');
        }

        abort_unless($service->is_active || $request->user()?->role === 'admin', 404);

        return view('services.show', compact('service'));
    }
}
