/* Pencatat Peminjaman Barang — perilaku dialog & konfirmasi */
(function () {
    'use strict';

    /** Tanggal ISO lokal untuk <input type="date">. */
    function isoHari(selisih) {
        var d = new Date();
        d.setDate(d.getDate() + selisih);
        var bulan = String(d.getMonth() + 1).padStart(2, '0');
        var tanggal = String(d.getDate()).padStart(2, '0');
        return d.getFullYear() + '-' + bulan + '-' + tanggal;
    }

    /* ------------------- Dialog catat / ubah ------------------- */

    var dialogForm = document.getElementById('dialog-form');

    if (dialogForm) {
        var form = dialogForm.querySelector('form');
        var judul = dialogForm.querySelector('[data-judul]');
        var pilihBarang = form.elements.barang_id;
        var isianJumlah = form.elements.jumlah;
        var petunjukStok = dialogForm.querySelector('[data-petunjuk-stok]');
        var idAsal = '';
        var jumlahAsal = 0;
        var stokBarang = {};
        var medan = [
            'peminjam', 'divisi', 'barang_id', 'jumlah',
            'tgl_pinjam', 'tgl_jatuh_tempo', 'tgl_kembali', 'catatan'
        ];

        // Sisa stok setiap barang dikirim dari server.
        var wadahStok = document.getElementById('data-barang');

        if (wadahStok) {
            try {
                stokBarang = JSON.parse(wadahStok.textContent);
            } catch (e) {
                stokBarang = {};
            }
        }

        /** Menampilkan sisa stok untuk barang yang sedang dipilih. */
        var perbaruiStok = function () {
            var info = stokBarang[pilihBarang.value];

            if (!info) {
                petunjukStok.textContent = 'Pilih barang untuk melihat sisa stok.';
                petunjukStok.classList.remove('petunjuk-stok--habis');
                isianJumlah.removeAttribute('max');
                return;
            }

            // Saat mengubah catatan, jumlah lama masih dihitung milik catatan ini.
            var tambahan = pilihBarang.value === idAsal ? jumlahAsal : 0;
            var tersedia = info.tersedia + tambahan;

            isianJumlah.max = String(Math.max(tersedia, 1));
            petunjukStok.textContent = tersedia > 0
                ? 'Tersedia ' + tersedia + ' ' + info.satuan + ' dari stok ' + info.stok + '.'
                : 'Stok habis. Kembalikan dulu barang ini sebelum dipinjam lagi.';
            petunjukStok.classList.toggle('petunjuk-stok--habis', tersedia <= 0);
        };

        pilihBarang.addEventListener('change', perbaruiStok);

        var isiDialog = function (data, label) {
            judul.textContent = label;
            form.elements.id.value = data.id || '';

            medan.forEach(function (nama) {
                var el = form.elements[nama];
                if (el) {
                    el.value = data[nama] !== undefined && data[nama] !== null ? data[nama] : '';
                }
            });

            dialogForm.querySelectorAll('.galat').forEach(function (p) {
                p.remove();
            });
        };

        var bukaDialog = function (data, label) {
            idAsal = data.barang_id ? String(data.barang_id) : '';
            jumlahAsal = Number(data.jumlah) || 0;

            isiDialog(data, label);
            perbaruiStok();
            dialogForm.showModal();
            var pertama = form.elements.peminjam;
            if (pertama) {
                pertama.focus();
                pertama.select();
            }
        };

        document.querySelectorAll('[data-form-baru]').forEach(function (tombol) {
            tombol.addEventListener('click', function () {
                bukaDialog({
                    jumlah: 1,
                    tgl_pinjam: isoHari(0),
                    tgl_jatuh_tempo: isoHari(7)
                }, 'Catat peminjaman');
            });
        });

        document.querySelectorAll('[data-form-ubah]').forEach(function (tombol) {
            tombol.addEventListener('click', function () {
                var d = tombol.dataset;
                bukaDialog({
                    id: d.id,
                    peminjam: d.peminjam,
                    divisi: d.divisi,
                    barang_id: d.barang_id,
                    jumlah: d.jumlah,
                    tgl_pinjam: d.tgl_pinjam,
                    tgl_jatuh_tempo: d.tgl_jatuh_tempo,
                    tgl_kembali: d.tgl_kembali,
                    catatan: d.catatan
                }, 'Ubah catatan ' + d.kode);
            });
        });

        dialogForm.querySelectorAll('[data-tutup]').forEach(function (tombol) {
            tombol.addEventListener('click', function () {
                dialogForm.close();
            });
        });

        // Kembali terbuka bila pengiriman sebelumnya gagal validasi
        if (dialogForm.dataset.buka === '1') {
            idAsal = form.elements.id.value ? String(pilihBarang.value) : '';
            jumlahAsal = Number(isianJumlah.value) || 0;
            perbaruiStok();
            dialogForm.showModal();
        }
    }

    /* ------------------- Konfirmasi tindakan -------------------- */

    var dialogKonfirmasi = document.getElementById('dialog-konfirmasi');

    if (dialogKonfirmasi) {
        var teks = document.getElementById('teks-konfirmasi');
        var tombolLanjut = document.getElementById('lanjut-konfirmasi');
        var tombolBatal = document.getElementById('batal-konfirmasi');
        var formTertunda = null;

        document.querySelectorAll('form[data-konfirmasi]').forEach(function (f) {
            f.addEventListener('submit', function (ev) {
                if (f.dataset.setuju === '1') {
                    return;
                }
                ev.preventDefault();
                formTertunda = f;
                teks.textContent = f.dataset.konfirmasi;
                dialogKonfirmasi.showModal();
            });
        });

        tombolLanjut.addEventListener('click', function () {
            var f = formTertunda;
            dialogKonfirmasi.close();
            if (f) {
                f.dataset.setuju = '1';
                f.requestSubmit();
            }
        });

        tombolBatal.addEventListener('click', function () {
            formTertunda = null;
            dialogKonfirmasi.close();
        });

        dialogKonfirmasi.addEventListener('close', function () {
            formTertunda = null;
        });
    }

    /* --------------------- Tutup pesan ------------------------- */

    document.querySelectorAll('[data-tutup-pesan]').forEach(function (tombol) {
        tombol.addEventListener('click', function () {
            var kotak = tombol.closest('.pesan');
            if (kotak) {
                kotak.remove();
            }
        });
    });
})();
