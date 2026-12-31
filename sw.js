// Service Worker ringan untuk instalasi PWA SIAP PKTJ
// Semua halaman PHP & permintaan POST selalu langsung ke server (network-only) agar data presensi & sesi selalu akurat.
self.addEventListener('install', function() {
    self.skipWaiting();
});

self.addEventListener('activate', function(event) {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', function() {
    // Biarkan browser menangani seluruh request langsung ke jaringan (tanpa cache halaman dinamis)
});
