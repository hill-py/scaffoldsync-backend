<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Jadwal;
use App\Models\Pesanan;
use App\Models\SuratJalan;
use App\Services\ConflictValidationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class JadwalController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Jadwal::with(['pesanan.pelanggan', 'pesanan.proyek', 'mandor', 'suratJalan']);

        // Jika login sebagai mandor, tampilkan hanya tugasnya sendiri
        if ($user->role === 'mandor') {
            $query->where('id_mandor', $user->id_user);
        }

        if ($request->has('tgl_jadwal')) {
            $query->whereDate('tgl_jadwal', $request->tgl_jadwal);
        }

        return response()->json([
            'data' => $query->latest()->get(),
        ]);
    }

    public function store(Request $request, ConflictValidationService $validationService)
    {
        $validated = $request->validate([
            'id_pesanan' => 'required|exists:pesanan,id_pesanan',
            'id_mandor' => 'required|exists:users,id_user',
            'jenis' => 'required|in:pengiriman,pengambilan',
            'tgl_jadwal' => 'required|date',
            'catatan' => 'nullable|string',
        ]);

        $pesanan = Pesanan::findOrFail($validated['id_pesanan']);

        $allowedStatuses = $validated['jenis'] === 'pengambilan' ? ['diterima', 'dikirim', 'berjalan'] : ['disetujui', 'diproses'];
        if (! in_array($pesanan->status, $allowedStatuses)) {
            return response()->json([
                'message' => 'Jadwal hanya bisa dibuat untuk pesanan yang sudah disetujui.',
            ], 422);
        }

        // Validasi Rentang Periode Sewa Pesanan
        $tglJadwal = \Carbon\Carbon::parse($validated["tgl_jadwal"])->toDateString();
        $mulaiSewa = \Carbon\Carbon::parse($pesanan->tgl_mulai_sewa)->toDateString();
        $selesaiSewa = \Carbon\Carbon::parse($pesanan->tgl_selesai_sewa)->toDateString();

        if ($tglJadwal < $mulaiSewa || $tglJadwal > $selesaiSewa) {
            return response()->json([
                "message" => "Tanggal jadwal ({$tglJadwal}) di luar rentang periode sewa pesanan ({$mulaiSewa} s.d. {$selesaiSewa}).",
            ], 422);
        }

        // 0. Validasi Bentrok Ketersediaan Stok pada Tanggal Jadwal
        if ($validated['jenis'] === 'pengiriman') {
            $pesanan->load('detailPesanan.barang');
            foreach ($pesanan->detailPesanan as $det) {
                $chkStok = $validationService->checkStockAvailability($det->id_barang, $det->jumlah, $validated['tgl_jadwal'], $validated['tgl_jadwal'], $pesanan->id_pesanan);
                if (! $chkStok['is_available']) {
                    return response()->json(['message' => $chkStok['message']], 422);
                }
            }
        }

        // 1. Validasi Bentrok Penugasan Mandor
        $checkMandor = $validationService->checkMandorAvailability(
            $validated['id_mandor'],
            $validated['tgl_jadwal']
        );

        if (! $checkMandor['is_available']) {
            return response()->json([
                'message' => 'Gagal membuat jadwal: Mandor bentrok.',
                'detail' => $checkMandor['message'],
            ], 422);
        }

        // 2. Simpan Jadwal & Auto-Generate Surat Jalan
        DB::beginTransaction();
        try {
            $jadwal = Jadwal::create([
                'id_pesanan' => $validated['id_pesanan'],
                'id_mandor' => $validated['id_mandor'],
                'jenis' => $validated['jenis'],
                'tgl_jadwal' => $validated['tgl_jadwal'],
                'status' => 'terjadwal',
                'catatan' => $validated['catatan'] ?? null,
            ]);

            // Update status pesanan
            $pesanan->update(['status' => 'dijadwalkan']);

            // Terbitkan Surat Jalan
            $noSuratJalan = 'SJ-' . date('Ymd') . '-' . strtoupper(Str::random(4));
            $suratJalan = SuratJalan::create([
                'no_dokumen' => $noSuratJalan,
                'id_jadwal' => $jadwal->id_jadwal,
                'tgl_terbit' => now(),
            ]);

            DB::commit();

            return response()->json([
                'message' => 'Jadwal penugasan mandor dan Surat Jalan berhasil dibuat',
                'data' => $jadwal->load(['mandor', 'suratJalan', 'pesanan']),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Terjadi kesalahan sistem saat membuat jadwal.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status' => 'required|in:terjadwal,dalam_perjalanan,terkirim,selesai,gagal,dijadwalkan_ulang,dibatalkan',
            'catatan' => 'nullable|string',
            'penerima_lapangan' => 'nullable|string|max:255',
            'foto_bukti' => 'nullable|file|image|max:5120',
        ]);

        $jadwal = Jadwal::with('pesanan.detailPesanan.barang')->findOrFail($id);

        $updateData = [
            'status' => $validated['status'],
        ];

        $catatanParts = [];
        if (!empty($validated['penerima_lapangan'])) {
            $catatanParts[] = "Penerima: {$validated['penerima_lapangan']}";
        }
        if ($request->hasFile('foto_bukti')) {
            $storedPath = $request->file('foto_bukti')->store('serah-terima', 'public');
            $catatanParts[] = "Bukti Foto: {$storedPath}";
        }
        if (!empty($validated['catatan'])) {
            $catatanParts[] = $validated['catatan'];
        }
        if (!empty($catatanParts)) {
            $updateData['catatan'] = implode(' | ', $catatanParts);
        }

        $jadwal->update($updateData);

        if ($validated['status'] === 'dibatalkan' && $jadwal->pesanan && $jadwal->pesanan->status === 'dijadwalkan') {
            $jadwal->pesanan->update(['status' => 'diproses']);
        }

        // Jika pengiriman barang selesai, ubah status pesanan menjadi berjalan & update stok terpakai
        if ($validated['status'] === 'selesai') {
            if ($jadwal->jenis === 'pengiriman' && $jadwal->pesanan) {
                $jadwal->pesanan->update(['status' => 'berjalan']);

                // Pindahkan stok dari tersedia ke disewa
                foreach ($jadwal->pesanan->detailPesanan as $detail) {
                    $barang = $detail->barang;
                    $barang->decrement('stok_tersedia', $detail->jumlah);
                    $barang->increment('stok_disewa', $detail->jumlah);
                }
            }
        }

        return response()->json([
            'message' => 'Status jadwal berhasil diperbarui',
            'data' => $jadwal,
        ]);
    }

    public function reschedule(Request $request, $id, ConflictValidationService $validationService)
    {
        $validated = $request->validate([
            'tgl_jadwal' => 'required|date',
            'id_mandor' => 'required|exists:users,id_user',
            'catatan' => 'nullable|string',
        ]);

        $jadwal = Jadwal::with('pesanan.detailPesanan.barang')->findOrFail($id);

        if ($jadwal->status !== 'gagal') {
            return response()->json([
                'message' => 'Penjadwalan ulang hanya dapat dilakukan pada jadwal yang berstatus gagal.',
            ], 422);
        }

        $pesanan = $jadwal->pesanan;
        if (! $pesanan) {
            return response()->json([
                'message' => 'Data pesanan terkait jadwal tidak ditemukan.',
            ], 422);
        }

        $tglJadwal = \Carbon\Carbon::parse($validated['tgl_jadwal'])->toDateString();
        $mulaiSewa = \Carbon\Carbon::parse($pesanan->tgl_mulai_sewa)->toDateString();
        $selesaiSewa = \Carbon\Carbon::parse($pesanan->tgl_selesai_sewa)->toDateString();

        if ($tglJadwal < $mulaiSewa || $tglJadwal > $selesaiSewa) {
            return response()->json([
                'message' => "Tanggal jadwal ({$tglJadwal}) di luar rentang periode sewa pesanan ({$mulaiSewa} s.d. {$selesaiSewa}).",
            ], 422);
        }

        if ($jadwal->jenis === 'pengiriman') {
            foreach ($pesanan->detailPesanan as $det) {
                $chkStok = $validationService->checkStockAvailability(
                    $det->id_barang,
                    $det->jumlah,
                    $tglJadwal,
                    $tglJadwal,
                    $pesanan->id_pesanan
                );
                if (! $chkStok['is_available']) {
                    return response()->json(['message' => $chkStok['message']], 422);
                }
            }
        }

        $checkMandor = $validationService->checkMandorAvailability(
            $validated['id_mandor'],
            $tglJadwal
        );

        if (! $checkMandor['is_available']) {
            return response()->json([
                'message' => 'Gagal menjadwalkan ulang: Mandor bentrok.',
                'detail' => $checkMandor['message'],
            ], 422);
        }

        DB::beginTransaction();
        try {
            $jadwal->update([
                'tgl_jadwal' => $tglJadwal,
                'id_mandor' => $validated['id_mandor'],
                'status' => 'dijadwalkan_ulang',
                'catatan' => $validated['catatan'] ?? $jadwal->catatan,
            ]);

            if (in_array($pesanan->status, ['disetujui', 'diproses'])) {
                $pesanan->update(['status' => 'dijadwalkan']);
            }

            DB::commit();

            return response()->json([
                'message' => 'Jadwal berhasil dijadwalkan ulang.',
                'data' => $jadwal->load(['mandor', 'suratJalan', 'pesanan']),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Terjadi kesalahan saat menjadwalkan ulang jadwal.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

}
