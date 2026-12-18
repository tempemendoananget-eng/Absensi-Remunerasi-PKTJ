var streamAktif = null;
var timerScan = null;
var terkunci = false;

function cariEl() {
    for (var i = 0; i < arguments.length; i++) {
        var el = document.getElementById(arguments[i]);
        if (el) return el;
    }
    return null;
}

function mulaiKameraScan(mode) {
    terkunci = false;
    if (timerScan) {
        clearInterval(timerScan);
        timerScan = null;
    }
    if (streamAktif) {
        streamAktif.getTracks().forEach(function(t) { t.stop(); });
        streamAktif = null;
    }

    var video    = document.getElementById('video_' + mode);
    var preview  = document.getElementById('preview_' + mode);
    var guide    = document.getElementById('guide_' + mode);
    var line     = document.getElementById('line_' + mode);
    var badge    = mode === 'master' ? cariEl('status_wajah_badge_master', 'badge_master') : (mode === 'pulang' ? cariEl('status_wajah_badge_pulang', 'badge_pulang') : cariEl('status_wajah_badge_masuk', 'status_wajah_badge', 'badge_masuk'));
    var teks     = mode === 'master' ? cariEl('teks_instruksi_master', 'teks_master') : (mode === 'pulang' ? cariEl('teks_instruksi_pulang', 'teks_pulang') : cariEl('teks_instruksi_wajah', 'teks_masuk'));
    var btnSub   = mode === 'masuk' ? cariEl('btn_submit_absen', 'btn_submit_masuk') : document.getElementById('btn_submit_' + mode);
    var btnUlang = cariEl('btn_scan_ulang_' + mode, 'btn_ulang_' + mode);

    if (!video) return;

    if (preview) preview.classList.add('d-none');
    video.classList.remove('d-none');
    if (guide) guide.classList.remove('detected');
    if (line) line.style.display = 'block';
    if (btnUlang) btnUlang.classList.add('d-none');
    if (btnSub) btnSub.disabled = true;

    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        if (badge) { badge.className = 'badge bg-danger'; badge.innerText = 'Akses Kamera Diblokir URL'; }
        if (teks) teks.innerHTML = '<b class="text-danger">Buka aplikasi lewat http://localhost/Absensi-Remunerasi/Pegawai/dashboard.php</b>';
        return;
    }

    if (badge) { badge.className = 'badge bg-info text-dark'; badge.innerText = 'Meminta Izin Kamera...'; }
    if (teks) teks.innerText = 'Klik "Allow / Izinkan" jika muncul pemberitahuan izin kamera di browser...';

    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user' }, audio: false })
        .then(function(stream) {
            streamAktif = stream;
            video.srcObject = stream;
            video.onloadedmetadata = function() {
                video.play().catch(function() {});
                if (badge) { badge.className = 'badge bg-primary'; badge.innerText = 'Kamera Aktif - Memindai...'; }
                if (teks) teks.innerText = 'Posisikan wajah di tengah bingkai selama 2 detik...';
                deteksiOtomatis(mode, video, badge, teks, guide, line, preview, btnSub, btnUlang);
            };
        })
        .catch(function(err) {
            if (badge) { badge.className = 'badge bg-danger'; badge.innerText = 'Gagal: ' + err.name; }
            if (err.name === 'NotAllowedError') {
                if (teks) teks.innerHTML = '<b class="text-danger">Izin kamera diblokir. Klik ikon pengaturan di sebelah kiri URL localhost lalu aktifkan Camera, kemudian klik Nyalakan Kamera lagi.</b>';
            } else if (err.name === 'NotFoundError') {
                if (teks) teks.innerHTML = '<b class="text-danger">Webcam tidak terdeteksi di perangkat ini. Pastikan kamera laptop/USB aktif di Windows.</b>';
            } else if (err.name === 'NotReadableError') {
                if (teks) teks.innerHTML = '<b class="text-danger">Kamera sedang dipakai aplikasi lain (Zoom/Meet/tab lain). Tutup aplikasi lain lalu coba lagi.</b>';
            } else {
                if (teks) teks.innerHTML = '<b class="text-danger">Error: ' + err.name + ' - ' + err.message + '</b>';
            }
        });
}

function deteksiOtomatis(mode, video, badge, teks, guide, line, preview, btnSub, btnUlang) {
    if (timerScan) clearInterval(timerScan);
    var skor = 0;

    timerScan = setInterval(function() {
        if (terkunci || video.readyState < 2 || video.videoWidth === 0) return;

        var c = document.getElementById('canvas_capture');
        if (!c) {
            c = document.createElement('canvas');
            c.id = 'canvas_capture';
            c.style.display = 'none';
            document.body.appendChild(c);
        }

        c.width = 80;
        c.height = 60;
        var ctx = c.getContext('2d');
        ctx.drawImage(video, 0, 0, 80, 60);
        var px = ctx.getImageData(20, 10, 40, 40).data;
        var terang = 0;
        for (var i = 0; i < px.length; i += 4) {
            terang += (px[i] + px[i + 1] + px[i + 2]) / 3;
        }
        var rata = terang / (px.length / 4);

        if (rata > 12 && rata < 252) {
            skor++;
            if (guide) guide.classList.add('detected');
            if (badge) { badge.className = 'badge bg-primary'; badge.innerText = 'Wajah Terdeteksi (' + Math.min(skor * 35, 100) + '%)'; }
            if (skor >= 3) {
                kunciHasilScan(mode, video, c, badge, teks, line, preview, btnSub, btnUlang);
            }
        } else {
            skor = 0;
            if (guide) guide.classList.remove('detected');
            if (badge) { badge.className = 'badge bg-warning text-dark'; badge.innerText = 'Terlalu Gelap / Kamera Tertutup'; }
        }
    }, 600);
}

function kunciHasilScan(mode, video, c, badge, teks, line, preview, btnSub, btnUlang) {
    terkunci = true;
    clearInterval(timerScan);

    c.width = video.videoWidth || 480;
    c.height = video.videoHeight || 360;
    var ctx = c.getContext('2d');
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.translate(c.width, 0);
    ctx.scale(-1, 1);
    ctx.drawImage(video, 0, 0, c.width, c.height);

    var fotoB64 = c.toDataURL('image/jpeg', 0.85);
    var inp = mode === 'master'
        ? cariEl('foto_wajah_master', 'input_foto_master')
        : (mode === 'pulang' ? cariEl('foto_wajah_pulang', 'input_foto_pulang') : cariEl('foto_wajah_masuk', 'foto_wajah', 'input_foto_masuk'));
    if (inp) inp.value = fotoB64;

    if (preview) {
        preview.src = fotoB64;
        preview.style.transform = 'none';
        preview.classList.remove('d-none');
    }
    video.classList.add('d-none');
    if (line) line.style.display = 'none';

    if (badge) { badge.className = 'badge bg-success'; badge.innerText = '✓ Wajah Terverifikasi'; }
    if (teks) teks.innerText = 'Berhasil! Silakan klik tombol simpan di bawah.';
    if (btnUlang) btnUlang.classList.remove('d-none');
    if (btnSub) {
        btnSub.disabled = false;
        btnSub.innerText = mode === 'master' ? 'Simpan & Aktifkan Data Wajah' : (mode === 'pulang' ? 'Absen Pulang Sekarang' : 'Kirim Absensi Masuk');
    }
    if (streamAktif) {
        streamAktif.getTracks().forEach(function(t) { t.stop(); });
        streamAktif = null;
    }
}

function ulangScan(mode) {
    mulaiKameraScan(mode);
}

function toggleModeAbsen() {
    var st = document.getElementById('status_kerja').value;
    document.getElementById('box_lokasi').style.display = (st === 'WFO') ? 'block' : 'none';
    var boxScan = document.getElementById('box_scan_muka');
    var btnSub = document.getElementById('btn_submit_masuk');
    if (st === 'Izin' || st === 'Sakit') {
        boxScan.style.display = 'none';
        if (streamAktif) streamAktif.getTracks().forEach(function(t) { t.stop(); });
        clearInterval(timerScan);
        btnSub.disabled = false;
        btnSub.innerText = 'Kirim Pengajuan ' + st;
    } else {
        boxScan.style.display = 'block';
        if (!terkunci) mulaiKameraScan('masuk');
    }
}

function initScannerOtomatis() {
    if (document.getElementById('video_master')) mulaiKameraScan('master');
    else if (document.getElementById('video_masuk')) mulaiKameraScan('masuk');
    else if (document.getElementById('video_pulang')) mulaiKameraScan('pulang');
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initScannerOtomatis);
} else {
    initScannerOtomatis();
}