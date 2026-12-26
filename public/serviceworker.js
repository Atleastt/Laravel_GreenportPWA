// ✅ GreenPort PWA Service Worker with Offline Upload & Network Simulation
// ★ Naikkan versi setiap kali pola HTML/aset/JS berubah — activate akan menghapus
//   cache versi lama (termasuk salinan offline-queue.js / halaman yang stale).
const CACHE_NAME = 'greenport-pwa-v3';
const urlsToCache = [
    '/',
    '/offline',
    '/bukti-pendukung',
    // CSS/JS hasil build Vite di-cache runtime oleh fetch handler
    // (path file berubah setiap build, tidak bisa di-hardcode di sini)
    '/images/icons/icon-192x192.png',
    '/images/icons/icon-512x512.png'
];

// 🌐 Network Simulation State
let networkConfig = {
    type: 'stable', // stable | offline | intermittent
    bandwidth: 'unlimited',
    disconnectInterval: 10000,
    isDisconnected: false
};

// ⚙️ INSTALL: Cache essential files
self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => cache.addAll(urlsToCache))
    );
    // ★ Aktifkan SW baru segera (jangan tunggu tab lama ditutup)
    self.skipWaiting();
    console.log('✅ Service Worker installed');
});

// 🧹 ACTIVATE: Remove old caches
self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((names) => {
            return Promise.all(
                names.map((name) => {
                    if (name !== CACHE_NAME) {
                        console.log('🧹 Deleting old cache:', name);
                        return caches.delete(name);
                    }
                })
            );
        })
    );
    console.log('✅ Service Worker activated');
    // ★ Kontrol langsung semua tab yang terbuka dengan SW baru
    self.clients.claim();
});

// 📦 FETCH: Handle caching + network simulation
self.addEventListener('fetch', (event) => {
    const { request } = event;

    // ★ Health check (/up) TIDAK boleh disentuh SW/cache — dipakai probe
    //   koneksi oleh halaman; harus selalu langsung ke network.
    if (new URL(request.url).pathname === '/up') {
        return;
    }

    // 🔄 Handle network simulation test requests
    if (request.headers.get('X-Test-Mode') === 'true') {
        event.respondWith(handleTestRequest(request));
        return;
    }

    // 🧠 Cache-first untuk aset (CSS/JS/ikon), network-first untuk halaman (navigasi)
    if (request.mode === 'navigate') {
        // ★ Fix: halaman TIDAK boleh cache-first — kalau iya, saat offline yang
        // tampil adalah salinan HTML lama (data upload terbaru tidak muncul).
        // Network-first: coba server dulu (selalu segar), fallback ke cache saat offline.
        event.respondWith(
            fetch(request).then((response) => {
                if (response && response.status === 200 && response.type === 'basic') {
                    const clone = response.clone();
                    caches.open(CACHE_NAME).then((cache) => cache.put(request, clone));
                }
                return response;
            }).catch(() => {
                return caches.match(request).then((cached) => {
                    if (cached) return cached;
                    if (request.url.includes('/bukti-pendukung')) {
                        return caches.match('/bukti-pendukung');
                    }
                    return caches.match('/offline');
                });
            })
        );
        return;
    }

    if (request.method === 'GET') {
        // ★ CSS/JS (hash build Vite): network-first — online selalu pakai versi
        //   terbaru (mencegah JS/CSS lama nyangkut di cache), offline fallback
        //   ke cache. Font & gambar tetap cache-first + runtime cache.
        const isCode = /\.(css|js)(\?|$)/.test(request.url) || request.url.includes('/build/');

        event.respondWith(
            (async () => {
                try {
                    if (isCode) {
                        // Network-first untuk CSS/JS
                        const fresh = await fetch(request);
                        if (fresh && fresh.status === 200 && fresh.type === 'basic') {
                            const cache = await caches.open(CACHE_NAME);
                            cache.put(request, fresh.clone());
                        }
                        return fresh;
                    }

                    // Cache-first untuk font/gambar/aset lain
                    const cached = await caches.match(request);
                    if (cached) return cached;

                    const fresh = await fetch(request);
                    if (fresh && fresh.status === 200 && fresh.type === 'basic') {
                        const cache = await caches.open(CACHE_NAME);
                        cache.put(request, fresh.clone());
                    }
                    return fresh;
                } catch (err) {
                    // Offline: coba cache dulu sebelum menyerah
                    const cached = await caches.match(request);
                    if (cached) return cached;

                    // Tidak ada di cache:
                    // - Navigasi → fallback halaman cache /offline
                    // - Aset → balas error, jangan HTML (menipu browser)
                    if (request.mode === 'navigate') {
                        const offlinePage = await caches.match('/offline');
                        return offlinePage || new Response('', { status: 504 });
                    }
                    return new Response('', { status: 504, statusText: 'Offline' });
                }
            })()
        );
    }
});

// 📬 MESSAGE: Receive network simulation commands from app
self.addEventListener('message', (event) => {
    if (!event.data || !event.data.type) return;

    switch (event.data.type) {
        case 'RESET_NETWORK':
            networkConfig = { type: 'stable', bandwidth: 'unlimited', isDisconnected: false };
            console.log('🌐 Network reset to stable');
            break;
        case 'ENABLE_OFFLINE':
            networkConfig = { ...networkConfig, type: 'offline', isDisconnected: true };
            console.log('📴 Network set to offline');
            break;
        case 'ENABLE_INTERMITTENT':
            networkConfig = { ...networkConfig, type: 'intermittent', bandwidth: '300kbps' };
            console.log('🌩 Network set to intermittent');
            simulateIntermittentConnectivity();
            break;
    }
});

// 🧪 TEST HANDLER: Simulate stable/intermittent/offline response
async function handleTestRequest(request) {
    const testId = request.headers.get('X-Test-ID');

    switch (networkConfig.type) {
        case 'offline':
            return simulateOfflineResponse(testId);
        case 'intermittent':
            return simulateIntermittentResponse(request, testId);
        default:
            return simulateStableResponse(request, testId);
    }
}

// 📴 Simulate offline: queue the request
function simulateOfflineResponse(testId) {
    saveOfflineRequest({ testId, url: '/api/upload-bukti', timestamp: Date.now() });
    console.log(`📦 Request ${testId} queued (offline)`);

    return new Response(
        JSON.stringify({
            success: false,
            offline: true,
            message: 'Queued for sync when back online',
            testId
        }),
        { status: 200, headers: { 'Content-Type': 'application/json' } }
    );
}

// 🌩 Simulate intermittent connectivity
async function simulateIntermittentResponse(request, testId) {
    const disconnected = Math.random() < 0.5;
    if (disconnected || networkConfig.isDisconnected) {
        console.log(`⚠️ Intermittent drop for request ${testId}`);
        return simulateOfflineResponse(testId);
    }
    return simulateStableResponse(request, testId);
}

// ⚡ Simulate stable (online)
async function simulateStableResponse(request, testId) {
    try {
        const response = await fetch(request);
        console.log(`✅ Request ${testId} succeeded`);
        return response;
    } catch {
        return new Response(
            JSON.stringify({ success: true, message: 'Simulated success', testId }),
            { headers: { 'Content-Type': 'application/json' } }
        );
    }
}

// 🔁 Intermittent toggle timer
function simulateIntermittentConnectivity() {
    setInterval(() => {
        if (networkConfig.type === 'intermittent') {
            networkConfig.isDisconnected = !networkConfig.isDisconnected;
            console.log('🌐 Intermittent status:', networkConfig.isDisconnected ? 'DISCONNECTED' : 'CONNECTED');
        }
    }, networkConfig.disconnectInterval);
}

// 💾 IndexedDB: Save offline requests — FIXED: pakai native IndexedDB API
async function saveOfflineRequest(data) {
    return new Promise(async (resolve, reject) => {
        try {
            const db = await openDB();
            const tx = db.transaction('offlineRequests', 'readwrite');
            const store = tx.objectStore('offlineRequests');
            const req = store.add(data);

            req.onsuccess = () => {
                console.log('💾 Data offline tersimpan:', data);
                resolve();
            };
            req.onerror = () => {
                console.error('❌ Gagal simpan data offline:', req.error);
                reject(req.error);
            };
        } catch (err) {
            console.error('❌ openDB error:', err);
            reject(err);
        }
    });
}

// 🏦 Open IndexedDB
async function openDB() {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open('PWAOfflineDB', 1);
        request.onupgradeneeded = (e) => {
            const db = e.target.result;
            if (!db.objectStoreNames.contains('offlineRequests')) {
                db.createObjectStore('offlineRequests', { keyPath: 'testId' });
            }
        };
        request.onsuccess = (e) => resolve(e.target.result);
        request.onerror = () => reject(request.error);
    });
}

// 🔄 Background Sync
// Tag 'sync-uploads' dipicu oleh reg.sync.register('sync-uploads') di offline-queue.js
// saat pengguna menyimpan dokumen offline. Browser menembakkan event ini begitu
// koneksi pulih — bahkan jika aplikasi/tab sudah ditutup (didukung Chromium).
self.addEventListener('sync', (event) => {
    if (event.tag === 'sync-uploads') {
        console.log('🔄 Background Sync triggered — memproses antrean upload');
        event.waitUntil(
            Promise.all([
                processUploadQueue(),      // ← antrean dokumen asli (GreenportOfflineDB)
                processOfflineRequests(),  // ← antrean test-mode (PWAOfflineDB, fitur testing)
            ]).catch((err) => {
                console.error('❌ Sync gagal, browser akan mencoba ulang:', err);
                // Throw agar browser menjadwalkan retry Background Sync otomatis
                throw err;
            })
        );
    }
});

// 📤 Process antrean dokumen asli dari GreenportOfflineDB (offline-queue.js)
// Mengirim setiap dokumen (Blob asli) ke endpoint upload, satu per satu.
// Sukses → hapus dari antrean; Gagal → attempts++ (ditandai untuk retry).
async function processUploadQueue() {
    const db = await openUploadDB();
    const store = db.transaction('uploads', 'readonly').objectStore('uploads');
    const all = await new Promise((resolve, reject) => {
        const req = store.getAll();
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
    });

    const items = all.filter((i) => i.status === 'pending')
                     // Skip item yang sedang diproses halaman (klaim 60 detik)
                     .filter((i) => !i.syncingAt || Date.now() - i.syncingAt > 60000)
                     .sort((a, b) => a.createdAt - b.createdAt);
    console.log(`📤 [upload-queue] ${items.length} dokumen menunggu sinkronisasi`);

    let failedCount = 0;
    let networkFailed = false;
    let successCount = 0;
    for (const item of items) {
        try {
            // Klaim item dulu supaya halaman tidak ikut memproses item yang sama
            await claimUploadItem(item.id);

            const fd = new FormData();
            if (item.csrf) fd.append('_token', item.csrf);
            fd.append('temuan_id', item.temuan_id);
            fd.append('nama_dokumen', item.nama_dokumen);
            fd.append('file', item.file, item.filename);
            // ★ P3: hash yang dihitung browser saat file masuk antrean
            if (item.hash_client) fd.append('hash_client', item.hash_client);

            let res = await fetch(item.url, {
                method: 'POST',
                body: fd,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });

            // ★ 419 = CSRF basi (token disimpan saat offline). Ambil token segar
            //   dari server (GET /csrf-token tidak butuh CSRF) lalu coba 1x lagi —
            //   jadi dokumen bisa tersinkron walau tab ditutup selamanya.
            if (res.status === 419) {
                console.warn('⚠️ [upload-queue] CSRF expired, ambil token segar...');
                try {
                    const tokenRes = await fetch('/csrf-token', { cache: 'no-store' });
                    if (tokenRes.ok) {
                        const data = await tokenRes.json();
                        fd.set('_token', data.token);
                        res = await fetch(item.url, {
                            method: 'POST',
                            body: fd,
                            headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        });
                    }
                } catch (e) { /* token tidak terjangkau — biarkan gagal normal */ }
            }

            if (res.ok) {
                await deleteUploadItem(item.id);
                successCount++;
                // ★ P3: laporkan hasil verifikasi integritas dari server
                let integritas = '(tanpa hash client)';
                try {
                    const j = await res.clone().json();
                    if (j.integrity) {
                        integritas = j.integrity.status === 'verified'
                            ? `TERVERIFIKASI ✓ (hash client = server: ${j.integrity.hash_server?.slice(0, 16)}…)`
                            : `status: ${j.integrity.status}`;
                    }
                } catch (e) { /* response bukan JSON — abaikan */ }
                console.log('✅ [upload-queue] Tersinkron:', item.nama_dokumen, '| Integritas SHA-256:', integritas);
            } else {
                await markUploadFailed(item.id);
                failedCount++;
                console.warn(`❌ [upload-queue] Ditolak server (${res.status}):`, item.nama_dokumen);
            }
        } catch (err) {
            // ★ Fix: error jaringan (offline) tidak dihitung attempt — item tetap
            // 'pending' dan otomatis dicoba lagi saat koneksi pulih.
            await clearUploadClaim(item.id);
            networkFailed = true;
            console.warn('❌ [upload-queue] Gagal (jaringan?):', item.nama_dokumen, err);
        }
    }

    // ★ Beri tahu tab yang terbuka bahwa ada dokumen baru masuk DB —
    //   supaya halaman reload otomatis (menampilkan daftar resmi terbaru).
    if (successCount > 0) {
        await notifyClients({ type: 'UPLOADS_SYNCED', count: successCount });
    }

    // ★ Hanya lempar error (→ browser menjadwalkan retry Background Sync)
    //   kalau kegagalannya karena JARINGAN. Penolakan server (419/422) jangan
    //   dipakai untuk trigger retry tanpa akhir — item tetap di antrean dan
    //   akan diproses siklus berikutnya.
    if (networkFailed && failedCount === 0) {
        throw new Error('Semua upload gagal karena jaringan');
    }

    // Jika masih ada yang gagal, lempar error agar Background Sync
    // dijadwalkan ulang oleh browser (retry otomatis).
    if (failedCount > 0) {
        throw new Error(`${failedCount} upload gagal saat sync`);
    }
}

// 🏦 Open IndexedDB antrean dokumen (GreenportOfflineDB dari offline-queue.js)
function openUploadDB() {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open('GreenportOfflineDB', 1);
        // ★ Fix: tanpa onupgradeneeded, kalau SW membuka DB sebelum halaman
        // pernah membuatnya, store 'uploads' tidak ada → getAll exception →
        // sync gagal terus (stuck).
        request.onupgradeneeded = (event) => {
            const db = event.target.result;
            if (!db.objectStoreNames.contains('uploads')) {
                const store = db.createObjectStore('uploads', { keyPath: 'id' });
                store.createIndex('createdAt', 'createdAt');
                store.createIndex('status', 'status');
            }
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
}

// ★ Kirim pesan ke semua tab terbuka (mis. minta halaman sync ulang dengan token segar)
async function notifyClients(message) {
    const clientList = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    clientList.forEach((client) => client.postMessage(message));
}

async function deleteUploadItem(id) {
    const db = await openUploadDB();
    const store = db.transaction('uploads', 'readwrite').objectStore('uploads');
    return new Promise((resolve, reject) => {
        const req = store.delete(id);
        req.onsuccess = () => resolve();
        req.onerror = () => reject(req.error);
    });
}

async function markUploadFailed(id) {
    const db = await openUploadDB();
    const store = db.transaction('uploads', 'readwrite').objectStore('uploads');
    return new Promise((resolve, reject) => {
        const req = store.get(id);
        req.onsuccess = () => {
            const item = req.result;
            if (item) {
                item.attempts = (item.attempts || 0) + 1;
                item.lastErrorAt = Date.now();
                delete item.syncingAt; // lepas klaim
                // Cap retry: setelah 10x gagal, tandai 'failed' agar berhenti
                // dari siklus Background Sync yang tak berujung (stuck).
                if (item.attempts >= 10) item.status = 'failed';
                const put = store.put(item);
                put.onsuccess = () => resolve();
                put.onerror = () => reject(put.error);
            } else {
                resolve();
            }
        };
        req.onerror = () => reject(req.error);
    });
}

// ★ Klaim item sebelum dikirim (syncingAt) — cegah SW & halaman upload dobel
async function claimUploadItem(id) {
    const db = await openUploadDB();
    const store = db.transaction('uploads', 'readwrite').objectStore('uploads');
    return new Promise((resolve, reject) => {
        const req = store.get(id);
        req.onsuccess = () => {
            const item = req.result;
            if (item) {
                item.syncingAt = Date.now();
                const put = store.put(item);
                put.onsuccess = () => resolve();
                put.onerror = () => reject(put.error);
            } else {
                resolve();
            }
        };
        req.onerror = () => reject(req.error);
    });
}

// ★ Lepas klaim tanpa menghitung attempt (dipakai saat error jaringan)
async function clearUploadClaim(id) {
    const db = await openUploadDB();
    const store = db.transaction('uploads', 'readwrite').objectStore('uploads');
    return new Promise((resolve, reject) => {
        const req = store.get(id);
        req.onsuccess = () => {
            const item = req.result;
            if (item) {
                delete item.syncingAt;
                const put = store.put(item);
                put.onsuccess = () => resolve();
                put.onerror = () => reject(put.error);
            } else {
                resolve();
            }
        };
        req.onerror = () => reject(req.error);
    });
}
// 🚀 Process offline queue when back online — FIXED: pakai native IndexedDB API
async function processOfflineRequests() {
    return new Promise(async (resolve, reject) => {
        try {
            const db = await openDB();
            const tx = db.transaction('offlineRequests', 'readonly');
            const store = tx.objectStore('offlineRequests');
            const getAllReq = store.getAll();

            getAllReq.onsuccess = async () => {
                const all = getAllReq.result;
                console.log(`🔄 Processing ${all.length} offline request(s)`);

                for (const item of all) {
                    try {
                        const res = await fetch(item.url, { method: 'POST' });
                        if (res.ok) {
                            await deleteOfflineRequest(db, item.testId);
                            console.log(`✅ Synced offline request ${item.testId}`);
                        }
                    } catch (err) {
                        console.warn(`❌ Sync failed for ${item.testId}:`, err);
                    }
                }
                resolve();
            };

            getAllReq.onerror = () => {
                console.error('❌ Gagal baca offline requests:', getAllReq.error);
                reject(getAllReq.error);
            };
        } catch (err) {
            console.error('❌ processOfflineRequests error:', err);
            reject(err);
        }
    });
}

// 🗑️ Delete synced offline request — FIXED: extracted jadi fungsi terpisah
async function deleteOfflineRequest(db, testId) {
    return new Promise((resolve, reject) => {
        const tx = db.transaction('offlineRequests', 'readwrite');
        const store = tx.objectStore('offlineRequests');
        const req = store.delete(testId);

        req.onsuccess = () => {
            console.log(`🗑️ Request ${testId} dihapus dari queue`);
            resolve();
        };
        req.onerror = () => {
            console.error(`❌ Gagal hapus request ${testId}:`, req.error);
            reject(req.error);
        };
    });
}
