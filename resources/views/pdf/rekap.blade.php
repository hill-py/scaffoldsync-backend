<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <title>Laporan Rekapitulasi ScaffoldSync</title>
  <style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1e293b; }
    h1 { font-size: 17px; margin: 0 0 4px; color: #0f172a; }
    .meta { color: #475569; margin-bottom: 16px; font-size: 10px; }
    .summary { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
    .summary td { border: 1px solid #cbd5e1; padding: 8px 10px; background: #f8fafc; }
    .summary strong { display: block; font-size: 13px; color: #1d4ed8; margin-top: 2px; }
    h2 { font-size: 13px; margin: 16px 0 8px; border-bottom: 1px solid #cbd5e1; padding-bottom: 4px; }
    table.data { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
    table.data th, table.data td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: left; }
    table.data th { background: #e2e8f0; font-size: 10px; }
    .right { text-align: right; }
  </style>
</head>
<body>
  <h1>Laporan Rekapitulasi Penyewaan & Aset — ScaffoldSync</h1>
  <div class="meta">
    Periode Filter: <strong>{{ $startDate ?: 'Semua Waktu' }}</strong> s.d. <strong>{{ $endDate ?: 'Hari Ini' }}</strong>
     |  Dicetak pada: {{ now()->format('d/m/Y H:i') }} WIB
  </div>

  <table class="summary">
    <tr>
      <td>Total Pesanan Periode Ini<strong>{{ $orders->count() }} Pesanan</strong></td>
      <td>Pendapatan Lunas<strong>Rp{{ number_format($totalLunas, 0, ',', '.') }}</strong></td>
      <td>Tagihan Belum Lunas<strong>Rp{{ number_format($totalPiutang, 0, ',', '.') }}</strong></td>
      <td>Utilisasi Stok Disewa<strong>{{ $stokDisewa }} / {{ $stokTotal }} Unit</strong></td>
    </tr>
  </table>

  <h2>1. Rekap Transaksi & Invoice</h2>
  <table class="data">
    <thead>
      <tr>
        <th>No. Invoice</th>
        <th>No. Pesanan</th>
        <th>Pelanggan</th>
        <th>Tanggal</th>
        <th>Status</th>
        <th class="right">Total Tagihan</th>
      </tr>
    </thead>
    <tbody>
      @forelse($invoices as $inv)
        <tr>
          <td>{{ $inv->no_dokumen }}</td>
          <td>{{ $inv->pesanan->no_pesanan ?? '-' }}</td>
          <td>{{ $inv->pesanan->pelanggan->perusahaan ?? $inv->pesanan->pelanggan->nama_pelanggan ?? '-' }}</td>
          <td>{{ optional($inv->created_at)->format('Y-m-d') }}</td>
          <td>{{ strtoupper(str_replace('_', ' ', $inv->status)) }}</td>
          <td class="right">Rp{{ number_format($inv->total_tagihan, 0, ',', '.') }}</td>
        </tr>
      @empty
        <tr><td colspan="6" style="text-align:center">Tidak ada transaksi pada rentang tanggal ini.</td></tr>
      @endforelse
    </tbody>
  </table>

  <h2>2. Kondisi & Utilisasi Aset Inventaris</h2>
  <table class="data">
    <thead>
      <tr>
        <th>Kode</th>
        <th>Nama Barang</th>
        <th>Kategori</th>
        <th class="right">Tersedia</th>
        <th class="right">Disewa</th>
        <th class="right">Rusak</th>
        <th class="right">Total</th>
      </tr>
    </thead>
    <tbody>
      @foreach($barangs as $b)
        <tr>
          <td>{{ $b->kode_barang }}</td>
          <td>{{ $b->nama_barang }}</td>
          <td>{{ ucfirst($b->kategori) }}</td>
          <td class="right">{{ $b->stok_tersedia }}</td>
          <td class="right">{{ $b->stok_disewa }}</td>
          <td class="right">{{ $b->stok_rusak }}</td>
          <td class="right">{{ $b->stok_total }}</td>
        </tr>
      @endforeach
    </tbody>
  </table>
</body>
</html>