<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PromoEvent;
use App\Services\PromoAiWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PromoEventController extends Controller
{
    /**
     * Bantu admin membuat copywriting promo dengan AI.
     * Endpoint ini hanya mengisi field di form, tidak menyimpan data.
     */
    public function generateDescription(Request $request, PromoAiWriter $writer)
    {
        $data = $request->validate([
            'title' => 'nullable|string|max:255',
            'brief' => 'nullable|string|max:500',
            'with_title' => 'nullable|boolean',
        ]);

        try {
            $result = $writer->generate(
                $data['title'] ?? '',
                $data['brief'] ?? null,
                $request->boolean('with_title'),
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => $e instanceof \RuntimeException
                    ? $e->getMessage()
                    : 'Gagal membuat deskripsi AI. Coba lagi.',
            ], 422);
        }

        return response()->json($result);
    }

    public function index(Request $request)
    {
        $query = PromoEvent::query();

        if ($request->has('search') && $request->search != '') {
            $query->where('title', 'like', '%' . $request->search . '%');
        }

        if ($request->has('status') && $request->status != '') {
            $query->where('is_active', $request->status);
        }

        $promos = $query->latest()->paginate(10)->withQueryString();
        
        return view('pages.admin.promo_events.index', compact('promos'));
    }

    public function toggleStatus($hashid)
    {
        $promo_event = PromoEvent::findByHashidOrFail($hashid);
        $promo_event->update(['is_active' => !$promo_event->is_active]);
        return back()->with('success', 'Status promo berhasil diubah.');
    }

    public function create()
    {
        return view('pages.admin.promo_events.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'target_url' => 'nullable|url',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'banner_image' => 'nullable|image|max:2048',
        ]);

        $data = collect($validated)->except('banner_image')->all();
        $data['is_active'] = $request->has('is_active');

        if ($request->hasFile('banner_image')) {
            $data['banner_image'] = $request->file('banner_image')->store('promos', 'public');
        }

        PromoEvent::create($data);

        return redirect()->route('admin.promo_events.index')->with('success', 'Promo event berhasil ditambahkan.');
    }

    public function edit($hashid)
    {
        $promo_event = PromoEvent::findByHashidOrFail($hashid);
        return view('pages.admin.promo_events.edit', compact('promo_event'));
    }

    public function update(Request $request, $hashid)
    {
        $promo_event = PromoEvent::findByHashidOrFail($hashid);
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'target_url' => 'nullable|url',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'banner_image' => 'nullable|image|max:3048',
        ]);

        $data = collect($validated)->except('banner_image')->all();
        $data['is_active'] = $request->has('is_active');

        if ($request->hasFile('banner_image')) {
            if ($promo_event->banner_image) {
                Storage::disk('public')->delete($promo_event->banner_image);
            }
            $data['banner_image'] = $request->file('banner_image')->store('promos', 'public');
        }

        $promo_event->update($data);

        return redirect()->route('admin.promo_events.index')->with('success', 'Promo event berhasil diperbarui.');
    }

    public function destroy($hashid)
    {
        $promo_event = PromoEvent::findByHashidOrFail($hashid);
        if ($promo_event->banner_image) {
            Storage::disk('public')->delete($promo_event->banner_image);
        }
        $promo_event->delete();
        return back()->with('success', 'Promo event berhasil dihapus.');
    }
}
