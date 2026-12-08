<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LoginLog;
use App\Models\OtpCode;
use App\Models\Pelanggan;
use App\Models\User;
use App\Services\CaptchaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    // =========================================================================
    // [CAPTCHA-1] PEMBUATAN TANTANGAN CAPTCHA (SVG + CACHE 5 MENIT)
    // Logika: Membuat soal matematika acak & gambar SVG untuk mencegah bot otomatis.
    // =========================================================================
    public function captcha(CaptchaService $captcha)
    {
        return response()->json($captcha->generate());
    }

    public function sendOtp(Request $request, CaptchaService $captcha)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'type' => 'required|in:register,reset_password',
            'captcha_token' => 'nullable|string',
            'captcha_answer' => 'nullable|string',
        ]);

        if ($validated['type'] === 'register') {
            if (! $captcha->verify($validated['captcha_token'] ?? null, $validated['captcha_answer'] ?? null, $request->ip())) {
                return response()->json(['message' => 'Verifikasi CAPTCHA gagal atau kedaluwarsa.'], 422);
            }
            if (User::where('email', $validated['email'])->exists()) {
                return response()->json(['message' => 'Email sudah terdaftar. Silakan masuk.'], 422);
            }
        } else {
            if (! User::where('email', $validated['email'])->exists()) {
                return response()->json(['message' => 'Email tidak ditemukan di sistem.'], 404);
            }
        }

        // =========================================================================
        // [OTP-1] PEMBUATAN KODE OTP 6 DIGIT (2FA - MASA BERLAKU 10 MENIT)
        // Logika: Token sesi tidak terbit sebelum kode OTP dari email diverifikasi.
        // =========================================================================
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        OtpCode::where('email', $validated['email'])
            ->where('type', $validated['type'])
            ->whereNull('used_at')
            ->delete();

        OtpCode::create([
            'email' => $validated['email'],
            'code' => $code,
            'type' => $validated['type'],
            'expires_at' => now()->addMinutes(10),
        ]);

        $subject = $validated['type'] === 'register'
            ? 'Kode OTP Registrasi ScaffoldSync'
            : 'Kode OTP Reset Kata Sandi ScaffoldSync';

        Mail::raw(
            "Halo,\n\nKode OTP Anda adalah: {$code}\nKode ini berlaku selama 10 menit. Jangan berikan kode ini kepada siapapun.\n\nSalam,\nTim ScaffoldSync",
            function ($msg) use ($validated, $subject) {
                $msg->to($validated['email'])->subject($subject);
            }
        );

        return response()->json([
            'message' => 'Kode OTP telah dikirim ke email Anda.',
        ]);
    }

    public function login(Request $request, CaptchaService $captcha)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'captcha_token' => 'required|string',
            'captcha_answer' => 'nullable|string',
            'portal' => 'nullable|in:customer,internal,mobile',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'device_info' => 'nullable|string|max:150',
        ]);

        if (! $captcha->verify($request->captcha_token, $request->captcha_answer, $request->ip())) {
            throw ValidationException::withMessages([
                'captcha_token' => ['Verifikasi CAPTCHA tidak valid atau sudah kedaluwarsa.'],
            ]);
        }

        $user = User::with('pelanggan')->where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Email atau kata sandi tidak cocok.'],
            ]);
        }

        if (! $user->status_aktif) {
            return response()->json([
                'message' => 'Akun Anda sedang dinonaktifkan. Hubungi Pemilik/Admin.',
            ], 403);
        }

        // =========================================================================
        // [RBAC-1] PEMISAHAN PORTAL LOGIN (DIUBAH / DITAMBAHKAN UNTUK KONTROL AKSES)
        // Logika: Mencegah akun pelanggan masuk ke portal staf internal & sebaliknya.
        // =========================================================================
        // =========================================================================
        // [RBAC-1] PEMISAHAN PORTAL LOGIN (CUSTOMER VS INTERNAL)
        // Logika: Mencegah akun pelanggan masuk ke portal staf internal & sebaliknya.
        // =========================================================================
        if ($request->portal === 'customer' && $user->role !== 'pelanggan') {
            return response()->json([
                'message' => 'Akun staf silakan gunakan portal login internal.'
            ], 403);
        }

        if ($request->portal === 'internal' && $user->role === 'pelanggan') {
            return response()->json([
                'message' => 'Akun pelanggan tidak memiliki akses ke portal internal.'
            ], 403);
        }

        // Security Session: Cabut sesi lama & buat token baru berbatas waktu (2 jam)
        $user->tokens()->delete();
        $token = $user->createToken('auth_token', ['*'], now()->addHours(2))->plainTextToken;

        // Catat Geolocator & Device Info ke database (wajib terisi untuk mobile)
        if ($request->filled('latitude') || $request->filled('longitude') || $request->portal === 'mobile') {
            LoginLog::create([
                'id_user' => $user->id_user,
                'latitude' => $request->latitude,
                'longitude' => $request->longitude,
                'device_info' => $request->device_info ?? ($request->portal ?? 'web'),
                'ip_address' => $request->ip(),
                'logged_in_at' => now(),
            ]);
        }

        return response()->json([
            'message' => 'Login berhasil',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_in_minutes' => 120,
            'user' => [
                'id_user' => $user->id_user,
                'nama' => $user->nama,
                'email' => $user->email,
                'role' => $user->role,
                'no_telepon' => $user->no_telepon,
                'pelanggan' => $user->pelanggan->first(),
            ],
        ]);
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'nama' => 'required|string|max:100',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:6',
            'otp_code' => 'required|string|size:6',
            'no_telepon' => 'nullable|string|max:30',
            'perusahaan' => 'nullable|string|max:100',
            'alamat' => 'nullable|string',
        ]);

        $otp = OtpCode::where('email', $validated['email'])
            ->where('type', 'register')
            ->where('code', $validated['otp_code'])
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();

        if (! $otp) {
            return response()->json(['message' => 'Kode OTP salah atau sudah kedaluwarsa.'], 422);
        }

        DB::beginTransaction();
        try {
            $otp->update(['used_at' => now()]);

            $user = User::create([
                'nama' => $validated['nama'],
                'email' => $validated['email'],
                'password' => $validated['password'],
                'role' => 'pelanggan',
                'no_telepon' => $validated['no_telepon'] ?? null,
                'status_aktif' => true,
            ]);

            $pelanggan = Pelanggan::create([
                'id_user' => $user->id_user,
                'nama_pelanggan' => $validated['nama'],
                'perusahaan' => $validated['perusahaan'] ?: $validated['nama'],
                'alamat' => $validated['alamat'] ?? '-',
                'no_telepon' => $validated['no_telepon'] ?? '-',
            ]);

            $token = $user->createToken('auth_token', ['*'], now()->addHours(2))->plainTextToken;
            DB::commit();

            return response()->json([
                'message' => 'Registrasi pelanggan berhasil',
                'access_token' => $token,
                'token_type' => 'Bearer',
                'user' => [
                    'id_user' => $user->id_user,
                    'nama' => $user->nama,
                    'email' => $user->email,
                    'role' => $user->role,
                    'no_telepon' => $user->no_telepon,
                    'pelanggan' => $pelanggan,
                ],
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal melakukan registrasi.'], 500);
        }
    }

    public function resetPassword(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email|exists:users,email',
            'otp_code' => 'required|string|size:6',
            'password' => 'required|string|min:6|confirmed',
        ]);

        $otp = OtpCode::where('email', $validated['email'])
            ->where('type', 'reset_password')
            ->where('code', $validated['otp_code'])
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();

        if (! $otp) {
            return response()->json(['message' => 'Kode OTP tidak valid atau sudah kedaluwarsa.'], 422);
        }

        $otp->update(['used_at' => now()]);

        $user = User::where('email', $validated['email'])->firstOrFail();
        $user->update(['password' => $validated['password']]);
        $user->tokens()->delete();

        return response()->json([
            'message' => 'Kata sandi berhasil diperbarui. Silakan masuk kembali.',
        ]);
    }

    public function me(Request $request)
    {
        $user = $request->user()->load('pelanggan');
        return response()->json([
            'user' => [
                'id_user' => $user->id_user,
                'nama' => $user->nama,
                'email' => $user->email,
                'role' => $user->role,
                'no_telepon' => $user->no_telepon,
                'pelanggan' => $user->pelanggan->first(),
            ],
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Berhasil keluar dari sistem']);
    }
}
