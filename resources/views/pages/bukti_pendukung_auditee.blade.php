<x-app-layout>
    <!-- Peta temuan_id → kode_temuan untuk baris dokumen offline (di luar x-data
         supaya tanda kutip JSON tidak merusak atribut x-data) -->
    <script>window.temuanKodes = @json($temuans->pluck('kode_temuan', 'id'));</script>
    <div x-data="{
        uploadModalOpen: false,
        deleteModalOpen: false,
        itemToDelete: null,
        // Base URL untuk hapus dokumen
        baseUrl: '{{ url('bukti-pendukung') }}',
        // Array metadata dokumen di antrean offline (IndexedDB) — diisi via refreshQueue()
        offlineUploads: [],
        // Peta temuan_id → kode_temuan (diisi dari window.temuanKodes, lihat script di bawah)
        temuanKodes: window.temuanKodes || {},
        // State untuk sync
        isSyncing: false,
        // Status online/offline (hanya untuk auditee)
        isOnline: {{ auth()->user()->hasRole('Auditee') ? 'navigator.onLine' : 'true' }},
        // Debug mode untuk testing
        debugMode: false,
        simulateOffline: false,
        // Flag untuk mengetahui apakah user adalah auditee
        isAuditee: {{ auth()->user()->hasRole('Auditee') ? 'true' : 'false' }},
        notification: { show: false, message: '' },
        showNotification(message) {
            this.notification.message = message;
            this.notification.show = true;
            setTimeout(() => this.notification.show = false, 5000);
        },
        // Refresh daftar & jumlah dokumen di antrean IndexedDB (untuk UI)
        async refreshQueue() {
            if (!this.isAuditee || typeof offlineQueue === 'undefined') return;
            try {
                // Tampilkan pending + failed, tapi tetap ada indikator statusnya.
                // Fallback ke pending() jika JS versi lama (belum punya list()).
                const items = typeof offlineQueue.list === 'function'
                    ? await offlineQueue.list()
                    : await offlineQueue.pending();
                // Simpan metadata saja (tanpa blob) untuk keperluan tampilan
                this.offlineUploads = items.map(({ id, nama_dokumen, filename, filetype, temuan_id, createdAt, attempts, status }) =>
                    ({ id, nama_dokumen, filename, filetype, temuan_id, createdAt, attempts, status }));
            } catch (e) {
                console.error('refreshQueue gagal:', e);
                this.offlineUploads = [];
            }
        },
        // Simpan data form offline ke antrean IndexedDB (hanya untuk auditee)
        // + daftarkan Background Sync agar terkirim otomatis saat online
        async saveOffline(formData) {
            if (!this.isAuditee) {
                console.log('Offline save not available for non-auditee users');
                return;
            }

            const file = formData.get('file');
            const id = await offlineQueue.save(file, {
                temuan_id: formData.get('temuan_id'),
                nama_dokumen: formData.get('nama_dokumen'),
                filename: file.name,
                filetype: file.type,
                url: '{{ route('bukti-pendukung.store') }}',
                csrf: '{{ csrf_token() }}',
            });
            await this.refreshQueue();
            console.log('Saved offline upload to IndexedDB queue, id:', id, '| total:', this.offlineUploads.length);
        },
        // Tangani submit form upload
        async submitUpload(event) {
            event.preventDefault();
            console.log('submitUpload triggered', 'online:', this.isOnline);
            const form = event.target;
            const formData = new FormData(form);

            // ★ Validasi file di sisi klien — berlaku juga saat offline, supaya
            // dokumen yang tidak akan pernah lolos validasi server tidak
            // menumpuk di antrean IndexedDB.
            const file = formData.get('file');
            if (file && file.size > 0) {
                const ekstensiValid = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'jpg', 'jpeg', 'png'];
                const ekstensi = (file.name.split('.').pop() || '').toLowerCase();
                if (!ekstensiValid.includes(ekstensi)) {
                    this.showNotification('Format file tidak didukung. Gunakan PDF, DOC, DOCX, XLS, XLSX, JPG, atau PNG.');
                    return;
                }
                if (file.size > 10 * 1024 * 1024) {
                    this.showNotification('Ukuran file melebihi batas 10MB.');
                    return;
                }
            }
            
            // Debug form data
            console.log('Form data:');
            for (let [key, value] of formData.entries()) {
                console.log(key, value);
            }
            
            if (this.isOnline && !this.simulateOffline) {
                console.log('Device is online, attempting direct upload...');
                // ★ P3: hash client-side juga untuk upload online — integritas
                // end-to-end (browser → server) konsisten dengan jalur offline
                const file = formData.get('file');
                if (file && file.size > 0 && typeof offlineQueue !== 'undefined') {
                    const hash = await offlineQueue.computeSha256(file);
                    if (hash) formData.append('hash_client', hash);
                    console.log('SHA-256 (client, upload online):', hash);
                }
                fetch(form.action, { 
                    method: 'POST', 
                    body: formData,
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                })
                .then(response => {
                    console.log('Upload response status:', response.status);
                    if (response.ok) {
                        this.showNotification('Dokumen berhasil diunggah!');
                        this.uploadModalOpen = false;
                        setTimeout(() => {
                            window.location.reload();
                        }, 1000);
                    } else {
                        console.log('Upload failed, response not ok');
                        this.showNotification('Gagal upload, coba lagi.');
                    }
                })
                .catch(error => {
                    console.log('Upload failed with error:', error);
                    if (this.isAuditee) {
                        this.showNotification('Gagal koneksi, data disimpan offline.');
                        this.saveOffline(formData);
                    } else {
                        this.showNotification('Gagal upload, coba lagi.');
                    }
                    this.uploadModalOpen = false;
                    this.$refs.uploadForm.reset();
                });
            } else {
                console.log('Device is offline, saving data offline...');
                if (this.isAuditee) {
                    this.showNotification('Anda offline, data disimpan dan akan dikirim saat online.');
                    this.saveOffline(formData);
                } else {
                    this.showNotification('Tidak dapat upload saat offline.');
                }
                this.uploadModalOpen = false;
                this.$refs.uploadForm.reset();
            }
        },
        // ★ Hapus dokumen DB via fetch — tanpa reload halaman;
        // baris tabel dihilangkan langsung + notifikasi sukses
        deleteDocument(id, evt) {
            const form = evt.target.closest('form');
            const fd = new FormData(form); // sudah berisi _token & _method=DELETE
            this.deleteModalOpen = false;
            fetch(this.baseUrl + '/' + id, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(r => {
                    if (r.ok) {
                        const row = document.getElementById('doc-row-' + id);
                        if (row) row.remove();
                        this.showNotification('Dokumen berhasil dihapus');
                    } else {
                        this.showNotification('Gagal menghapus dokumen, coba lagi.');
                    }
                })
                .catch(() => {
                    this.showNotification('Gagal koneksi, coba lagi.');
                });
        },
        // ★ Detail dokumen offline (dari antrean IndexedDB)
        offlineDetail: null,
        async openOfflineDetail(u) {
            // Ambil item lengkap (termasuk blob) untuk tahu ukuran file
            const item = await offlineQueue.get(u.id);
            this.offlineDetail = {
                ...u,
                size: item && item.file ? item.file.size : null,
            };
        },
        // ★ Konfirmasi hapus dokumen offline (modal, bukan confirm() bawaan)
        offlineDeleteItem: null,
        offlineClearConfirm: false,
        openOfflineDelete(u) {
            this.offlineDeleteItem = u;
        },
        confirmDeleteOffline() {
            const u = this.offlineDeleteItem;
            if (!u) return;
            offlineQueue.remove(u.id).then(() => this.refreshQueue());
            this.offlineDeleteItem = null;
            this.showNotification('Dokumen dihapus dari antrean offline');
        },
        confirmClearOffline() {
            offlineQueue.clearAll().then(() => this.refreshQueue());
            this.offlineClearConfirm = false;
            this.showNotification('Seluruh antrean offline dihapus');
        },
        // Sinkronisasi upload offline saat online (hanya untuk auditee)
        async syncOfflineUploads() {
            if (!this.isAuditee) {
                console.log('Offline sync not available for non-auditee users');
                return;
            }
            // ★ Guard: cegah sync bertumpuk (interval 30s + event online + focus)
            if (this.isSyncing) {
                console.log('SYNC SKIPPED - already syncing');
                return;
            }

            console.log('=== SYNC OFFLINE UPLOADS STARTED ===');
            console.log('isOnline:', this.isOnline);
            console.log('simulateOffline:', this.simulateOffline);
            console.log('offlineUploads count:', this.offlineUploads.length);
            console.log('offlineUploads data:', this.offlineUploads);
            
            if (!this.isOnline || this.simulateOffline) {
                console.log('SYNC SKIPPED - Device is offline or simulating offline');
                return;
            }

            // Ambil antrean dari IndexedDB (berisi Blob file asli)
            // ★ Pulihkan dulu item 'failed' supaya diadili ulang saat online
            await offlineQueue.resetFailed();
            const uploads = await offlineQueue.pending();
            if (!uploads.length) {
                await this.refreshQueue();
                console.log('SYNC SKIPPED - No offline uploads to sync');
                return;
            }

            // Set loading state
            this.isSyncing = true;
            console.log('=== STARTING SYNC PROCESS (antrean IndexedDB) ===');
            console.log('Uploads to process:', uploads.length);
            let successCount = 0;
            const failedIds = [];

            try {
                for (let i = 0; i < uploads.length; i++) {
                    const u = uploads[i];
                    console.log(`--- Processing upload ${i + 1}/${uploads.length} ---`);

                    // Klaim item supaya Service Worker tidak ikut memproses item yang sama
                    await offlineQueue.markSyncing(u.id);

                    try {
                        const fd = new FormData();
                        fd.append('_token', u.csrf || '{{ csrf_token() }}');
                        fd.append('temuan_id', u.temuan_id);
                        fd.append('nama_dokumen', u.nama_dokumen);
                        fd.append('file', u.file, u.filename); // Blob asli dari antrean
                        // ★ P3: hash client-side dari antrean IndexedDB
                        if (u.hash_client) fd.append('hash_client', u.hash_client);

                        console.log('Sending POST request to:', u.url || '{{ route('bukti-pendukung.store') }}');

                        let response = await fetch(u.url || '{{ route('bukti-pendukung.store') }}', {
                            method: 'POST',
                            body: fd,
                            headers: {
                                'X-Requested-With': 'XMLHttpRequest'
                            }
                        });

                        // ★ Fix bug stuck: 419 = CSRF token basi (disimpan saat offline,
                        // sesi berikutnya token berubah). Ambil token segar lalu coba 1x lagi.
                        if (response.status === 419) {
                            console.warn('⚠️ CSRF expired (419), mengambil token segar...');
                            const tokenRes = await fetch('{{ route('csrf.token') }}', {
                                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                                cache: 'no-store',
                            });
                            if (tokenRes.ok) {
                                const data = await tokenRes.json();
                                fd.set('_token', data.token);
                                response = await fetch(u.url || '{{ route('bukti-pendukung.store') }}', {
                                    method: 'POST',
                                    body: fd,
                                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                                });
                            }
                        }

                        console.log('Response status:', response.status);
                        console.log('Response ok:', response.ok);

                        if (response.ok) {
                            successCount++;
                            await offlineQueue.remove(u.id); // bersihkan dari antrean
                            // ★ P3: laporkan hasil verifikasi integritas dari server
                            let integritas = '(tanpa hash client)';
                            try {
                                const j = await response.clone().json();
                                if (j.integrity) {
                                    integritas = j.integrity.status === 'verified'
                                        ? `TERVERIFIKASI ✓ (hash client = server: ${j.integrity.hash_server?.slice(0, 16)}…)`
                                        : `status: ${j.integrity.status}`;
                                }
                            } catch (e) { /* response bukan JSON — abaikan */ }
                            console.log('✅ Upload SUCCESS for:', u.nama_dokumen, '| Integritas SHA-256:', integritas);
                            this.showNotification(`Berhasil upload: ${u.nama_dokumen}`);

                            // Delay antar upload untuk menghindari overload server
                            if (i < uploads.length - 1) {
                                console.log('Waiting 500ms before next upload...');
                                await new Promise(resolve => setTimeout(resolve, 500));
                            }
                        } else {
                            console.error('❌ Upload FAILED for:', u.nama_dokumen, 'Status:', response.status);
                            const responseText = await response.text();
                            console.error('Response text:', responseText);
                            await offlineQueue.markFailed(u.id);
                            failedIds.push(u.id);
                        }
                    } catch (e) {
                        console.error('❌ Upload ERROR for:', u.nama_dokumen, 'Error:', e);
                        // ★ Fix: error jaringan (offline) TIDAK dihitung attempt —
                        // biarkan status tetap 'pending' agar otomatis dicoba ulang
                        // saat online. Hanya penolakan server yang mengurangi retry.
                        await offlineQueue.clearSyncing(u.id);
                        failedIds.push(u.id);
                    }
                }
            } finally {
                // Reset loading state
                this.isSyncing = false;
                await this.refreshQueue();
                console.log('=== SYNC PROCESS COMPLETED ===');
            }

            console.log('SYNC RESULTS:');
            console.log('- Success count:', successCount);
            console.log('- Failed count:', failedIds.length);

            if (failedIds.length > 0) {
                console.log('⚠️ Some uploads failed, kept in IndexedDB queue for retry');
                this.showNotification(`${successCount} berhasil, ${failedIds.length} gagal. Akan coba lagi nanti.`);
            } else {
                console.log('✅ All uploads successful, queue cleared');
                if (successCount > 0) {
                    this.showNotification(`Semua ${successCount} dokumen berhasil disinkronkan!`);
                    console.log('Reloading page in 2 seconds...');
                    // Reload halaman setelah semua upload berhasil
                    setTimeout(() => {
                        window.location.reload();
                    }, 2000);
                }
            }

            console.log('Updated offlineUploads count:', this.offlineUploads.length);
            console.log('=== SYNC OFFLINE UPLOADS FINISHED ===');
        }
    }" x-init="async () => {
        @if (session('success'))
            this.showNotification('{{ session('success') }}');
        @endif
        
        // Load antrean offline (hanya untuk auditee)
        if (this.isAuditee) {
            // Bersihkan sisa data sistem lama dari localStorage (sekali saja, jika ada)
            await offlineQueue.cleanupLegacyStorage();

            // Muat daftar & jumlah dokumen dari antrean IndexedDB
            await this.refreshQueue();
            console.log('Loaded offline queue from IndexedDB:', this.offlineUploads);

            // Coba sinkronisasi jika ada data offline
            console.log('=== INITIAL SYNC CHECK ===');
            console.log('Initial queue count:', this.offlineUploads.length);
            console.log('Initial isOnline:', this.isOnline);

            if (this.offlineUploads.length > 0 && this.isOnline) {
                console.log('Found offline uploads, scheduling initial sync...');
                setTimeout(() => {
                    console.log('Executing initial sync...');
                    this.syncOfflineUploads();
                }, 2000);
            } else {
                console.log('No initial sync needed');
            }
        }
        
        // Store reference ke instance ini untuk event listener
        const self = this;
        
        // Event listener untuk online/offline status (hanya untuk auditee)
        if (this.isAuditee) {
            window.addEventListener('online', () => {
                console.log('=== DEVICE ONLINE EVENT TRIGGERED ===');
                console.log('Offline uploads count:', self.offlineUploads.length);
                self.isOnline = true;
                
                if (self.offlineUploads.length > 0) {
                    self.showNotification('Kembali online! Menyinkronkan data...');
                    console.log('Scheduling sync in 2 seconds...');
                    setTimeout(() => {
                        console.log('Executing scheduled sync...');
                        self.syncOfflineUploads();
                    }, 2000);
                } else {
                    console.log('No offline uploads to sync');
                    self.showNotification('Kembali online!');
                }
            });
            
            window.addEventListener('offline', () => {
                console.log('=== DEVICE OFFLINE EVENT TRIGGERED ===');
                self.isOnline = false;
                self.showNotification('Mode offline aktif');
            });
            
            // Auto sync ketika halaman kembali focus (user kembali ke tab)
            window.addEventListener('focus', () => {
                if (self.isOnline && self.offlineUploads.length > 0) {
                    console.log('Page focused and online, checking for offline uploads...');
                    setTimeout(() => self.syncOfflineUploads(), 1000);
                }
            });
            
            // ★ Mesin otomasi (probe /up + sync otomatis) dipindah ke script
            //   terpisah di bawah halaman (di luar Alpine) agar lebih andal —
            //   lihat blok MESIN OTOMASI SINKRONISASI.

            // Periodic sync check (setiap 30 detik)
            setInterval(() => {
                if (self.isOnline && self.offlineUploads.length > 0) {
                    console.log('Periodic sync check...');
                    self.syncOfflineUploads();
                }
            }, 30000);

            // ★ Fix bug stuck: SW melaporkan CSRF basi (419) — ambil token segar & sync ulang
            navigator.serviceWorker.addEventListener('message', (event) => {
                if (event.data && event.data.type === 'CSRF_EXPIRED') {
                    console.log('=== SW melaporkan CSRF expired, sync ulang dengan token segar ===');
                    self.syncOfflineUploads();
                }
            });
        }
    }">
        <div class="py-12">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">

                <!-- Page Header -->
                <div class="flex justify-between items-center mb-6">
                    <h1 class="text-2xl font-bold text-gray-800">Bukti Pendukung Audit</h1>
                    <div class="flex items-center space-x-4">
                        @role('Auditee')
                        <!-- Status Online/Offline -->
                        <div class="flex items-center px-2 py-1 rounded-md text-sm"
                             :class="isOnline ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'">
                            <div class="w-2 h-2 rounded-full mr-2"
                                 :class="isOnline ? 'bg-green-500' : 'bg-red-500'"></div>
                            <span x-text="isOnline ? 'Online' : 'Offline'"></span>
                        </div>
                        
                        <!-- Offline Upload Indicator & Hapus Data Offline
                             ★ Sinkronisasi otomatis (probe /up + Background Sync) —
                             badge & tombol selalu tampil selama ada antrean -->
                        <div x-show="offlineUploads.length > 0" class="flex items-center space-x-2">
                            <div class="flex items-center px-3 py-2 rounded-md text-sm"
                                 :class="isSyncing ? 'bg-blue-100 text-blue-800' : 'bg-orange-100 text-orange-800'">
                                <svg x-show="isSyncing" class="animate-spin w-4 h-4 mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                                <span x-text="isSyncing ? 'Sedang menyinkron...' : offlineUploads.length + ' dokumen menunggu'"></span>
                            </div>
                            <button
                                @click="offlineClearConfirm = true"
                                class="px-3 py-2 bg-red-600 text-white text-sm rounded-md hover:bg-red-700 flex items-center">
                                Hapus Data Offline
                            </button>
                        </div>

                        @endrole
                        
                        @role('Auditee')
                        <button @click="uploadModalOpen = true; $nextTick(() => $refs.uploadForm.reset())"
                        class="inline-flex items-center px-4 py-2 bg-emerald-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-emerald-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-emerald-500 disabled:opacity-25 transition ease-in-out duration-150">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                        </svg>
                        Unggah Dokumen                        </button>
                        @endrole
                    </div>
                </div>

                <!-- Success Notification -->
                <div x-show="notification.show" x-transition:enter="transition ease-out duration-300"
                    x-transition:enter-start="opacity-0 transform translate-y-2"
                    x-transition:enter-end="opacity-100 transform translate-y-0"
                    x-transition:leave="transition ease-in duration-300"
                    x-transition:leave-start="opacity-100 transform translate-y-0"
                    x-transition:leave-end="opacity-0 transform translate-y-2"
                    class="mb-6 bg-green-100 border-l-4 border-green-500 text-green-700 p-4 rounded-md shadow-md"
                    role="alert" x-cloak>
                    <div class="flex">
                        <div class="py-1">
                            <svg class="h-6 w-6 text-green-500 mr-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                        </div>
                        <div>
                            <p class="font-bold">Berhasil!</p>
                            <p class="text-sm" x-text="notification.message"></p>
                        </div>
                    </div>
                </div>

                <!-- Table Card -->
                <div class="bg-white overflow-hidden shadow-md sm:rounded-lg">
                    <div class="p-6 bg-white border-b border-gray-200">
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Nama Dokumen</th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Terkait Temuan</th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Tanggal Unggah</th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                        <th scope="col" class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    @forelse ($documents as $doc)
                                        <tr id="doc-row-{{ $doc->id }}" class="hover:bg-gray-50">
                                            <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">{{ $doc->nama_dokumen }}</td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600">{{ $doc->temuan->kode_temuan ?? 'N/A' }}</td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600">{{ $doc->created_at->format('d M Y') }}</td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm">
                                                <span @class([
                                                    'px-2 inline-flex text-xs leading-5 font-semibold rounded-full',
                                                    'bg-green-100 text-green-800' => $doc->status == 'terverifikasi',
                                                    'bg-yellow-100 text-yellow-800' => $doc->status == 'menunggu verifikasi',
                                                    'bg-red-100 text-red-800' => $doc->status == 'revisi',
                                                ])>
                                                    {{ ucfirst(str_replace('_', ' ', $doc->status)) }}
                                                </span>
                                                @php
                                                    // ★ P3: badge integritas SHA-256 (hasil verifikasi hash client vs server)
                                                    $integrityBadges = [
                                                        'verified'   => ['Terverifikasi SHA-256 ✓', 'bg-emerald-100 text-emerald-800'],
                                                        'mismatch'   => ['Integritas gagal ✗', 'bg-red-100 text-red-800'],
                                                        'pending'    => ['Integritas: menunggu', 'bg-gray-100 text-gray-600'],
                                                        'unverified' => null, // upload online biasa — tidak ditandai
                                                    ];
                                                    $integrityBadge = $integrityBadges[$doc->integrity_status ?? 'unverified'] ?? null;
                                                @endphp
                                                @if ($integrityBadge)
                                                    <span class="ml-1 px-2 inline-flex text-xs leading-5 font-semibold rounded-full {{ $integrityBadge[1] }}">
                                                        {{ $integrityBadge[0] }}
                                                    </span>
                                                @endif
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                                <div class="flex items-center justify-end space-x-3">
                                                    @role('Auditor')
                                                        <form method="POST" action="{{ route('bukti-pendukung.approve', $doc->id) }}">
                                                            @csrf
                                                            @method('PATCH')
                                                            <button type="submit" class="text-green-500 hover:text-green-700" title="Terverifikasi">
                                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                                                    <path d="M5 13l4 4L19 7" />
                                                                </svg>
                                                            </button>
                                                        </form>
                                                        <form method="POST" action="{{ route('bukti-pendukung.reject', $doc->id) }}">
                                                            @csrf
                                                            @method('PATCH')
                                                            <button type="submit" class="text-red-500 hover:text-red-700" title="Kembalikan Revisi">
                                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                                                    <path d="M6 18L18 6M6 6l12 12" />
                                                                </svg>
                                                            </button>
                                                        </form>
                                                    @endrole
                                                    <a href="{{ route('bukti-pendukung.show', $doc->id) }}" target="_blank" class="text-gray-400 hover:text-emerald-600" title="Lihat">
                                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                                                            <path d="M10 12a2 2 0 100-4 2 2 0 000 4z" />
                                                            <path fill-rule="evenodd" d="M.458 10C1.732 5.943 5.522 3 10 3s8.268 2.943 9.542 7c-1.274 4.057-5.022 7-9.542 7S1.732 14.057.458 10zM14 10a4 4 0 11-8 0 4 4 0 018 0z" clip-rule="evenodd" />
                                                        </svg>
                                                    </a>
                                                    <button @click="deleteModalOpen = true; itemToDelete = {{ $doc->id }}" class="text-gray-400 hover:text-red-600" title="Hapus">
                                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                                                            <path fill-rule="evenodd" d="M9 2a1 1 0 00-.894.553L7.382 4H4a1 1 0 000 2v10a2 2 0 002 2h8a2 2 0 002-2V6a1 1 0 100-2h-3.382l-.724-1.447A1 1 0 0011 2H9zM7 8a1 1 0 012 0v6a1 1 0 11-2 0V8zm4 0a1 1 0 012 0v6a1 1 0 11-2 0V8z" clip-rule="evenodd" />
                                                        </svg>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="5" class="text-center py-10">
                                                <div class="flex flex-col items-center text-gray-500">
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-12 w-12 mb-2 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                    </svg>
                                                    <h3 class="text-lg font-semibold">Belum Ada Dokumen</h3>
                                                    <p class="text-sm">Silakan unggah dokumen bukti pendukung pertama Anda.</p>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforelse

                                    <!-- ★ Dokumen di antrean offline (IndexedDB) — tampil saat offline
                                         tanpa perlu refresh, dengan aksi detail & hapus sendiri -->
                                    <template x-for="u in offlineUploads" :key="u.id">
                                        <tr class="hover:bg-gray-50 bg-orange-50/40 border-l-4 border-orange-300">
                                            <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">
                                                <span x-text="u.nama_dokumen"></span>
                                                <span class="block text-xs text-orange-600" x-text="'Tersimpan lokal · ' + u.filename"></span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"
                                                x-text="temuanKodes[u.temuan_id] || ('#' + u.temuan_id)"></td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"
                                                x-text="new Date(u.createdAt).toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' })"></td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm">
                                                <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full"
                                                      :class="u.attempts > 0 ? 'bg-red-100 text-red-800' : 'bg-orange-100 text-orange-800'">
                                                    <span x-text="u.attempts > 0 ? ('Gagal sync · ' + u.attempts + 'x') : 'Menunggu sinkronisasi'"></span>
                                                </span>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                                <div class="flex items-center justify-end space-x-3">
                                                    <button @click="openOfflineDetail(u)" class="text-gray-400 hover:text-emerald-600" title="Detail dokumen offline">
                                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                                                            <path d="M10 12a2 2 0 100-4 2 2 0 000 4z" />
                                                            <path fill-rule="evenodd" d="M.458 10C1.732 5.943 5.522 3 10 3s8.268 2.943 9.542 7c-1.274 4.057-5.022 7-9.542 7S1.732 14.057.458 10zM14 10a4 4 0 11-8 0 4 4 0 018 0z" clip-rule="evenodd" />
                                                        </svg>
                                                    </button>
                                                    <button @click="openOfflineDelete(u)" class="text-gray-400 hover:text-red-600" title="Hapus dari antrean offline">
                                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                                                            <path fill-rule="evenodd" d="M9 2a1 1 0 00-.894.553L7.382 4H4a1 1 0 000 2v10a2 2 0 002 2h8a2 2 0 002-2V6a1 1 0 100-2h-3.382l-.724-1.447A1 1 0 0011 2H9zM7 8a1 1 0 012 0v6a1 1 0 11-2 0V8zm4 0a1 1 0 012 0v6a1 1 0 11-2 0V8z" clip-rule="evenodd" />
                                                        </svg>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Unggah -->
        <div x-show="uploadModalOpen" @keydown.escape.window="uploadModalOpen = false"
            class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center bg-black bg-opacity-60" x-cloak>
            <div @click.away="uploadModalOpen = false" class="bg-white rounded-lg shadow-xl p-6 w-full max-w-lg mx-4 sm:mx-0 transform transition-all"
                x-show="uploadModalOpen" x-transition:enter="ease-out duration-300" x-transition:enter-start="opacity-0 scale-90"
                x-transition:enter-end="opacity-100 scale-100" x-transition:leave="ease-in duration-200"
                x-transition:leave-start="opacity-100 scale-100" x-transition:leave-end="opacity-0 scale-90">
                
                <div class="flex justify-between items-center pb-3 border-b border-gray-200">
                    <h2 class="text-xl font-bold text-gray-800">Unggah Dokumen Baru</h2>
                    <button @click="uploadModalOpen = false" class="text-gray-400 hover:text-gray-600">&times;</button>
                </div>

                <form x-ref="uploadForm" method="POST" @submit.prevent="submitUpload" action="{{ route('bukti-pendukung.store') }}" enctype="multipart/form-data" class="mt-6 space-y-6">
                    @csrf
                    <div>
                        <label for="temuan_id" class="block text-sm font-medium text-gray-700">Terkait Temuan</label>
                        <select id="temuan_id" name="temuan_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:ring-emerald-500 focus:border-emerald-500 sm:text-sm" required>
                            <option value="">Pilih Temuan Terkait</option>
                            @foreach($temuans as $temuan)
                                <option value="{{ $temuan->id }}">{{ $temuan->kode_temuan }} - {{ Str::limit($temuan->ringkasan, 50) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="nama_dokumen" class="block text-sm font-medium text-gray-700">Nama Dokumen</label>
                        <input type="text" name="nama_dokumen" id="nama_dokumen" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:ring-emerald-500 focus:border-emerald-500 sm:text-sm" required placeholder="Contoh: Laporan Insiden Keamanan Q1">
                    </div>
                    <div>
                        <label for="file" class="block text-sm font-medium text-gray-700">File Dokumen</label>
                        <input type="file" name="file" id="file" accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png" class="mt-1 block w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-md file:border-0 file:text-sm file:font-semibold file:bg-emerald-50 file:text-emerald-700 hover:file:bg-emerald-100" required>
                        <p class="mt-1 text-xs text-gray-500">Tipe file: PDF, DOC, DOCX, XLS, XLSX, JPG, PNG. Maks: 10MB.</p>
                    </div>
                    <div class="flex justify-end space-x-4 pt-5 border-t border-gray-200">
                        <button type="button" @click="uploadModalOpen = false" class="inline-flex items-center px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-emerald-500 disabled:opacity-25 transition ease-in-out duration-150">Batal</button>
                        <button type="submit" class="inline-flex items-center justify-center px-4 py-2 bg-emerald-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-emerald-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-emerald-500 disabled:opacity-25 transition ease-in-out duration-150">Unggah</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal Detail Dokumen Offline -->
        <div x-show="offlineDetail" @keydown.escape.window="offlineDetail = null"
            class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center bg-black bg-opacity-60" x-cloak>
            <div @click.away="offlineDetail = null" class="bg-white rounded-lg shadow-xl p-6 w-full max-w-md mx-4 sm:mx-0"
                x-show="offlineDetail" x-transition>
                <div class="flex justify-between items-center mb-4">
                    <h2 class="text-lg font-bold text-gray-800">Detail Dokumen Offline</h2>
                    <button @click="offlineDetail = null" class="text-gray-400 hover:text-gray-600">&times;</button>
                </div>
                <template x-if="offlineDetail">
                    <div class="space-y-3 text-sm">
                        <div class="flex justify-between border-b pb-2">
                            <span class="text-gray-500">Nama Dokumen</span>
                            <span class="font-medium text-gray-900" x-text="offlineDetail.nama_dokumen"></span>
                        </div>
                        <div class="flex justify-between border-b pb-2">
                            <span class="text-gray-500">Nama File</span>
                            <span class="font-medium text-gray-900 break-all text-right" x-text="offlineDetail.filename"></span>
                        </div>
                        <div class="flex justify-between border-b pb-2">
                            <span class="text-gray-500">Tipe File</span>
                            <span class="font-medium text-gray-900" x-text="offlineDetail.filetype || '-'"></span>
                        </div>
                        <div class="flex justify-between border-b pb-2">
                            <span class="text-gray-500">Ukuran</span>
                            <span class="font-medium text-gray-900"
                                x-text="offlineDetail.size ? (offlineDetail.size / 1024).toFixed(1) + ' KB' : '-'"></span>
                        </div>
                        <div class="flex justify-between border-b pb-2">
                            <span class="text-gray-500">Terkait Temuan</span>
                            <span class="font-medium text-gray-900" x-text="temuanKodes[offlineDetail.temuan_id] || ('#' + offlineDetail.temuan_id)"></span>
                        </div>
                        <div class="flex justify-between border-b pb-2">
                            <span class="text-gray-500">Waktu Disimpan</span>
                            <span class="font-medium text-gray-900"
                                x-text="new Date(offlineDetail.createdAt).toLocaleString('id-ID')"></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-500">Status</span>
                            <span class="font-medium"
                                :class="offlineDetail.attempts > 0 ? 'text-red-600' : 'text-orange-600'"
                                x-text="offlineDetail.attempts > 0 ? ('Gagal sync ' + offlineDetail.attempts + 'x — dicoba ulang otomatis saat online') : 'Menunggu koneksi, akan tersinkron otomatis'"></span>
                        </div>
                        <div class="bg-orange-50 border border-orange-200 rounded-md p-3 text-xs text-orange-700">
                            Dokumen tersimpan aman di perangkat ini (IndexedDB) dan akan dikirim otomatis ke server begitu koneksi tersedia.
                        </div>
                        <div class="flex justify-end pt-2">
                            <button @click="offlineDeleteItem = offlineDetail; offlineDetail = null"
                                class="px-4 py-2 bg-red-600 text-white text-sm rounded-md hover:bg-red-700">
                                Hapus Dokumen Ini
                            </button>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        <!-- Modal Konfirmasi Hapus Dokumen Offline (gaya sama dengan mode online) -->
        <div x-show="offlineDeleteItem" @keydown.escape.window="offlineDeleteItem = null"
            class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center bg-black bg-opacity-60" x-cloak>
            <div @click.away="offlineDeleteItem = null" class="bg-white rounded-lg shadow-xl p-6 w-full max-w-md mx-4 sm:mx-0 transform transition-all"
                x-show="offlineDeleteItem" x-transition:enter="ease-out duration-300" x-transition:enter-start="opacity-0 scale-90"
                x-transition:enter-end="opacity-100 scale-100" x-transition:leave="ease-in duration-200"
                x-transition:leave-start="opacity-100 scale-100" x-transition:leave-end="opacity-0 scale-90">

                <div class="flex flex-col items-center text-center">
                    <div class="bg-red-100 p-3 rounded-full mb-4">
                        <svg class="h-8 w-8 text-red-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                    </div>
                    <h2 class="text-xl font-bold text-gray-800">Konfirmasi Hapus</h2>
                    <p class="text-sm text-gray-600 mt-2 mb-2">
                        Hapus <span class="font-semibold" x-text="offlineDeleteItem ? offlineDeleteItem.nama_dokumen : ''"></span> dari antrean offline?
                    </p>
                    <p class="text-xs text-gray-500 mb-6">Dokumen ini belum tersinkron ke server dan akan hilang permanen.</p>
                </div>

                <div class="grid grid-cols-2 gap-4">
                    <button type="button" @click="offlineDeleteItem = null" class="w-full inline-flex justify-center rounded-md border border-gray-300 shadow-sm px-4 py-2 bg-white text-base font-medium text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-emerald-500 sm:text-sm">
                        Batal
                    </button>
                    <button type="button" @click="confirmDeleteOffline()" class="w-full inline-flex justify-center rounded-md border border-transparent shadow-sm px-4 py-2 bg-red-600 text-base font-medium text-white hover:bg-red-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-red-500 sm:text-sm">
                        Ya, Hapus
                    </button>
                </div>
            </div>
        </div>

        <!-- Modal Konfirmasi Hapus Semua Antrean Offline -->
        <div x-show="offlineClearConfirm" @keydown.escape.window="offlineClearConfirm = false"
            class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center bg-black bg-opacity-60" x-cloak>
            <div @click.away="offlineClearConfirm = false" class="bg-white rounded-lg shadow-xl p-6 w-full max-w-md mx-4 sm:mx-0 transform transition-all"
                x-show="offlineClearConfirm" x-transition:enter="ease-out duration-300" x-transition:enter-start="opacity-0 scale-90"
                x-transition:enter-end="opacity-100 scale-100" x-transition:leave="ease-in duration-200"
                x-transition:leave-start="opacity-100 scale-100" x-transition:leave-end="opacity-0 scale-90">

                <div class="flex flex-col items-center text-center">
                    <div class="bg-red-100 p-3 rounded-full mb-4">
                        <svg class="h-8 w-8 text-red-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                    </div>
                    <h2 class="text-xl font-bold text-gray-800">Hapus Data Offline</h2>
                    <p class="text-sm text-gray-600 mt-2 mb-2">
                        Hapus SEMUA <span class="font-semibold" x-text="offlineUploads.length"></span> dokumen di antrean offline?
                    </p>
                    <p class="text-xs text-gray-500 mb-6">Seluruh dokumen yang belum tersinkron akan hilang permanen dari perangkat ini.</p>
                </div>

                <div class="grid grid-cols-2 gap-4">
                    <button type="button" @click="offlineClearConfirm = false" class="w-full inline-flex justify-center rounded-md border border-gray-300 shadow-sm px-4 py-2 bg-white text-base font-medium text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-emerald-500 sm:text-sm">
                        Batal
                    </button>
                    <button type="button" @click="confirmClearOffline()" class="w-full inline-flex justify-center rounded-md border border-transparent shadow-sm px-4 py-2 bg-red-600 text-base font-medium text-white hover:bg-red-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-red-500 sm:text-sm">
                        Ya, Hapus Semua
                    </button>
                </div>
            </div>
        </div>

        <!-- Modal Konfirmasi Hapus -->
        <div x-show="deleteModalOpen" @keydown.escape.window="deleteModalOpen = false"
            class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center bg-black bg-opacity-60" x-cloak>
            <div @click.away="deleteModalOpen = false" class="bg-white rounded-lg shadow-xl p-6 w-full max-w-md mx-4 sm:mx-0 transform transition-all"
                x-show="deleteModalOpen" x-transition:enter="ease-out duration-300" x-transition:enter-start="opacity-0 scale-90"
                x-transition:enter-end="opacity-100 scale-100" x-transition:leave="ease-in duration-200"
                x-transition:leave-start="opacity-100 scale-100" x-transition:leave-end="opacity-0 scale-90">
                
                <div class="flex flex-col items-center text-center">
                    <div class="bg-red-100 p-3 rounded-full mb-4">
                        <svg class="h-8 w-8 text-red-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                    </div>
                    <h2 class="text-xl font-bold text-gray-800">Konfirmasi Hapus</h2>
                    <p class="text-sm text-gray-600 mt-2 mb-6">Apakah Anda yakin ingin menghapus dokumen ini? Tindakan ini tidak dapat dibatalkan.</p>
                </div>

                <form :action="`${baseUrl}/${itemToDelete}`" method="POST" @submit.prevent="deleteDocument(itemToDelete, $event)">
                    @csrf
                    @method('DELETE')
                    <div class="grid grid-cols-2 gap-4">
                        <button type="button" @click="deleteModalOpen = false" class="w-full inline-flex justify-center rounded-md border border-gray-300 shadow-sm px-4 py-2 bg-white text-base font-medium text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-emerald-500 sm:text-sm">
                            Batal
                        </button>
                        <button type="submit" class="w-full inline-flex justify-center rounded-md border border-transparent shadow-sm px-4 py-2 bg-red-600 text-base font-medium text-white hover:bg-red-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-red-500 sm:text-sm">
                            Ya, Hapus
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    @push('scripts')
    {{-- Helper antrean offline (IndexedDB + Background Sync) — dimuat sebelum Alpine start --}}
    <script src="{{ asset('js/offline-queue.js') }}"></script>

    {{-- ★ MESIN OTOMASI SINKRONISASI (di luar Alpine — tidak bisa mati karena
         error di dalam komponen x-data/x-init) --}}
    <script>
    (function () {
        'use strict';

        // ★ Ambil komponen Alpine yang BENAR: elemen [x-data] pertama di DOM
        // adalah sidebar layout, bukan komponen halaman. Cari yang punya
        // isAuditee (komponen bukti pendukung).
        let cachedData = null;
        function getData() {
            if (cachedData && cachedData.isAuditee) return cachedData;
            if (!window.Alpine) return null;
            for (const el of document.querySelectorAll('[x-data]')) {
                try {
                    const d = window.Alpine.$data(el);
                    if (d && d.isAuditee !== undefined) { cachedData = d; return d; }
                } catch (e) { /* elemen lain, lanjut */ }
            }
            return null;
        }

        // Probe + auto-sync tiap 5 detik.
        // navigator.onLine & event online/offline TIDAK berubah di emulasi
        // DevTools, jadi ping /up inilah pemicu yang andal.
        // Simpan status probe terakhir — supaya kita hanya bereaksi saat ada
        // PERUBAHAN koneksi (anti-request dobel / anti-notifikasi berulang).
        let lastProbeOnline = null;

        // ★ DETEKSI KONEKSI AKTIF dengan interval adaptif:
        // - 3 detik : saat offline / ada antrean menunggu sync (butuh respons cepat)
        // - 10 detik: kondisi stabil online & antrean kosong (cukup detak jantung)
        let probeDelay = 3000;

        async function probeLoop() {
            const d = getData();
            if (!d || !d.isAuditee) {
                setTimeout(probeLoop, probeDelay);
                return;
            }
            // Hemat resource: tidak perlu probe kalau tab tidak terlihat
            if (document.hidden) {
                setTimeout(probeLoop, probeDelay);
                return;
            }

            let online = false;
            try {
                const probe = await fetch('/up', { cache: 'no-store' });
                online = probe.ok;
            } catch (e) {
                online = false; // server tidak terjangkau = offline
            }

            // Update status hanya saat berubah
            if (online !== lastProbeOnline) {
                lastProbeOnline = online;

                if (online) {
                    d.isOnline = true;
                    d.showNotification('Kembali online!');
                    console.log('✅ [probe] Online');
                } else {
                    d.isOnline = false;
                    d.showNotification('Mode offline aktif');
                    console.log('📴 [probe] Offline');
                }
            }

            try { await d.refreshQueue(); } catch (e) { /* abaikan */ }
            const adaAntrean = d.offlineUploads && d.offlineUploads.length > 0;

            // Interval adaptif: responsif saat perlu, santai saat stabil
            probeDelay = (!online || adaAntrean) ? 3000 : 10000;

            // Mesin auto-sync: selama ada dokumen mengantri dan server
            // terjangkau, kirim. (isSyncing guard mencegah tumpang tindih)
            if (online && adaAntrean && !d.isSyncing) {
                console.log('✅ [auto-sync] Antrean ada & online → sync otomatis');
                d.syncOfflineUploads();
            }

            setTimeout(probeLoop, probeDelay);
        }

        probeLoop();
    })();

    // ★ SW melaporkan ada dokumen baru yang berhasil tersinkron (Background
    //   Sync saat halaman terbuka) → reload otomatis supaya daftar resmi
    //   (dari DB) langsung tampil tanpa perlu hard refresh manual.
    navigator.serviceWorker.addEventListener('message', (event) => {
        if (event.data && event.data.type === 'UPLOADS_SYNCED') {
            console.log('✅ [auto-sync] ' + event.data.count + ' dokumen tersinkron oleh SW → reload halaman');
            setTimeout(() => window.location.reload(), 1500);
        }
    });
    </script>
    @endpush
</x-app-layout>
