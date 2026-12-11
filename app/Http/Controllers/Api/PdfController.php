<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Barang;
use App\Models\Invoice;
use App\Models\Penawaran;
use App\Models\Pesanan;
use App\Models\SuratJalan;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class PdfController extends Controller
{
    public function printPenawaran($id)
    {
        $penawaran = Penawaran::with(['pesanan.pelanggan', 'pesanan.proyek', 'pesanan.detailPesanan.barang'])
            ->findOrFail($id);

        $pdf = Pdf::loadView('pdf.penawaran', compact('penawaran'));

        return $pdf->download("Penawaran-{$penawaran->no_dokumen}.pdf");
    }

    public function printSuratJalan($id)
    {
        $suratJalan = SuratJalan::with(['jadwal.pesanan.proyek', 'jadwal.mandor', 'jadwal.pesanan.detailPesanan.barang'])
            ->findOrFail($id);

        if (! $suratJalan->jadwal || ! in_array($suratJalan->jadwal->status, ['terjadwal', 'selesai'])) {
            return response()->json([
                'message' => 'Surat Jalan tidak dapat diterbitkan atau dicetak karena jadwal berstatus ' . ($suratJalan->jadwal->status ?? 'tidak sah') . '.',
            ], 422);
        }

        $pdf = Pdf::loadView('pdf.surat_jalan', compact('suratJalan'));

        return $pdf->download("SuratJalan-{$suratJalan->no_dokumen}.pdf");
    }

    public function printInvoice($id)
    {
        $invoice = Invoice::with(['pesanan.pelanggan', 'pesanan.proyek', 'pesanan.detailPesanan.barang', 'pesanan.jadwal.inspeksi.detailInspeksi.barang', 'pembayaran'])
            ->findOrFail($id);

        $pdf = Pdf::loadView('pdf.invoice', compact('invoice'));

        return $pdf->download("Invoice-{$invoice->no_dokumen}.pdf");
    }

    public function printRekap(Request $request)
    {
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $orderQuery = Pesanan::with(['pelanggan', 'proyek']);
        $invoiceQuery = Invoice::with(['pesanan.pelanggan']);

        if ($startDate) {
            $orderQuery->whereDate('tgl_mulai_sewa', '>=', $startDate);
            $invoiceQuery->whereDate('created_at', '>=', $startDate);
        }
        if ($endDate) {
            $orderQuery->whereDate('tgl_mulai_sewa', '<=', $endDate);
            $invoiceQuery->whereDate('created_at', '<=', $endDate);
        }

        $orders = $orderQuery->latest('id_pesanan')->get();
        $invoices = $invoiceQuery->latest('id_invoice')->get();
        $barangs = Barang::orderBy('kode_barang')->get();

        $totalLunas = $invoices->where('status', 'lunas')->sum('total_tagihan');
        $totalPiutang = $invoices->where('status', '!=', 'lunas')->sum('total_tagihan');
        $stokTotal = $barangs->sum('stok_total');
        $stokDisewa = $barangs->sum('stok_disewa');

        $pdf = Pdf::loadView('pdf.rekap', compact(
            'startDate',
            'endDate',
            'orders',
            'invoices',
            'barangs',
            'totalLunas',
            'totalPiutang',
            'stokTotal',
            'stokDisewa'
        ));

        $suffix = ($startDate && $endDate) ? "{$startDate}_sd_{$endDate}" : now()->format('Y-m-d');
        return $pdf->download("Rekap-ScaffoldSync-{$suffix}.pdf");
    }
}
