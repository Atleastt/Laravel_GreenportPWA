/**
 * ============================================================
 *  offline-queue.js — Antrean Upload Offline (IndexedDB)
 * ============================================================
 *  Fungsi:
 *  1. Menyimpan dokumen (Blob asli) saat pengguna offline ke IndexedDB
 *  2. Mendaftarkan Background Sync ('sync-uploads') ke Service Worker
 *     agar pengiriman terjadi otomatis saat koneksi pulih —
 *     bahkan jika aplikasi sudah ditutup (Chromium).
 *  3. Menyediakan API tunggal untuk semua halaman (tidak copy-paste):
 *     - offlineQueue.save(file, meta)
 *     - offlineQueue.pending()
 *     - offlineQueue.remove(id) / markFailed(id) / clearAll()
 *     - offlineQueue.cleanupLegacyStorage()
 *
 *  DB   : GreenportOfflineDB (v1)
 *  Store: 'uploads' (keyPath: 'id', index: createdAt, status)
 * ============================================================
 */
(function () {
    'use strict';

    const DB_NAME = 'GreenportOfflineDB';
    const DB_VERSION = 1;
    const STORE = 'uploads';
    const SYNC_TAG = 'sync-uploads';

    let _dbPromise = null;

    function open() {
        if (_dbPromise) return _dbPromise;
        _dbPromise = new Promise((resolve, reject) => {
            const request = indexedDB.open(DB_NAME, DB_VERSION);

            request.onupgradeneeded = (event) => {
                const db = event.target.result;
                if (!db.objectStoreNames.contains(STORE)) {
                    const store = db.createObjectStore(STORE, { keyPath: 'id' });
                    store.createIndex('createdAt', 'createdAt');
                    store.createIndex('status', 'status');
                }
            };

            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });
        return _dbPromise;
    }

    function tx(storeName, mode) {
        return open().then((db) => db.transaction(storeName, mode).objectStore(storeName));
    }

    function requestToPromise(request) {
        return new Promise((resolve, reject) => {
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });
    }

    const offlineQueue = {
        /** Nama DB & store, untuk debugging / verifikasi sidang */
        DB_NAME,
        STORE,
        SYNC_TAG,

        /**
         * ★ P3: Hitung SHA-256 file di browser SEBELUM sinkronisasi.
         * Hash ini disimpan bersama blob di IndexedDB dan dikirim ke server
         * untuk dibandingkan dengan hash yang dihitung server setelah file
         * diterima — bukti integritas dokumen end-to-end.
         *
         * @param {Blob|File} file
         * @returns {Promise<string|null>} hex sha256, atau null jika WebCrypto tidak tersedia
         */
        async computeSha256(file) {
            try {
                if (!window.crypto || !crypto.subtle) return null; // non-HTTPS/non-secure context
                const buf = await file.arrayBuffer();
                const digest = await crypto.subtle.digest('SHA-256', buf);
                return [...new Uint8Array(digest)]
                    .map((b) => b.toString(16).padStart(2, '0'))
                    .join('');
            } catch (e) {
                console.warn('[offline-queue] Gagal menghitung SHA-256:', e);
                return null;
            }
        },

        /**
         * Simpan file (Blob asli, tanpa konversi base64) ke antrean,
         * lalu daftarkan Background Sync.
         *
         * @param {Blob|File} file       file asli dari input[type=file]
         * @param {Object} meta          { nama_dokumen, temuan_id, filename, filetype, url, csrf }
         * @returns {Promise<string>}    id item antrean
         */
        async save(file, meta) {
            // ★ P3: hash dihitung SEBELUM file masuk antrean (bukti "sebelum sinkronisasi")
            const hashClient = await this.computeSha256(file);
            console.log('[offline-queue] SHA-256 (client, sebelum sinkronisasi):',
                hashClient ? hashClient : 'tidak tersedia (secure context?)', '-', meta.nama_dokumen);

            const item = {
                id: crypto.randomUUID(),
                file: file, // Blob asli — inilah keunggulan IndexedDB dibanding localStorage
                hash_client: hashClient, // ★ P3: hash client-side
                temuan_id: meta.temuan_id,
                nama_dokumen: meta.nama_dokumen,
                filename: meta.filename || file.name,
                filetype: meta.filetype || file.type,
                url: meta.url,
                csrf: meta.csrf,
                status: 'pending',
                attempts: 0,
                createdAt: Date.now(),
            };

            const store = await tx(STORE, 'readwrite');
            await requestToPromise(store.put(item));

            // ★ Baris kunci Prioritas 1 — registrasi Background Sync
            const regInfo = await this.registerSync();
            console.log('[offline-queue] Disimpan ke antrean:', item.nama_dokumen,
                '| Background Sync:', regInfo.supported ? 'terdaftar ✓' : 'tidak didukung (fallback online)');

            return item.id;
        },

        /**
         * ★ P1: Daftarkan tiket ke browser —
         * "kalau koneksi pulih (walau aplikasi ditutup), jalankan event sync"
         */
        async registerSync() {
            if (!('serviceWorker' in navigator)) {
                return { supported: false, reason: 'no-service-worker' };
            }
            try {
                const reg = await navigator.serviceWorker.ready;
                if ('sync' in reg) {
                    await reg.sync.register(SYNC_TAG);
                    return { supported: true };
                }
                return { supported: false, reason: 'sync-not-supported' };
            } catch (err) {
                console.warn('[offline-queue] Gagal registrasi Background Sync:', err);
                return { supported: false, reason: err.name };
            }
        },

        /** Daftar item yang belum terkirim (status 'pending') */
        async pending() {
            const store = await tx(STORE, 'readonly');
            const all = await requestToPromise(store.getAll());
            return all.filter((i) => i.status === 'pending')
                      // Skip item yang sedang diproses oleh jalur lain (SW/halaman)
                      // dalam 60 detik terakhir — mencegah upload dobel.
                      .filter((i) => !i.syncingAt || Date.now() - i.syncingAt > 60000)
                      .sort((a, b) => a.createdAt - b.createdAt);
        },

        /** ★ Semua item antrean (pending + failed) — untuk tampilan UI supaya
         *  item gagal tidak "hilang diam-diam" dari tabel */
        async list() {
            const store = await tx(STORE, 'readonly');
            const all = await requestToPromise(store.getAll());
            return all.filter((i) => i.status === 'pending' || i.status === 'failed')
                      .sort((a, b) => a.createdAt - b.createdAt);
        },

        async count() {
            return (await this.pending()).length;
        },

        async get(id) {
            const store = await tx(STORE, 'readonly');
            return requestToPromise(store.get(id));
        },

        /** Hapus dari antrean — dipanggil setelah upload sukses */
        async remove(id) {
            const store = await tx(STORE, 'readwrite');
            await requestToPromise(store.delete(id));
        },

        /** Tandai gagal: naikkan counter attempts; setelah MAX_ATTEMPTS status jadi 'failed' */
        async markFailed(id, maxAttempts = 5) {
            const store = await tx(STORE, 'readwrite');
            const item = await requestToPromise(store.get(id));
            if (!item) return;
            item.attempts = (item.attempts || 0) + 1;
            item.lastErrorAt = Date.now();
            // ★ Lepas klaim — kalau tidak, item "terkunci" dan tidak pernah
            //   diproses ulang oleh siklus sync berikutnya.
            delete item.syncingAt;
            // Item yang gagal berulang (mis. CSRF basi / validasi selalu menolak)
            // tidak boleh menyumbat antrean selamanya — tandai 'failed'
            // agar berhenti dari siklus retry otomatis.
            if (item.attempts >= maxAttempts) {
                item.status = 'failed';
            }
            await requestToPromise(store.put(item));
        },

        /** Tandai sedang diproses (klaim) supaya SW & halaman tidak sync dobel */
        async markSyncing(id) {
            const store = await tx(STORE, 'readwrite');
            const item = await requestToPromise(store.get(id));
            if (!item) return;
            item.syncingAt = Date.now();
            await requestToPromise(store.put(item));
        },

        /** Bersihkan klaim sync (sukses sudah dihapus; gagal kembali 'pending') */
        async clearSyncing(id) {
            const store = await tx(STORE, 'readwrite');
            const item = await requestToPromise(store.get(id));
            if (!item) return;
            delete item.syncingAt;
            await requestToPromise(store.put(item));
        },

        /** Hapus seluruh isi antrean (tombol "Hapus Data Offline") */
        async clearAll() {
            const store = await tx(STORE, 'readwrite');
            await requestToPromise(store.clear());
        },

        /**
         ★ Pulihkan item 'failed' → 'pending' (reset counter).
         Hanya item yang gagalnya sudah lama (> maxAgeMs) yang dipulihkan,
         supaya file yang MEMANG permanen ditolak server (mis. 422) tidak
         dicoba ulang tanpa henti oleh auto-sync tiap 5 detik.
         */
        async resetFailed(maxAgeMs = 300000) {
            const store = await tx(STORE, 'readwrite');
            const all = await requestToPromise(store.getAll());
            let restored = 0;
            for (const item of all) {
                if (item.status === 'failed') {
                    const lastErr = item.lastErrorAt || 0;
                    if (Date.now() - lastErr < maxAgeMs) continue; // masih "panas", biarkan
                    item.status = 'pending';
                    item.attempts = 0;
                    delete item.syncingAt;
                    await requestToPromise(store.put(item));
                    restored++;
                }
            }
            if (restored > 0) {
                console.log(`[offline-queue] ${restored} item gagal dipulihkan ke 'pending'`);
            }
            return restored;
        },

        /**
         * ★ Bersihkan sisa data sistem lama dari localStorage ('offlineUploads').
         * Data lama (base64) TIDAK dimigrasi lagi — sistem kini sepenuhnya
         * memakai IndexedDB. Sisa key hanya dibuang agar tidak memakan kuota
         * storage dan tidak membingungkan audit.
         */
        async cleanupLegacyStorage() {
            try {
                const raw = localStorage.getItem('offlineUploads');
                if (raw !== null) {
                    localStorage.removeItem('offlineUploads');
                    console.warn('[offline-queue] Sisa data lama di localStorage (offlineUploads) dihapus. ' +
                        'Gunakan IndexedDB — data lama yang belum terkirim tidak dipulihkan.');
                }
            } catch (e) {
                /* localStorage bisa diblokir (privacy mode) — abaikan, sistem utama tetap IndexedDB */
            }
            return true;
        },
    };

    window.offlineQueue = offlineQueue;
})();
