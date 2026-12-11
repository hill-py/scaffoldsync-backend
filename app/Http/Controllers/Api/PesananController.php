<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Barang;
use App\Models\DetailPesanan;
use App\Models\Invoice;
use App\Models\Penawaran;
use App\Models\Pesanan;
use App\Services\ConflictValidationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PesananController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Pesanan::with(['pelanggan', 'proyek', 'detailPesanan.barang', 'penawaran', 'invoice.pembayaran', 'jadwal.mandor', 'jadwal.inspeksi.detailInspeksi.barang', 'jadwal.mandor', 'jadwal.inspeksi.detailInspeksi.barang']);

        // =========================================================================
        // [RBAC-4] ISOLASI DATA TINGKAT BARIS (OWNERSHIP SCOPING)
        // Logika: Pelanggan hanya melihat pesanannya sendiri berdasarkan id_pelanggan.
        // =========================================================================
        if ($user->role === 'pelanggan') {
            $query->whereHas('pelanggan', function ($q) use ($user) {
                $q->where('id_user', $user->id_user);
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        return response()->json(['data' => $query->latest()->get()]);
    }

    public function store(Request $request, ConflictValidationService $validationService)
    {
        $validated = $request->validate([
            'id_pelanggan' => 'required|exists:pelanggan,id_pelanggan',
            'id_proyek' => 'required|exists:proyek,id_proyek',
            'tgl_mulai_sewa' => 'required|date|after_or_equal:today',
            'tgl_selesai_sewa' => 'required|date|after_or_equal:tgl_mulai_sewa',
            'items' => 'required|array|min:1',
            'items.*.id_barang' => 'required|exists:barang,id_barang',
            'items.*.jumlah' => 'required|integer|min:1',
        ]);

        foreach ($validated['items'] as $item) {
            $check = $validationService->checkStockAvailability(
                $item['id_barang'],
                $item['jumlah'],
                $validated['tgl_mulai_sewa'],
                $validated['tgl_selesai_sewa']
            );

            if (! $check['is_available']) {
                return response()->json([
                    'message' => 'Gagal membuat pesanan: Stok tidak mencukupi.',
                    'detail' => $check['message'],
                ], 422);
            }
        }

        DB::beginTransaction();
        try {
            $noPesanan = 'ORD-' . strtoupper(Str::random(6)) . '-' . date('Ymd');

            $pesanan = Pesanan::create([
                'no_pesanan' => $noPesanan,
                'id_pelanggan' => $validated['id_pelanggan'],
                'id_proyek' => $validated['id_proyek'],
                'id_admin' => $request->user()->role === 'admin' ? $request->user()->id_user : null,
                'tgl_mulai_sewa' => $validated['tgl_mulai_sewa'],
                'tgl_selesai_sewa' => $validated['tgl_selesai_sewa'],
                'status' => 'menunggu_pembayaran',
            ]);

            $totalSewa = 0;
            $durasiHari = Carbon::parse($validated['tgl_mulai_sewa'])
                ->diffInDays(Carbon::parse($validated['tgl_selesai_sewa'])) + 1;

            foreach ($validated['items'] as $item) {
                $barang = Barang::findOrFail($item['id_barang']);
                $subtotal = $barang->harga_sewa_per_hari * $item['jumlah'] * $durasiHari;

                DetailPesanan::create([
                    'id_pesanan' => $pesanan->id_pesanan,
                    'id_barang' => $item['id_barang'],
                    'jumlah' => $item['jumlah'],
                    'harga_satuan' => $barang->harga_sewa_per_hari,
                    'subtotal' => $subtotal,
                ]);

                $totalSewa += $subtotal;
            }

            // Tetap menerbitkan dokumen Penawaran & Invoice sesuai ERD & BPMN
            Penawaran::create([
                'no_dokumen' => 'PNW-' . date('Ymd') . '-' . random_int(100, 999),
                'id_pesanan' => $pesanan->id_pesanan,
                'tgl_terbit' => now(),
                'total' => $totalSewa,
                'status' => 'disetujui',
                'tgl_persetujuan' => now(),
            ]);

            Invoice::create([
                'no_dokumen' => 'INV-' . date('Ymd') . '-' . strtoupper(Str::random(4)),
                'id_pesanan' => $pesanan->id_pesanan,
                'tgl_terbit' => now(),
                'total_sewa' => $totalSewa,
                'total_klaim' => 0,
                'total_tagihan' => $totalSewa,
                'status' => 'belum_lunas',
                'jatuh_tempo' => now()->addDays(3),
            ]);

            DB::commit();

            return response()->json([
                'message' => 'Pesanan berhasil dibuat. Silakan lanjutkan pembayaran invoice.',
                'data' => $pesanan->load(['detailPesanan.barang', 'penawaran', 'invoice']),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Terjadi kesalahan saat membuat pesanan.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function show($id)
    {
        $pesanan = Pesanan::with([
            'pelanggan',
            'proyek',
            'admin',
            'detailPesanan.barang',
            'penawaran',
            'jadwal.mandor',
            'invoice.pembayaran',
        ])->findOrFail($id);

        return response()->json(['data' => $pesanan]);
    }

    public function approve(Request $request, $id)
    {
        $pesanan = Pesanan::with('penawaran')->findOrFail($id);
        $pesanan->update([
            'status' => 'diproses',
            'id_admin' => $request->user()->id_user,
        ]);

        if ($pesanan->penawaran) {
            $pesanan->penawaran->update([
                'status' => 'disetujui',
                'tgl_persetujuan' => now(),
            ]);
        }

        return response()->json([
            'message' => 'Pesanan disetujui dan siap diproses.',
            'data' => $pesanan,
        ]);
    }

    public function cancel(Request $request, $id)
    {
        $validated = $request->validate([
            'alasan_batal' => 'required|string|min:5|max:500',
        ]);

        $user = $request->user();
        $pesanan = Pesanan::with(['pelanggan', 'invoice.pembayaran'])->findOrFail($id);

        if ($user->role === 'pelanggan' && optional($pesanan->pelanggan)->id_user !== $user->id_user) {
            return response()->json(['message' => 'Anda tidak memiliki akses ke pesanan ini.'], 403);
        }

        $cancellable = ['menunggu_pembayaran', 'menunggu_verifikasi_bayar', 'disetujui', 'diproses', 'dijadwalkan'];
        if (! in_array($pesanan->status, $cancellable, true)) {
            return response()->json([
                'message' => 'Pesanan tidak dapat dibatalkan karena barang sudah dikirim atau sedang berjalan.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $totalTerverifikasi = 0;
            if ($pesanan->invoice) {
                $totalTerverifikasi = $pesanan->invoice->pembayaran()
                    ->where('status', 'terverifikasi')
                    ->sum('jumlah');
            }

            // Batalkan jadwal aktif jika pesanan dibatalkan sebelum dikirim
            $pesanan->jadwal()->whereIn('status', ['terjadwal', 'dijadwalkan_ulang'])->update([
                'status' => 'dibatalkan',
                'catatan' => 'Dibatalkan otomatis karena pelanggan membatalkan pesanan.',
            ]);

            $perluRefund = $totalTerverifikasi > 0;
            $pesanan->update([
                'status' => 'dibatalkan',
                'alasan_batal' => $validated['alasan_batal'],
                'status_refund' => $perluRefund ? 'menunggu_refund' : 'tidak_ada',
                'nominal_refund' => $totalTerverifikasi,
            ]);

            if ($pesanan->invoice) {
                $pesanan->invoice->update([
                    'status' => $perluRefund ? 'menunggu_refund' : 'dibatalkan',
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => $perluRefund
                    ? 'Pesanan dibatalkan. Pengajuan pengembalian dana sebesar Rp' . number_format($totalTerverifikasi, 0, ',', '.') . ' telah diteruskan ke Admin.'
                    : 'Pesanan berhasil dibatalkan.',
                'data' => $pesanan->fresh(['pelanggan', 'proyek', 'detailPesanan.barang', 'penawaran', 'invoice.pembayaran']),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal membatalkan pesanan.'], 500);
        }
    }

    public function completeRefund(Request $request, $id)
    {
        $validated = $request->validate([
            'catatan_refund' => 'required|string|min:3|max:500',
        ]);

        $pesanan = Pesanan::with('invoice')->findOrFail($id);
        if ($pesanan->status !== 'dibatalkan' || $pesanan->status_refund !== 'menunggu_refund') {
            return response()->json(['message' => 'Pesanan ini tidak dalam status menunggu pengembalian dana.'], 422);
        }

        $pesanan->update([
            'status_refund' => 'selesai_refund',
            'catatan_refund' => $validated['catatan_refund'],
        ]);

        if ($pesanan->invoice) {
            $pesanan->invoice->update(['status' => 'dibatalkan']);
        }

        return response()->json([
            'message' => 'Status pengembalian dana berhasil diperbarui menjadi Selesai Dikembalikan.',
            'data' => $pesanan->fresh(),
        ]);
    }

    public function markReceived(Request $request, $id)
    {
        $pesanan = Pesanan::findOrFail($id);
        if (!in_array($pesanan->status, ['dikirim', 'berjalan'])) {
            return response()->json(['message' => 'Pesanan belum berstatus dikirim.'], 422);
        }
        $pesanan->update(['status' => 'diterima']);
        return response()->json(['message' => 'Pesanan telah dikonfirmasi diterima di proyek.', 'data' => $pesanan]);
    }
}