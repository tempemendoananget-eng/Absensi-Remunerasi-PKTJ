var streamAktif = null;
var timerScan = null;
var terkunci = false;
var faceModelReady = false;
var faceModelLoading = false;
var masterDescriptorCache = null;
var masterDescriptorStatus = 'idle'; // idle | loading | ready | invalid | missing

var FACE_MODEL_URL = 'https://cdn.jsdelivr.net/npm/@vladmandic/face-api@1.7.13/model/';
var AMBANG_COCOK_EUCLIDEAN = 0.52; // Semakin kecil semakin mirip (orang sama umumnya 0.25 - 0.48)

function cariEl() {
    for (var i = 0; i < arguments.length; i++) {
        var el = document.getElementById(arguments[i]);
        if (el) return el;
    }
    return null;
}

function muatModelWajah(onDone) {
    if (faceModelReady) {
        if (onDone) onDone(true);
        return;
    }
    if (typeof faceapi === 'undefined' || !faceapi.nets || !faceapi.nets.tinyFaceDetector) {
        if (onDone) onDone(false);
        return;
    }
    if (faceModelLoading) {
        var tunggu = setInterval(function() {
            if (!faceModelLoading) {
                clearInterval(tunggu);
                if (onDone) onDone(faceModelReady);
            }
        }, 150);
        return;
    }
    faceModelLoading = true;
    Promise.all([
        faceapi.nets.tinyFaceDetector.loadFromUri(FACE_MODEL_URL),
        faceapi.nets.faceLandmark68TinyNet.loadFromUri(FACE_MODEL_URL),
        faceapi.nets.faceRecognitionNet.loadFromUri(FACE_MODEL_URL)
    ])
        .then(function() {
            faceModelReady = true;
            faceModelLoading = false;
            if (onDone) onDone(true);
        })
        .catch(function() {
            faceModelReady = false;
            faceModelLoading = false;
            if (onDone) onDone(false);
        });
}

function muatDescriptorMaster(onDone) {
    if (masterDescriptorStatus === 'ready' && masterDescriptorCache) {
        if (onDone) onDone('ready', masterDescriptorCache);
        return;
    }
    if (masterDescriptorStatus === 'invalid') {
        if (onDone) onDone('invalid', null);
        return;
    }
    var urlMaster = (window.FOTO_WAJAH_MASTER_URL || '').trim();
    if (!urlMaster) {
        masterDescriptorStatus = 'missing';
        if (onDone) onDone('missing', null);
        return;
    }
    if (masterDescriptorStatus === 'loading') {
        var t = setInterval(function() {
            if (masterDescriptorStatus !== 'loading') {
                clearInterval(t);
                if (onDone) onDone(masterDescriptorStatus, masterDescriptorCache);
            }
        }, 150);
        return;
    }

    masterDescriptorStatus = 'loading';
    var img = new Image();
    img.crossOrigin = 'anonymous';
    img.onload = function() {
        var opts = new faceapi.TinyFaceDetectorOptions({ inputSize: 320, scoreThreshold: 0.4 });
        faceapi.detectSingleFace(img, opts)
            .withFaceLandmarks(true)
            .withFaceDescriptor()
            .then(function(res) {
                if (res && res.descriptor) {
                    masterDescriptorCache = res.descriptor;
                    masterDescriptorStatus = 'ready';
                    if (onDone) onDone('ready', masterDescriptorCache);
                } else {
                    masterDescriptorStatus = 'invalid';
                    if (onDone) onDone('invalid', null);
                }
            })
            .catch(function() {
                masterDescriptorStatus = 'invalid';
                if (onDone) onDone('invalid', null);
            });
    };
    img.onerror = function() {
        masterDescriptorStatus = 'invalid';
        if (onDone) onDone('invalid', null);
    };
    img.src = urlMaster + (urlMaster.indexOf('?') === -1 ? '?t=' : '&t=') + Date.now();
}

function cekPosisiDiLingkaran(video, guide, box) {
    var vw = video.videoWidth || 480;
    var vh = video.videoHeight || 360;
    var cw = video.clientWidth || 340;
    var ch = video.clientHeight || 255;

    // Hitung proyeksi object-fit: cover + mirror scaleX(-1) ke koordinat visual layar
    var scale = Math.max(cw / vw, ch / vh);
    var offX = (vw * scale - cw) / 2;
    var offY = (vh * scale - ch) / 2;

    var rawCx = box.x + box.width / 2;
    var rawCy = box.y + box.height / 2;
    var dispCx = cw - (rawCx * scale - offX); // Cermin horizontal sesuai CSS transform: scaleX(-1)
    var dispCy = rawCy * scale - offY;
    var dispW  = box.width * scale;

    var rx = (guide && guide.offsetWidth) ? (guide.offsetWidth / 2) : (cw * 0.228);
    var ry = (guide && guide.offsetHeight) ? (guide.offsetHeight / 2) : (ch * 0.388);

    // 1. Ukuran wajah harus proporsional dengan lingkaran oval
    if (dispW < rx * 0.60) {
        return { ok: false, pesan: 'Dekatkan wajah Anda ke dalam lingkaran oval' };
    }
    if (dispW > rx * 2.30) {
        return { ok: false, pesan: 'Jauhkan sedikit wajah agar masuk lingkaran oval' };
    }

    // 2. Pusat wajah wajib berada tepat di dalam area tengah lingkaran oval
    var dx = dispCx - (cw / 2);
    var dy = dispCy - (ch / 2);
    var tolX = rx * 0.55;
    var tolY = ry * 0.55;

    if (Math.abs(dx) > tolX) {
        return { ok: false, pesan: dx < 0 ? 'Geser wajah ke KANAN (ke tengah lingkaran)' : 'Geser wajah ke KIRI (ke tengah lingkaran)' };
    }
    if (Math.abs(dy) > tolY) {
        return { ok: false, pesan: dy < 0 ? 'Turunkan posisi wajah ke tengah lingkaran' : 'Naikkan posisi wajah ke tengah lingkaran' };
    }

    var elipsNorm = (dx * dx) / (tolX * tolX) + (dy * dy) / (tolY * tolY);
    if (elipsNorm > 1.15) {
        return { ok: false, pesan: 'Posisikan wajah tepat di tengah lingkaran oval' };
    }

    return { ok: true, pesan: 'Posisi wajah pas di dalam lingkaran' };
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

    var inp = mode === 'master'
        ? cariEl('foto_wajah_master', 'input_foto_master')
        : (mode === 'pulang' ? cariEl('foto_wajah_pulang', 'input_foto_pulang') : cariEl('foto_wajah_masuk', 'foto_wajah', 'input_foto_masuk'));
    if (inp) inp.value = '';

    if (preview) preview.classList.add('d-none');
    video.classList.remove('d-none');
    if (guide) guide.classList.remove('detected');
    if (line) line.style.display = 'block';
    if (btnUlang) btnUlang.classList.add('d-none');
    var btnManual = document.getElementById('btn_manual_master');
    if (btnManual && mode === 'master') btnManual.classList.add('d-none');
    if (btnSub) btnSub.disabled = true;

    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        if (badge) { badge.className = 'badge bg-danger'; badge.innerText = 'Akses Kamera Diblokir URL'; }
        if (teks) teks.innerHTML = '<b class="text-danger">Gunakan HTTPS atau localhost agar kamera dapat diakses.</b>';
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
                if (badge) { badge.className = 'badge bg-info text-dark'; badge.innerText = 'Memuat AI Pengenal Wajah...'; }
                if (teks) teks.innerText = 'Sedang memuat model verifikasi wajah (1x unduh, otomatis tersimpan di cache)...';

                muatModelWajah(function(siapAI) {
                    if (!siapAI) {
                        if (badge) { badge.className = 'badge bg-danger'; badge.innerText = 'Gagal Memuat AI Wajah'; }
                        if (teks) teks.innerHTML = '<b class="text-danger">Model pengenal wajah gagal dimuat. Pastikan koneksi internet aktif lalu klik Refresh Kamera.</b>';
                        return;
                    }

                    if (mode === 'master') {
                        if (badge) { badge.className = 'badge bg-primary'; badge.innerText = 'Arahkan Wajah ke Lingkaran...'; }
                        if (teks) teks.innerText = 'Posisikan wajah Anda tepat di tengah lingkaran oval dengan cahaya cukup.';
                        deteksiOtomatis(mode, video, badge, teks, guide, line, preview, btnSub, btnUlang, null);
                    } else {
                        if (badge) { badge.className = 'badge bg-info text-dark'; badge.innerText = 'Membaca Wajah Master...'; }
                        muatDescriptorMaster(function(stMaster, descMaster) {
                            if (stMaster !== 'ready' || !descMaster) {
                                if (badge) { badge.className = 'badge bg-danger'; badge.innerText = 'Wajah Master Tidak Valid'; }
                                if (teks) teks.innerHTML = '<b class="text-danger">Foto Wajah Master Anda tidak terbaca sebagai wajah manusia. Silakan rekam ulang melalui menu Setting Wajah.</b>';
                                return;
                            }
                            if (badge) { badge.className = 'badge bg-primary'; badge.innerText = 'Arahkan Wajah ke Lingkaran...'; }
                            if (teks) teks.innerText = 'Posisikan wajah Anda tepat di tengah lingkaran oval untuk pencocokan 1:1 dengan Wajah Master.';
                            deteksiOtomatis(mode, video, badge, teks, guide, line, preview, btnSub, btnUlang, descMaster);
                        });
                    }
                });
            };
        })
        .catch(function(err) {
            if (badge) { badge.className = 'badge bg-danger'; badge.innerText = 'Gagal: ' + err.name; }
            if (err.name === 'NotAllowedError') {
                if (teks) teks.innerHTML = '<b class="text-danger">Izin kamera diblokir. Aktifkan izin Camera di browser lalu klik Nyalakan Kamera lagi.</b>';
            } else if (err.name === 'NotFoundError') {
                if (teks) teks.innerHTML = '<b class="text-danger">Kamera tidak terdeteksi di perangkat ini.</b>';
            } else if (err.name === 'NotReadableError') {
                if (teks) teks.innerHTML = '<b class="text-danger">Kamera sedang dipakai aplikasi lain. Tutup aplikasi lain lalu coba lagi.</b>';
            } else {
                if (teks) teks.innerHTML = '<b class="text-danger">Error: ' + err.name + ' - ' + err.message + '</b>';
            }
        });
}

function deteksiOtomatis(mode, video, badge, teks, guide, line, preview, btnSub, btnUlang, descMaster) {
    if (timerScan) clearInterval(timerScan);
    var skor = 0;
    var gagalBerturut = 0;
    var sedangCek = false;
    var opts = new faceapi.TinyFaceDetectorOptions({ inputSize: 224, scoreThreshold: 0.35 });

    timerScan = setInterval(function() {
        if (terkunci || sedangCek || video.readyState < 2 || video.videoWidth === 0) return;

        var c = document.getElementById('canvas_capture');
        if (!c) {
            c = document.createElement('canvas');
            c.id = 'canvas_capture';
            c.style.display = 'none';
            document.body.appendChild(c);
        }

        sedangCek = true;
        // Mode master cukup pakai TinyFaceDetector ringan (jauh lebih cepat & stabil di HP baterai lemah/backlight)
        var detPromise = (mode === 'master')
            ? faceapi.detectSingleFace(video, opts)
            : faceapi.detectSingleFace(video, opts).withFaceLandmarks(true).withFaceDescriptor();

        detPromise
            .then(function(res) {
                sedangCek = false;
                if (terkunci) return;

                var boxDet = (mode === 'master')
                    ? (res && res.box ? res.box : null)
                    : (res && res.detection && res.detection.box && res.descriptor ? res.detection.box : null);

                if (!boxDet) {
                    skor = 0;
                    gagalBerturut++;
                    if (guide) guide.classList.remove('detected');
                    if (badge) { badge.className = 'badge bg-warning text-dark'; badge.innerText = 'Wajah Belum Terdeteksi'; }
                    if (mode === 'master' && gagalBerturut >= 6) {
                        var btnManual = document.getElementById('btn_manual_master');
                        if (btnManual) btnManual.classList.remove('d-none');
                        if (teks) teks.innerHTML = 'Posisikan wajah di tengah lingkaran dengan cahaya cukup, atau klik <b>Ambil Foto Manual</b> di bawah.';
                    } else if (teks) {
                        teks.innerText = 'Arahkan wajah Anda ke kamera dengan pencahayaan yang cukup.';
                    }
                    return;
                }

                // 1. Wajib di dalam lingkaran oval
                var pos = cekPosisiDiLingkaran(video, guide, boxDet);
                if (!pos.ok) {
                    skor = 0;
                    if (guide) guide.classList.remove('detected');
                    if (badge) { badge.className = 'badge bg-warning text-dark'; badge.innerText = 'Di Luar Lingkaran'; }
                    if (teks) teks.innerHTML = '<b class="text-warning-emphasis">' + pos.pesan + '</b>';
                    return;
                }

                // 2. Pencocokan 1:1 dengan Wajah Master (untuk absen masuk & pulang)
                var labelCocok = '✓ Wajah Terverifikasi';
                if (mode !== 'master' && descMaster) {
                    var jarak = faceapi.euclideanDistance(descMaster, res.descriptor);
                    var persen = Math.max(0, Math.min(100, Math.round((1 - jarak) * 100)));
                    if (jarak > AMBANG_COCOK_EUCLIDEAN) {
                        skor = 0;
                        if (guide) guide.classList.remove('detected');
                        if (badge) { badge.className = 'badge bg-danger'; badge.innerText = '✗ Wajah Tidak Cocok (' + persen + '%)'; }
                        if (teks) teks.innerHTML = '<b class="text-danger">Wajah tidak sesuai dengan Wajah Master terdaftar! Pastikan wajah Anda sendiri dan cahaya cukup.</b>';
                        return;
                    }
                    labelCocok = '✓ Wajah Cocok (' + persen + '%)';
                }

                // Lolos posisi oval & pencocokan wajah
                skor++;
                if (guide) guide.classList.add('detected');
                if (badge) { badge.className = 'badge bg-primary'; badge.innerText = 'Memverifikasi Wajah (' + Math.min(skor * 50, 100) + '%)'; }
                if (teks) teks.innerText = 'Tahan posisi wajah sebentar...';
                if (skor >= 2) {
                    kunciHasilScan(mode, video, c, badge, teks, line, preview, btnSub, btnUlang, labelCocok);
                }
            })
            .catch(function() {
                sedangCek = false;
                gagalBerturut++;
                if (mode === 'master' && gagalBerturut >= 5) {
                    var btnManual = document.getElementById('btn_manual_master');
                    if (btnManual) btnManual.classList.remove('d-none');
                }
            });
    }, 600);
}

function ambilFotoMasterManual() {
    var video    = document.getElementById('video_master');
    var preview  = document.getElementById('preview_master');
    var line     = document.getElementById('line_master');
    var badge    = cariEl('status_wajah_badge_master', 'badge_master');
    var teks     = cariEl('teks_instruksi_master', 'teks_master');
    var btnSub   = document.getElementById('btn_submit_master');
    var btnUlang = cariEl('btn_scan_ulang_master', 'btn_ulang_master');
    var btnManual = document.getElementById('btn_manual_master');
    if (!video || video.readyState < 2 || video.videoWidth === 0) {
        alert('Kamera belum siap. Klik Nyalakan / Refresh Kamera terlebih dahulu.');
        return;
    }
    var c = document.getElementById('canvas_capture');
    if (!c) {
        c = document.createElement('canvas');
        c.id = 'canvas_capture';
        c.style.display = 'none';
        document.body.appendChild(c);
    }
    if (btnManual) btnManual.classList.add('d-none');
    kunciHasilScan('master', video, c, badge, teks, line, preview, btnSub, btnUlang, '✓ Foto Wajah Diambil');
}

function kunciHasilScan(mode, video, c, badge, teks, line, preview, btnSub, btnUlang, labelCocok) {
    terkunci = true;
    clearInterval(timerScan);

    // Perkecil ukuran maksimal 480px agar cepat & ringan (~20-35 KB) serta aman di cPanel
    var origW = video.videoWidth || 480;
    var origH = video.videoHeight || 360;
    var targetW = Math.min(origW, 480);
    var targetH = Math.round(origH * (targetW / origW));

    c.width = targetW;
    c.height = targetH;
    var ctx = c.getContext('2d');
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.translate(c.width, 0);
    ctx.scale(-1, 1);
    ctx.drawImage(video, 0, 0, c.width, c.height);

    var fotoB64 = c.toDataURL('image/jpeg', 0.80);
    var inp = mode === 'master'
        ? cariEl('foto_wajah_master', 'input_foto_master')
        : (mode === 'pulang' ? cariEl('foto_wajah_pulang', 'input_foto_pulang') : cariEl('foto_wajah_masuk', 'foto_wajah', 'input_foto_masuk'));
    var fileInp = document.getElementById('file_wajah_' + mode);

    var selesaiSetInput = function() {
        if (preview) {
            preview.src = fotoB64;
            preview.style.transform = 'none';
            preview.classList.remove('d-none');
        }
        video.classList.add('d-none');
        if (line) line.style.display = 'none';

        if (badge) { badge.className = 'badge bg-success'; badge.innerText = labelCocok || '✓ Wajah Terverifikasi'; }
        if (teks) {
            teks.innerHTML = (mode === 'master')
                ? '<span class="text-success fw-semibold">Foto wajah siap! Klik tombol biru <b>"Kirim Data Wajah untuk Verifikasi Admin"</b> di bawah untuk mengirim.</span>'
                : '<span class="text-success fw-semibold">Wajah valid &amp; berada tepat di lingkaran. Silakan klik tombol simpan di bawah.</span>';
        }
        if (btnUlang) btnUlang.classList.remove('d-none');
        if (btnSub) {
            btnSub.disabled = false;
        }
        if (streamAktif) {
            streamAktif.getTracks().forEach(function(t) { t.stop(); });
            streamAktif = null;
        }
    };

    // Selalu isi cadangan base64 (~25 KB) pada input hidden agar tetap tersimpan walau multipart DataTransfer gagal di iOS/WebView
    if (inp) {
        inp.value = fotoB64.replace(/^data:image\/[a-z]+;base64,/i, '');
    }

    // Kirim juga sebagai file JPEG biner (multipart/form-data) agar prioritas utama aman dari ModSecurity (403)
    if (fileInp && typeof DataTransfer !== 'undefined' && c.toBlob) {
        c.toBlob(function(blob) {
            try {
                if (blob) {
                    var dt = new DataTransfer();
                    dt.items.add(new File([blob], 'wajah_' + mode + '.jpg', { type: 'image/jpeg' }));
                    fileInp.files = dt.files;
                }
            } catch (e) {}
            selesaiSetInput();
        }, 'image/jpeg', 0.80);
    } else {
        selesaiSetInput();
    }
}

function ulangScan(mode) {
    mulaiKameraScan(mode);
}
