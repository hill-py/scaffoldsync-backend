<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Pelanggan;
use App\Models\Proyek;
use App\Models\User;
use Illuminate\Http\Request;

class MasterDataController extends Controller
{
    public function users(Request $request)
    {
        $query = User::query();
        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }
        return response()->json(['data' => $query->latest()->get()]);
    }

    public function storeUser(Request $request)
    {
        if ($request->user()->role !== 'pemilik') {
            return response()->json([
                'message' => 'Hanya Pemilik (Owner) yang berwenang menambah akun internal.',
            ], 403);
        }

        $validated = $request->validate([
            'nama' => 'required|string|max:100',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:6',
            'role' => 'required|in:admin,mandor',
            'no_telepon' => 'nullable|string|max:30',
        ]);

        $validated['status_aktif'] = true;
        $user = User::create($validated);

        return response()->json([
            'message' => 'Akun internal berhasil dibuat',
            'data' => $user,
        ], 201);
    }

    public function toggleUserStatus(Request $request, $id)
    {
        if ($request->user()->role !== 'pemilik') {
            return response()->json([
                'message' => 'Hanya Pemilik (Owner) yang berwenang mengubah status aktif akun.',
            ], 403);
        }

        $user = User::findOrFail($id);

        if ($user->role === 'pemilik') {
            return response()->json([
                'message' => 'Akun Pemilik utama tidak dapat dinonaktifkan.',
            ], 422);
        }

        $user->update(['status_aktif' => ! $user->status_aktif]);

        return response()->json([
            'message' => 'Status akun berhasil diperbarui',
            'data' => $user,
        ]);
    }

    public function pelanggan(Request $request)
    {
        $user = $request->user();
        $query = Pelanggan::with('proyek');

        if ($user->role === 'pelanggan') {
            $query->where('id_user', $user->id_user);
        }

        return response()->json(['data' => $query->latest()->get()]);
    }

    public function storePelanggan(Request $request)
    {
        $validated = $request->validate([
            'nama_pelanggan' => 'required|string|max:100',
            'perusahaan' => 'nullable|string|max:100',
            'alamat' => 'nullable|string',
            'no_telepon' => 'nullable|string|max:30',
        ]);

        $pelanggan = Pelanggan::create([
            'id_user' => $request->user()->role === 'pelanggan' ? $request->user()->id_user : null,
            'nama_pelanggan' => $validated['nama_pelanggan'],
            'perusahaan' => $validated['perusahaan'] ?? $validated['nama_pelanggan'],
            'alamat' => $validated['alamat'] ?? '-',
            'no_telepon' => $validated['no_telepon'] ?? '-',
        ]);

        return response()->json([
            'message' => 'Data pelanggan berhasil ditambahkan',
            'data' => $pelanggan,
        ], 201);
    }

    public function proyek(Request $request)
    {
        $user = $request->user();
        $query = Proyek::with('pelanggan');

        if ($user->role === 'pelanggan') {
            $query->whereHas('pelanggan', fn ($q) => $q->where('id_user', $user->id_user));
        } elseif ($request->filled('id_pelanggan')) {
            $query->where('id_pelanggan', $request->id_pelanggan);
        }

        return response()->json(['data' => $query->latest()->get()]);
    }

    public function storeProyek(Request $request)
    {
        $user = $request->user();
        $idPelanggan = $request->id_pelanggan;

        if ($user->role === 'pelanggan') {
            $pelanggan = Pelanggan::firstOrCreate(
                ['id_user' => $user->id_user],
                [
                    'nama_pelanggan' => $user->nama,
                    'perusahaan' => $user->nama,
                    'alamat' => '-',
                    'no_telepon' => $user->no_telepon ?? '-',
                ]
            );
            $idPelanggan = $pelanggan->id_pelanggan;
        }

        $validated = $request->validate([
            'nama_proyek' => 'required|string|max:150',
            'alamat_proyek' => 'required|string',
        ]);

        $proyek = Proyek::create([
            'id_pelanggan' => $idPelanggan,
            'nama_proyek' => $validated['nama_proyek'],
            'alamat_proyek' => $validated['alamat_proyek'],
        ]);

        return response()->json([
            'message' => 'Data proyek berhasil ditambahkan',
            'data' => $proyek->load('pelanggan'),
        ], 201);
    }
}
