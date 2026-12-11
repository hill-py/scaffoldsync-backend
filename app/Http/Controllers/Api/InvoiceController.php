<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\PaymentSetting;
use App\Models\Pembayaran;
use App\Models\Pesanan;
use App\Services\SecureUploadService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InvoiceController extends Controller
{
    public function paymentSettings()
    {
        return response()->json(['data' => PaymentSetting::first()]);
    }

    public function updatePaymentSettings(Request $request, SecureUploadService $uploader)
    {
        $validated = $request->validate([
            'bank_name' => 'required|string|max:100',
            'account_number' => 'required|string|max:50',
            'account_name' => 'required|string|max:120',
            // =========================================================================
            // [UPLOAD-1 & UPLOAD-2] VALIDASI TIPE MIME, BATAS 2MB (2048 KB) & UUID
            // Logika: Menolak file berbahaya (.php/.exe) & mencegah serangan DoS storage.
            // =========================================================================
            'qris_image' => 'nullable|file|max:2048',
        ]);

        $setting = PaymentSetting::firstOrCreate([]);

        if ($request->hasFile('qris_image')) {
            $validated['qris_image'] = $uploader->upload(
                $request->file('qris_image'),
                'qris',
                ['image/jpeg', 'image/png']
            );
        }

        $setting->update($validated);

        return response()->json([
            'message' => 'Pengaturan pembayaran berhasil diperbarui.',
            'data' => $setting->fresh(),
        ]);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $query = Invoice::with(['pesanan.pelanggan', 'pesanan.proyek', 'pesanan.detailPesanan.barang', 'pesanan.jadwal.inspeksi.detailInspeksi.barang', 'pembayaran']);

        if ($user->role === 'pelanggan') {
            $query->whereHas('pesanan.pelanggan', function ($q) use ($user) {
                $q->where('id_user', $user->id_user);
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        return response()->json(['data' => $query->latest()->get()]);
    }

    public function generate(Request $request)
    {
        $validated = $request->validate([
            'id_pesanan' => 'required|exists:pesanan,id_pesanan',
            'jatuh_tempo_hari' => 'nullable|integer|min:1',
        ]);

        $pesanan = Pesanan::with(['detailPesanan.barang', 'jadwal.inspeksi.detailInspeksi.barang', 'invoice'])
            ->findOrFail($validated['id_pesanan']);

        if ($pesanan->invoice) {
            return response()->json([
                'message' => 'Invoice untuk pesanan ini sudah terbit.',
                'data' => $pesanan->invoice,
            ], 422);
        }

        $durasiHari = Carbon::parse($pesanan->tgl_mulai_sewa)
            ->diffInDays(Carbon::parse($pesanan->tgl_selesai_sewa)) + 1;

        $totalSewa = 0;
        foreach ($pesanan->detailPesanan as $detail) {
            $totalSewa += ($detail->harga_satuan * $detail->jumlah * $durasiHari);
        }

        $totalKlaim = 0;
        foreach ($pesanan->jadwal as $jadwal) {
            if ($jadwal->inspeksi) {
                foreach ($jadwal->inspeksi->detailInspeksi as $detailInspeksi) {
                    $hargaGanti = $detailInspeksi->barang->harga_ganti;
                    $totalKlaim += ($detailInspeksi->jumlah_rusak * ($hargaGanti * 0.5))
                        + ($detailInspeksi->jumlah_hilang * $hargaGanti);
                }
            }
        }

        $invoice = Invoice::create([
            'no_dokumen' => 'INV-' . date('Ymd') . '-' . strtoupper(Str::random(4)),
            'id_pesanan' => $pesanan->id_pesanan,
            'tgl_terbit' => now(),
            'total_sewa' => $totalSewa,
            'total_klaim' => $totalKlaim,
            'total_tagihan' => $totalSewa + $totalKlaim,
            'status' => 'belum_lunas',
            'jatuh_tempo' => Carbon::now()->addDays($validated['jatuh_tempo_hari'] ?? 14),
        ]);

        return response()->json([
            'message' => 'Invoice berhasil diterbitkan',
            'data' => $invoice->load('pesanan.pelanggan'),
        ], 201);
    }

    public function show($id)
    {
        return response()->json([
            'data' => Invoice::with(['pesanan.pelanggan', 'pesanan.proyek', 'pesanan.detailPesanan.barang', 'pesanan.jadwal.inspeksi.detailInspeksi.barang', 'pembayaran'])->findOrFail($id),
        ]);
    }

    public function pay(Request $request, $id, SecureUploadService $uploader)
    {
        $validated = $request->validate([
            'jumlah' => 'required|numeric|min:1',
            'metode' => 'required|in:qris,transfer,cash',
            'bukti_bayar' => 'nullable|file|max:2048',
            'catatan' => 'nullable|string|max:255',
        ]);

        if (in_array($validated['metode'], ['qris', 'transfer'], true) && ! $request->hasFile('bukti_bayar')) {
            return response()->json([
                'message' => 'Bukti pembayaran wajib diunggah untuk metode QRIS atau Transfer.',
            ], 422);
        }

        $invoice = Invoice::with('pesanan')->findOrFail($id);

        if ($invoice->status === 'lunas') {
            return response()->json(['message' => 'Invoice ini sudah lunas.'], 422);
        }

        $buktiPath = null;
        if ($request->hasFile('bukti_bayar')) {
            $buktiPath = $uploader->upload($request->file('bukti_bayar'), 'payment-proofs');
        }

        DB::beginTransaction();
        try {
            $pembayaran = Pembayaran::create([
                'id_invoice' => $invoice->id_invoice,
                'tgl_bayar' => now(),
                'jumlah' => $validated['jumlah'],
                'metode' => $validated['metode'],
                'bukti_bayar' => $buktiPath,
                'status' => 'menunggu_verifikasi',
                'catatan' => $validated['catatan'] ?? null,
            ]);

            $invoice->update(['status' => 'menunggu_verifikasi']);
            if ($invoice->pesanan->status === 'menunggu_pembayaran') {
                $invoice->pesanan->update(['status' => 'menunggu_verifikasi_bayar']);
            }

            DB::commit();

            return response()->json([
                'message' => 'Konfirmasi pembayaran dikirim. Menunggu verifikasi Admin.',
                'data' => $pembayaran,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal mencatat pembayaran.'], 500);
        }
    }

    public function verifyPayment(Request $request, $paymentId)
    {
        $validated = $request->validate([
            'action' => 'required|in:approve,reject',
            'catatan' => 'nullable|string|max:255',
        ]);

        $pembayaran = Pembayaran::with('invoice.pesanan.detailPesanan.barang')->findOrFail($paymentId);
        $invoice = $pembayaran->invoice;
        $pesanan = $invoice->pesanan;

        DB::beginTransaction();
        try {
            if ($validated['action'] === 'reject') {
                $pembayaran->update([
                    'status' => 'ditolak',
                    'verified_by' => $request->user()->id_user,
                    'verified_at' => now(),
                    'catatan' => $validated['catatan'] ?? 'Bukti pembayaran ditolak Admin.',
                ]);
                $terbayarSebelum = $invoice->pembayaran()->where('status', 'terverifikasi')->sum('jumlah');
                $invoice->update(['status' => $terbayarSebelum > 0 ? 'dp_dibayar' : 'belum_lunas']);
                if ($pesanan->status === 'menunggu_verifikasi_bayar') {
                    $pesanan->update(['status' => 'menunggu_pembayaran']);
                }
                DB::commit();

                return response()->json(['message' => 'Pembayaran ditolak. Pelanggan diminta mengunggah ulang.']);
            }

            $pembayaran->update([
                'status' => 'terverifikasi',
                'verified_by' => $request->user()->id_user,
                'verified_at' => now(),
            ]);

            $totalTerbayar = $invoice->pembayaran()->where('status', 'terverifikasi')->sum('jumlah');
            $statusInv = $totalTerbayar >= $invoice->total_tagihan ? 'lunas' : 'dp_dibayar';
            $invoice->update(['status' => $statusInv]);

            // Ubah status pesanan menjadi diproses (stok fisik berpindah saat pengiriman selesai)
            if ($pesanan->status !== 'diproses') {
                $pesanan->update([
                    'status' => 'diproses',
                    'id_admin' => $request->user()->id_user,
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Pembayaran diverifikasi lunas. Pesanan kini berstatus Diproses.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal memverifikasi pembayaran.'], 500);
        }
    }
}
