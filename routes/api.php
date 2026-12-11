<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BarangController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\InspeksiController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\JadwalController;
use App\Http\Controllers\Api\MasterDataController;
use App\Http\Controllers\Api\PdfController;
use App\Http\Controllers\Api\PesananController;
use Illuminate\Support\Facades\Route;

// Public Routes (Tanpa Login)
Route::get('/captcha', [AuthController::class, 'captcha']);
Route::post('/otp/send', [AuthController::class, 'sendOtp']);
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/register', [AuthController::class, 'register']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);
Route::get('/public/catalog', [BarangController::class, 'index']);
Route::get('/media/{path}', function (string $path) {
    $fullPath = storage_path('app/public/' . $path);
    abort_unless(file_exists($fullPath), 404);
    return response()->file($fullPath);
})->where('path', '.*');

// Protected Routes (Wajib Token Sanctum + Security Session)
// =========================================================================
// [RBAC-3] PEMETAAN HAK AKSES PER ENDPOINT API (CORE RBAC)
// Logika: Mengelompokkan fitur berdasarkan peran (pelanggan, admin, pemilik, mandor).
// =========================================================================
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {

    // 1. Auth & Profil User Semua Peran
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::get('/barang', [BarangController::class, 'index']);
    Route::get('/barang/{id}', [BarangController::class, 'show']);
    Route::post('/barang/check-availability', [BarangController::class, 'checkAvailability']);
    Route::get('/payment-settings', [InvoiceController::class, 'paymentSettings']);

    // 2. Akses Data Sesuai Kepemilikan (Controller memfilter by role/user_id)
    Route::get('/proyek', [MasterDataController::class, 'proyek']);
    Route::post('/proyek', [MasterDataController::class, 'storeProyek']);
    Route::get('/orders', [PesananController::class, 'index']);
    Route::get('/orders/{id}', [PesananController::class, 'show']);
    Route::put('/orders/{id}/receive', [PesananController::class, 'markReceived']);
    Route::put('/orders/{id}/cancel', [PesananController::class, 'cancel']);
    Route::get('/schedules', [JadwalController::class, 'index']);
    Route::get('/invoices', [InvoiceController::class, 'index']);
    Route::get('/invoices/{id}', [InvoiceController::class, 'show']);
    Route::get('/pdf/penawaran/{id}', [PdfController::class, 'printPenawaran']);
    Route::get('/pdf/surat-jalan/{id}', [PdfController::class, 'printSuratJalan']);
    Route::get('/pdf/invoice/{id}', [PdfController::class, 'printInvoice']);

    // 3. Khusus Pelanggan (Pemesanan & Pembayaran)
    Route::middleware('role:pelanggan')->group(function () {
        Route::post('/orders', [PesananController::class, 'store']);
        Route::post('/invoices/{id}/pay', [InvoiceController::class, 'pay']);
    });

    // 4. Khusus Pemilik / Owner (Manajemen Akun Internal & Pengawasan)
    Route::middleware('role:pemilik')->group(function () {
        Route::post('/users', [MasterDataController::class, 'storeUser']);
        Route::put('/users/{id}/toggle-status', [MasterDataController::class, 'toggleUserStatus']);
    });

    // 5. Khusus Admin & Pemilik (Master Data, Inventaris, Verifikasi Bayar, Jadwal)
    Route::middleware('role:admin,pemilik')->group(function () {
        Route::get('/users', [MasterDataController::class, 'users']);
        Route::get('/pelanggan', [MasterDataController::class, 'pelanggan']);
        Route::post('/pelanggan', [MasterDataController::class, 'storePelanggan']);
        Route::put('/orders/{id}/approve', [PesananController::class, 'approve']);
        Route::put('/orders/{id}/refund', [PesananController::class, 'completeRefund']);
        Route::post('/barang', [BarangController::class, 'store']);
        Route::post('/barang/{id}/update', [BarangController::class, 'update']);
        Route::put('/barang/{id}', [BarangController::class, 'update']);
        Route::put('/barang/{id}/toggle-status', [BarangController::class, 'toggleStatus']);
        Route::delete('/barang/{id}', [BarangController::class, 'destroy']);
        Route::post('/payment-settings', [InvoiceController::class, 'updatePaymentSettings']);
        Route::put('/payments/{paymentId}/verify', [InvoiceController::class, 'verifyPayment']);
        Route::post('/schedules', [JadwalController::class, 'store']);
        Route::put('/schedules/{id}/reschedule', [JadwalController::class, 'reschedule']);
        Route::post('/invoices/generate', [InvoiceController::class, 'generate']);
        Route::get('/pdf/rekap', [PdfController::class, 'printRekap']);
    });

    // 6. Khusus Mandor, Admin, & Pemilik (Eksekusi Lapangan & Inspeksi)
    Route::middleware('role:mandor,admin,pemilik')->group(function () {
        Route::get('/inspections', [InspeksiController::class, 'index']);
        Route::get('/inspections/{id}', [InspeksiController::class, 'show']);
        Route::put('/schedules/{id}/status', [JadwalController::class, 'updateStatus']);
        Route::post('/inspections', [InspeksiController::class, 'store']);
    });
});
