<?php

namespace App\Http\Controllers;

use App\Models\Bukti;
use App\Models\Temuan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class BuktiPendukungController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        // Ambil data bukti dengan relasi temuan, diurutkan dari yang terbaru
        $documents = Bukti::with('temuan')->latest()->get();
        // Ambil semua data temuan untuk dropdown di modal
        $temuans = Temuan::all();

        return view('pages.bukti_pendukung_auditee', compact('documents', 'temuans'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        // Debug sinkronisasi offline: catat tiap POST yang masuk + hasilnya
        logger()->info('[bukti-pendukung] POST masuk', [
            'ajax' => $request->hasHeader('X-Requested-With'),
            'nama' => $request->input('nama_dokumen'),
            'ada_file' => $request->hasFile('file'),
        ]);

        $request->validate([
            'temuan_id' => 'required|exists:temuans,id',
            'nama_dokumen' => 'required|string|max:255',
            'file' => 'required|file|mimes:pdf,doc,docx,xls,xlsx,jpg,png|max:10240', // max 10MB for testing
        ]);

        $filePath = $request->file('file')->store('public/bukti_pendukung');

        // ★ P3 — Integritas dokumen (checksum SHA-256 end-to-end):
        // server menghitung hash file SETELAH diterima (bukti "sesudah sinkronisasi"),
        // lalu membandingkannya dengan hash_client dari browser
        // (dihitung SAAT file masuk antrean offline = bukti "sebelum sinkronisasi").
        $hashServer = hash_file('sha256', $request->file('file')->getRealPath());
        $hashClient = $request->input('hash_client'); // null untuk upload online biasa

        if ($hashClient && hash_equals(strtolower($hashClient), $hashServer)) {
            $integrityStatus = 'verified';   // hash sama → integritas terjaga
        } elseif ($hashClient && !hash_equals(strtolower($hashClient), $hashServer)) {
            $integrityStatus = 'mismatch';   // hash beda → data berubah di perjalanan
        } else {
            $integrityStatus = 'unverified'; // upload online biasa (tanpa hash client)
        }

        logger()->info('[bukti-pendukung] Verifikasi integritas SHA-256', [
            'nama' => $request->nama_dokumen,
            'hash_client' => $hashClient,
            'hash_server' => $hashServer,
            'integrity_status' => $integrityStatus,
        ]);

        // ★ P3: mismatch = dokumen berubah di perjalanan → ditolak, tidak disimpan
        if ($integrityStatus === 'mismatch') {
            Storage::delete($filePath);
            return response()->json([
                'success' => false,
                'message' => 'Integritas dokumen gagal diverifikasi (hash mismatch). Dokumen ditolak.',
                'error' => 'integrity_mismatch',
            ], 422);
        }

        $bukti = Bukti::create([
            'temuan_id' => $request->temuan_id,
            'nama_dokumen' => $request->nama_dokumen,
            'file_path' => $filePath,
            'hash_client' => $hashClient,          // ★ P3
            'checksum_sha256' => $hashServer,      // ★ P3
            'integrity_status' => $integrityStatus, // ★ P3
            'pengguna_unggah_id' => Auth::id(),
            'status' => 'menunggu verifikasi',
        ]);

        // Untuk request AJAX/sync offline (fetch dari JS), balas JSON supaya
        // sinkronisasi bisa membedakan sukses (201) vs redirect biasa (302).
        if ($request->expectsJson() || $request->ajax() || $request->hasHeader('X-Requested-With')) {
            return response()->json([
                'success' => true,
                'message' => 'Dokumen berhasil diunggah.',
                'id' => $bukti->id,
                // ★ P3: hasil verifikasi dikembalikan agar tercatat di console sinkronisasi
                'integrity' => [
                    'status' => $integrityStatus,
                    'hash_server' => $hashServer,
                    'hash_match' => $integrityStatus === 'verified',
                    // Nama file asli + nama file tersimpan di storage —
                    // memudarkan inspeksi request di DevTools saat demo
                    'nama_dokumen' => $request->nama_dokumen,
                    'filename' => $request->file('file')->getClientOriginalName(),
                    'file_path' => $filePath,
                ],
            ], 201);
        }

        return redirect()->route('bukti-pendukung.index')->with('success', 'Dokumen berhasil diunggah.');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $bukti = Bukti::findOrFail($id);

        // Otorisasi: hanya pemilik dokumen atau Auditor yang boleh membuka
        $isOwner = $bukti->pengguna_unggah_id === Auth::id();
        $isAuditor = Auth::user()->hasRole('Auditor');
        if (!$isOwner && !$isAuditor) {
            abort(403, 'Anda tidak berhak mengakses dokumen ini.');
        }

        // Pastikan file ada sebelum mencoba mengaksesnya
        if (!Storage::exists($bukti->file_path)) {
            abort(404, 'File tidak ditemukan.');
        }

        return Storage::response($bukti->file_path);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        logger()->info('[bukti-pendukung] DELETE masuk', ['id' => $id, 'ajax' => request()->hasHeader('X-Requested-With')]);

        $bukti = Bukti::findOrFail($id);

        // Otorisasi: hanya pemilik dokumen atau Auditor yang boleh menghapus
        $isOwner = $bukti->pengguna_unggah_id === Auth::id();
        $isAuditor = Auth::user()->hasRole('Auditor');
        if (!$isOwner && !$isAuditor) {
            abort(403, 'Anda tidak berhak menghapus dokumen ini.');
        }

        // Hapus file dari storage
        if (Storage::exists($bukti->file_path)) {
            Storage::delete($bukti->file_path);
        }

        // Hapus record dari database
        $bukti->delete();

        return redirect()->route('bukti-pendukung.index')->with('success', 'Dokumen berhasil dihapus.');
    }

    /**
     * Approve a document by Auditor.
     */
    public function approve($id)
    {
        $bukti = Bukti::findOrFail($id);
        $bukti->status = 'terverifikasi';
        $bukti->verified_by_user_id = Auth::id();
        $bukti->save();
        return redirect()->route('bukti-pendukung.index')->with('success', 'Dokumen berhasil diverifikasi.');
    }

    /**
     * Reject a document and request revision.
     */
    public function reject($id)
    {
        $bukti = Bukti::findOrFail($id);
        $bukti->status = 'revisi';
        $bukti->verified_by_user_id = Auth::id();
        $bukti->save();
        return redirect()->route('bukti-pendukung.index')->with('success', 'Dokumen dikembalikan untuk revisi.');
    }

    // Metode create, edit, dan update tidak kita gunakan untuk saat ini
    // karena form ada di dalam modal di halaman index.
    public function create() { return abort(404); }
    public function edit(string $id) { return abort(404); }
    public function update(Request $request, string $id) { return abort(404); }
}

