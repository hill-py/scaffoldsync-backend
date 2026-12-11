<!DOCTYPE html>
<html>
<head><meta charset="utf-8"><style>
body{font-family:sans-serif;font-size:11px;color:#1e293b}
.hd{border-bottom:2px solid #1d4ed8;padding-bottom:8px;margin-bottom:12px}
.hd h2{margin:0;color:#1d4ed8;font-size:17px}
table{width:100%;border-collapse:collapse;margin:8px 0 12px}
th,td{border:1px solid #cbd5e1;padding:6px 8px}
th{background:#f1f5f9;text-align:left}
.r{text-align:right}.c{text-align:center}
.bdg{padding:3px 8px;border-radius:4px;font-weight:bold;font-size:10px;background:#e2e8f0}
.lunas{background:#dcfce7;color:#166534}.dp_dibayar{background:#fef3c7;color:#92400e}
</style></head><body>
@php
$p=$invoice->pesanan;$m=\Carbon\Carbon::parse($p->tgl_mulai_sewa);$s=\Carbon\Carbon::parse($p->tgl_selesai_sewa);
$dur=$m->diffInDays($s)+1;$bayar=$invoice->pembayaran->where('status','terverifikasi')->sum('jumlah');
$sisa=max(0,$invoice->total_tagihan-$bayar);
$st=$invoice->status==='lunas'?'LUNAS':($invoice->status==='dp_dibayar'?'DP DIBAYAR':strtoupper(str_replace('_',' ',$invoice->status)));
@endphp
<div class="hd"><h2>SCAFFOLDSYNC — INVOICE SEWA</h2>
<div>No: <b>{{$invoice->no_dokumen}}</b> | Pesanan: <b>{{$p->no_pesanan}}</b></div></div>
<p><b>Kepada:</b> {{$p->pelanggan->nama_pelanggan}} ({{$p->pelanggan->perusahaan??'-'}}) | <b>Proyek:</b> {{$p->proyek->nama_proyek??'-'}}<br>
<b>Periode Sewa:</b> {{$m->format('d/m/Y')}} s.d. {{$s->format('d/m/Y')}} (<b>{{$dur}} Hari</b>) | <b>Status:</b> <span class="bdg {{$invoice->status}}">{{$st}}</span></p>
<b>1. Rincian Peralatan Disewa</b>
<table><thead><tr><th>Kode</th><th>Barang</th><th class="c">Qty</th><th class="r">Harga/Hari</th><th class="c">Durasi</th><th class="r">Subtotal</th></tr></thead><tbody>
@foreach($p->detailPesanan as $d)
<tr><td>{{$d->barang->kode_barang??'-'}}</td><td>{{$d->barang->nama_barang??'-'}}</td><td class="c">{{$d->jumlah}}</td>
<td class="r">Rp {{number_format($d->harga_satuan,0,',','.')}}</td><td class="c">{{$dur}} hr</td><td class="r">Rp {{number_format($d->subtotal,0,',','.')}}</td></tr>
@endforeach</tbody></table>
@php
$kl=collect();
foreach($p->jadwal as $j){if($j->inspeksi){foreach($j->inspeksi->detailInspeksi as $di){if($di->jumlah_rusak>0||$di->jumlah_hilang>0)$kl->push($di);}}}
@endphp
@if($kl->count()>0||$invoice->total_klaim>0)
<b>2. Rincian Klaim Barang Rusak & Hilang</b>
<table><thead><tr><th>Nama Barang</th><th class="c">Rusak (50%)</th><th class="c">Hilang (100%)</th><th class="r">Biaya Klaim</th></tr></thead><tbody>
@foreach($kl as $di)@php $hg=$di->barang->harga_ganti??0;$by=($di->jumlah_rusak*$hg*0.5)+($di->jumlah_hilang*$hg);@endphp
<tr><td>{{$di->barang->nama_barang??'-'}}</td><td class="c">{{$di->jumlah_rusak}}</td><td class="c">{{$di->jumlah_hilang}}</td><td class="r">Rp {{number_format($by,0,',','.')}}</td></tr>
@endforeach</tbody></table>@endif
@if($invoice->pembayaran->count()>0)
<b>3. Riwayat Pembayaran (DP & Pelunasan)</b>
<table><thead><tr><th>Tanggal</th><th>Metode</th><th>Catatan</th><th>Status</th><th class="r">Nominal</th></tr></thead><tbody>
@foreach($invoice->pembayaran as $py)
<tr><td>{{\Carbon\Carbon::parse($py->tgl_bayar)->format('d/m/Y H:i')}}</td><td>{{strtoupper($py->metode)}}</td><td>{{$py->catatan?:'-'}}</td>
<td>{{strtoupper(str_replace('_',' ',$py->status))}}</td><td class="r">Rp {{number_format($py->jumlah,0,',','.')}}</td></tr>
@endforeach</tbody></table>@endif
<table style="width:55%;margin-left:auto">
<tr><td>Total Sewa</td><td class="r">Rp {{number_format($invoice->total_sewa,0,',','.')}}</td></tr>
<tr><td>Total Klaim Rusak/Hilang</td><td class="r">Rp {{number_format($invoice->total_klaim,0,',','.')}}</td></tr>
<tr><td><b>TOTAL TAGIHAN</b></td><td class="r"><b>Rp {{number_format($invoice->total_tagihan,0,',','.')}}</b></td></tr>
<tr><td>Sudah Dibayar</td><td class="r" style="color:#166534"><b>Rp {{number_format($bayar,0,',','.')}}</b></td></tr>
<tr><td><b>Sisa Tagihan</b></td><td class="r" style="color:#dc2626"><b>Rp {{number_format($sisa,0,',','.')}}</b></td></tr>
</table></body></html>
