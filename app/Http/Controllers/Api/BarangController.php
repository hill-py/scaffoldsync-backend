<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Barang;
use App\Services\ConflictValidationService;
use App\Services\SecureUploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class BarangController extends Controller
{
    public function index(Request $request)
    {
        $query = Barang::query();

        if ($request->filled('kategori')) {
            $query->where('kategori', $request->kategori);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('nama_barang', 'like', "%{$search}%")
                  ->orWhere('kode_barang', 'like', "%{$search}%");
            });
        }

        $items = $query->get();
        if ($request->filled('tgl_mulai_sewa') && $request->filled('tgl_selesai_sewa')) {
            $svc = app(ConflictValidationService::class);
            $items->transform(function ($b) use ($request, $svc) {
                $chk = $svc->checkStockAvailability($b->id_barang, 1, $request->tgl_mulai_sewa, $request->tgl_selesai_sewa);
                $b->stok_tersedia = max(0, (int) ($chk['stok_tersedia'] ?? $b->stok_tersedia));
                return $b;
            });
        }
        return response()->json(['data' => $items]);
    }

    public function store(Request $request, SecureUploadService $uploader)
    {
        $validated = $request->validate([
            'kode_barang' => 'required|string|max:30|unique:barang,kode_barang',
            'nama_barang' => 'required|string|max:100',
            'kategori' => 'required|in:scaffolding,jackbase,clamp',
            'harga_sewa_per_hari' => 'required|numeric|min:0',
            'harga_ganti' => 'required|numeric|min:0',
            'stok_total' => 'required|integer|min:0',
            // =========================================================================
            // [UPLOAD-1 & UPLOAD-2] VALIDASI TIPE MIME, BATAS 2MB (2048 KB) & UUID
            // Logika: Menolak file berbahaya (.php/.exe) & mencegah serangan DoS storage.
            // =========================================================================
            'gambar' => 'nullable|file|max:2048',
        ]);

        if ($request->hasFile('gambar')) {
            $validated['gambar'] = $uploader->upload(
                $request->file('gambar'),
                'products',
                ['image/jpeg', 'image/png']
            );
        }

        $validated['stok_tersedia'] = $validated['stok_total'];
        $validated['stok_disewa'] = 0;
        $validated['stok_rusak'] = 0;

        $barang = Barang::create($validated);

        return response()->json([
            'message' => 'Barang berhasil ditambahkan',
            'data' => $barang,
        ], 201);
    }

    public function show($id)
    {
        return response()->json(['data' => Barang::findOrFail($id)]);
    }

    public function update(Request $request, $id, SecureUploadService $uploader)
    {
        $barang = Barang::findOrFail($id);

        $validated = $request->validate([
            'kode_barang' => [
                'required',
                'string',
                'max:30',
                Rule::unique('barang', 'kode_barang')->ignore($id, 'id_barang'),
            ],
            'nama_barang' => 'required|string|max:100',
            'kategori' => 'required|in:scaffolding,jackbase,clamp',
            'harga_sewa_per_hari' => 'required|numeric|min:0',
            'harga_ganti' => 'required|numeric|min:0',
            'stok_total' => 'required|integer|min:0',
            'gambar' => 'nullable|file|max:2048',
        ]);

        if ($request->hasFile('gambar')) {
            if ($barang->gambar) {
                Storage::disk('public')->delete($barang->gambar);
            }
            $validated['gambar'] = $uploader->upload(
                $request->file('gambar'),
                'products',
                ['image/jpeg', 'image/png']
            );
        }

        $selisihStok = $validated['stok_total'] - $barang->stok_total;
        $validated['stok_tersedia'] = max(0, $barang->stok_tersedia + $selisihStok);

        $barang->update($validated);

        return response()->json([
            'message' => 'Data barang berhasil diperbarui',
            'data' => $barang,
        ]);
    }

    public function toggleStatus($id) { $b = Barang::findOrFail($id); $b->status_aktif = $b->status_aktif ? 0 : 1; $b->save(); return response()->json(["message" => "Status barang diperbarui.", "data" => $b]); }

    public function destroy($id)
    {
        $barang = Barang::findOrFail($id);

        if ($barang->stok_disewa > 0) {
            return response()->json([
                'message' => 'Gagal menghapus: Barang sedang dalam status sewa aktif.',
            ], 422);
        }

        if ($barang->gambar) {
            Storage::disk('public')->delete($barang->gambar);
        }

        $barang->delete();

        return response()->json(['message' => 'Barang berhasil dihapus']);
    }

    public function checkAvailability(Request $request, ConflictValidationService $validationService)
    {
        $request->validate([
            'id_barang' => 'required|exists:barang,id_barang',
            'jumlah' => 'required|integer|min:1',
            'tgl_mulai_sewa' => 'required|date',
            'tgl_selesai_sewa' => 'required|date|after_or_equal:tgl_mulai_sewa',
        ]);

        return response()->json($validationService->checkStockAvailability(
            $request->id_barang,
            $request->jumlah,
            $request->tgl_mulai_sewa,
            $request->tgl_selesai_sewa
        ));
    }
}
