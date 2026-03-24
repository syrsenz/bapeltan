<?php
// routes/web.php

use App\Models\Peserta;
use App\Models\Kegiatan;
use App\Models\RegistrasiUlang;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Livewire\PublicRegistrationForm;
use App\Http\Controllers\SignInController;

Route::get('/', [SignInController::class, 'showLoginForm'])->name('login');
Route::post('/login', [SignInController::class, 'login'])->name('login.perform');
Route::post('/logout', [SignInController::class, 'logout'])->name('logout');

// Halaman registrasi publik
Route::get('/register', PublicRegistrationForm::class)->name('public.registration');

// API untuk cek NIK peserta ============================
Route::get('/api/cek-nik', function () {
    $nik = request('nik');

    // Validasi NIK
    if (!$nik || strlen($nik) != 16) {
        return response()->json([
            'success' => false,
            'message' => 'NIK tidak valid. Panjang NIK harus 16 digit.',
        ]);
    }

    $peserta = Peserta::with('registrasiUlangs.kegiatan')->where('nik', $nik)->first();

    if (!$peserta) {
        return response()->json([
            'success' => false,
            'message' => 'NIK belum terdaftar sebagai peserta. Silakan daftar biodata terlebih dahulu.',
        ]);
    }

    $kegiatan = $peserta->registrasiUlangs->map(
        fn($p) => [
            'nama' => $p->kegiatan->nama_pelatihan,
            'kode' => $p->kegiatan->kode_pelatihan,
            'mulai' => $p->kegiatan->tanggal_mulai->format('d-m-Y'),
            'selesai' => $p->kegiatan->tanggal_selesai->format('d-m-Y'),
            'status' => $p->status,
        ],
    );

    return response()->json([
        'success' => true,
        'data' => [
            'nik' => $peserta->nik,
            'nama' => $peserta->nama,
            'alamat' => $peserta->alamat_lengkap,
            'poktan' => $peserta->nama_poktan,
            'kegiatan' => $kegiatan,
        ],
    ]);
});

// API untuk daftar pelatihan ============================
Route::post('/api/daftar-pelatihan', function (Request $request) {
    $request->validate([
        'nik' => 'required|digits:16',
        'kegiatan_id' => 'required|exists:kegiatans,id',
    ]);

    try {
        $peserta = Peserta::where('nik', $request->nik)->firstOrFail();
        $kegiatan = Kegiatan::findOrFail($request->kegiatan_id);

        if (RegistrasiUlang::where('peserta_nik', $peserta->nik)->where('kegiatan_id', $kegiatan->id)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Anda sudah terdaftar pada pelatihan ini.',
            ]);
        }

        $tanggalMulai = $kegiatan->tanggal_mulai->toDateString();
        $tanggalSelesai = $kegiatan->tanggal_selesai->toDateString();

        $conflict = RegistrasiUlang::where('peserta_nik', $peserta->nik)
            ->whereHas('kegiatan', function ($query) use ($tanggalMulai, $tanggalSelesai) {
                $query->where(function ($q) use ($tanggalMulai, $tanggalSelesai) {
                    $q->whereBetween('tanggal_mulai', [$tanggalMulai, $tanggalSelesai])
                        ->orWhereBetween('tanggal_selesai', [$tanggalMulai, $tanggalSelesai])
                        ->orWhere(function ($qq) use ($tanggalMulai, $tanggalSelesai) {
                            $qq->where('tanggal_mulai', '<=', $tanggalMulai)->where('tanggal_selesai', '>=', $tanggalSelesai);
                        });
                });
            })
            ->exists();

        if ($conflict) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak bisa mendaftar pelatihan pada tanggal yang sama dengan pelatihan lain.',
            ]);
        }

        $jumlahDiterima = $kegiatan->registrasiUlangs()->where('status', 'diterima')->count();
        if ($jumlahDiterima >= $kegiatan->kuota) {
            return response()->json([
                'success' => false,
                'message' => 'Kuota untuk pelatihan ini sudah penuh.',
            ]);
        }

        RegistrasiUlang::create([
            'peserta_nik' => $peserta->nik,
            'kegiatan_id' => $kegiatan->id,
            'status' => 'pending',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Pendaftaran pelatihan berhasil! Tunggu verifikasi admin.',
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'success' => false,
            'message' => 'Terjadi kesalahan saat mendaftar pelatihan: ' . $e->getMessage(),
        ]);
    }
});
