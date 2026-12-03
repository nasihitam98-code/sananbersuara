/*
 * Skrip halaman pemilih. Tanpa skrip inline (CSP ketat) dan tanpa menyimpan data pemilih di browser.
 */

import { keepScreenAwake } from './wake-lock';

const body = document.body;
const statusUrl = body.dataset.statusUrl;
const statusFallbackUrl = body.dataset.statusFallbackUrl;
const pollMs = Number(body.dataset.pollSeconds || 3) * 1000;
const page = body.dataset.page;
let useFallback = false;

/** Menampilkan hitung mundur dari detik tersisa (dikoreksi tiap polling). */
function startTimer(remaining) {
    const box = document.querySelector('[data-timer]');

    if (!box || remaining === null || remaining === undefined) {
        return;
    }

    const value = box.querySelector('[data-timer-value]');
    let endsAt = Date.now() + remaining * 1000;

    box.classList.remove('hidden');

    const render = () => {
        const left = Math.max(0, Math.round((endsAt - Date.now()) / 1000));
        const minutes = String(Math.floor(left / 60)).padStart(2, '0');
        const seconds = String(left % 60).padStart(2, '0');
        value.textContent = `${minutes}:${seconds}`;
        box.classList.toggle('timer--low', left <= 30);
    };

    render();
    setInterval(render, 1000);

    return (newRemaining) => {
        endsAt = Date.now() + newRemaining * 1000;
    };
}

/**
 * Membaca status. Jalur utama: file statis (tanpa PHP). Sisa waktu dihitung dari ends_at dan
 * jam server (header Date), sehingga tetap benar walaupun jam HP salah.
 * Jika file belum ada, pakai endpoint cadangan yang sudah menghitung sisa waktu.
 */
async function fetchStatus() {
    const url = useFallback ? statusFallbackUrl : `${statusUrl}?t=${Date.now()}`;
    const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });

    if (!response.ok) {
        if (!useFallback && response.status === 404) {
            useFallback = true;

            return fetchStatus();
        }

        throw new Error('status');
    }

    const status = await response.json();

    if (useFallback) {
        return status;
    }

    const serverDate = Date.parse(response.headers.get('Date') || '');
    const serverNow = Math.floor((Number.isNaN(serverDate) ? Date.now() : serverDate) / 1000);

    status.remaining = status.ends_at === null ? status.paused_remaining : Math.max(0, status.ends_at - serverNow);

    if (status.state === 'open' && status.ends_at !== null && status.remaining === 0) {
        status.state = 'waiting';
    }

    return status;
}

function pollStatus(onStatus) {
    const tick = async () => {
        try {
            onStatus(await fetchStatus());
        } catch (error) {
            // Jaringan lambat: coba lagi di putaran berikutnya.
        }

        setTimeout(tick, pollMs + Math.floor(Math.random() * 600));
    };

    setTimeout(tick, pollMs);
}

function initTimerFromBody() {
    const remaining = body.dataset.remaining === '' ? null : Number(body.dataset.remaining);

    return startTimer(remaining);
}

/* Halaman awal: tunggu dibuka, lalu pindah ke pencarian nama. */
if (page === 'start') {
    const initialState = body.dataset.state;
    const updateTimer = initTimerFromBody();

    pollStatus((status) => {
        if (status.state !== initialState) {
            window.location.replace(window.location.href);
        } else if (updateTimer && status.remaining !== null) {
            updateTimer(status.remaining);
        }
    });

    const input = document.querySelector('[data-search-input]');
    const list = document.querySelector('[data-search-results]');
    const empty = document.querySelector('[data-search-empty]');
    const hint = document.querySelector('[data-search-hint]');

    if (input) {
        let timer = null;
        let latest = 0;

        input.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(async () => {
                const query = input.value.trim();
                const requestId = ++latest;

                list.replaceChildren();
                empty.classList.add('hidden');

                if (query.replace(/\s/g, '').length < 3) {
                    hint.classList.remove('hidden');

                    return;
                }

                hint.classList.add('hidden');

                try {
                    const url = new URL(input.dataset.searchUrl, window.location.origin);
                    url.searchParams.set('q', query);
                    const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });

                    if (requestId !== latest) {
                        return;
                    }

                    if (response.status === 429) {
                        empty.textContent = 'Terlalu banyak pencarian. Tunggu sebentar lalu coba lagi.';
                        empty.classList.remove('hidden');

                        return;
                    }

                    const data = await response.json();

                    if (!response.ok) {
                        window.location.replace(window.location.href);

                        return;
                    }

                    if (data.results.length === 0) {
                        empty.textContent = 'Nama tidak ditemukan. Jika Anda belum memilih, hubungi panitia.';
                        empty.classList.remove('hidden');

                        return;
                    }

                    for (const result of data.results) {
                        const item = document.createElement('li');
                        const link = document.createElement('a');
                        const name = document.createElement('span');
                        const detail = document.createElement('span');

                        link.className = 'result';
                        link.href = input.dataset.pinUrl.replace('__ID__', encodeURIComponent(result.id));
                        name.className = 'result__name';
                        name.textContent = result.name;
                        detail.className = 'result__detail';
                        detail.textContent = result.detail;

                        link.append(name, detail);
                        item.append(link);
                        list.append(item);
                    }

                    // Hasil dibatasi: bila penuh, mungkin nama yang dicari belum terlihat.
                    if (data.more) {
                        empty.textContent = 'Nama Anda belum muncul? Ketik nama lebih lengkap.';
                        empty.classList.remove('hidden');
                    }
                } catch (error) {
                    empty.textContent = 'Koneksi bermasalah. Coba lagi.';
                    empty.classList.remove('hidden');
                }
            }, 350);
        });
    }
}

/* Halaman PIN: timer saja, dan cegah kirim ganda. */
if (page === 'pin') {
    initTimerFromBody();
    preventDoubleSubmit();
}

/* Surat suara: pilih -> review -> konfirmasi. */
if (page === 'ballot') {
    const updateTimer = initTimerFromBody();

    pollStatus((status) => {
        if (updateTimer && status.remaining !== null) {
            updateTimer(status.remaining);
        }
    });

    initBallotSteps(() => {});
}

/* Bilik (Mode Resmi): status dari server; tidak ada data pemilih yang disimpan di laptop. */
async function boothStatus() {
    const response = await fetch(statusUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' });

    return response.json();
}

function pollBooth(onStatus, intervalMs = 2000) {
    const tick = async () => {
        try {
            onStatus(await boothStatus());
        } catch (error) {
            // Koneksi putus: coba lagi; layar tetap seperti semula.
        }

        setTimeout(tick, intervalMs);
    };

    setTimeout(tick, intervalMs);
}

// Laptop bilik: layar jangan meredup/tidur selama menunggu atau dipakai pemilih.
if (['booth-wait', 'booth-ballot', 'booth-done'].includes(page)) {
    keepScreenAwake();
}

if (page === 'booth-wait') {
    pollBooth((status) => {
        if (status.state === 'voting') {
            window.location.replace(body.dataset.ballotUrl);
        } else if (status.state === 'unpaired') {
            window.location.replace(body.dataset.startUrl);
        }
    });
}

if (page === 'booth-ballot') {
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    let touched = false;

    initBallotSteps(() => {
        if (touched) {
            return;
        }

        touched = true;
        fetch(body.dataset.touchUrl, { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' } }).catch(() => {});
    });

    // Izin dibatalkan petugas / hangus / bilik dilepas: kembali ke layar tunggu.
    pollBooth((status) => {
        if (status.state !== 'voting') {
            window.location.replace(body.dataset.startUrl);
        }
    }, 3000);
}

if (page === 'booth-done') {
    setTimeout(() => window.location.replace(body.dataset.startUrl), 5000);
}

/* Surat suara panjang: saring kartu calon berdasarkan nama atau nomor (mis. "23", "sutr"). */
function initCandidateFilter() {
    const input = document.querySelector('[data-candidate-filter]');

    if (!input) {
        return;
    }

    const empty = document.querySelector('[data-candidate-filter-empty]');
    const cards = [...document.querySelectorAll('.candidate')];
    const normalize = (value) => value.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').trim();

    // Kotak cari ada di dalam form surat suara: Enter jangan sampai mengirim suara tanpa langkah periksa.
    input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            input.blur();
        }
    });

    input.addEventListener('input', () => {
        const query = normalize(input.value);
        const digits = query.replace(/^0+/, '');
        let shown = 0;

        cards.forEach((card) => {
            const number = (card.dataset.number || '').replace(/^0+/, '');
            const match = query === ''
                || normalize(card.dataset.name || '').includes(query)
                || (/^\d+$/.test(query) && number === digits);

            card.classList.toggle('hidden', !match);
            shown += match ? 1 : 0;
        });

        empty?.classList.toggle('hidden', shown > 0);
    });
}

function initBallotSteps(onChoose) {
    initCandidateFilter();

    const form = document.querySelector('[data-ballot-form]');
    const choose = document.querySelector('[data-step="choose"]');
    const review = document.querySelector('[data-step="review"]');
    const next = document.querySelector('[data-next]');
    const back = document.querySelector('[data-back]');
    const nextBar = document.querySelector('[data-bar="choose"]');
    const reviewBar = document.querySelector('[data-bar="review"]');

    const hint = nextBar.querySelector('.actionbar__hint');
    const emptyHint = hint?.textContent ?? '';

    form.addEventListener('change', () => {
        const checked = form.querySelector('input[name="candidate"]:checked');
        next.disabled = !checked;

        // Petunjuk di atas tombol ikut berubah: sebutkan calon yang dipilih, bukan "pilih dulu".
        if (hint) {
            const card = checked?.closest('.candidate');
            hint.textContent = card ? `Dipilih: Nomor ${card.dataset.number} · ${card.dataset.name}` : emptyHint;
            hint.classList.toggle('actionbar__hint--chosen', Boolean(card));
        }

        onChoose();
    });

    next.addEventListener('click', () => {
        const checked = form.querySelector('input[name="candidate"]:checked');

        if (!checked) {
            return;
        }

        const source = checked.closest('.candidate');
        const photo = review.querySelector('[data-review-photo]');

        // Halaman lama (tanpa wadah foto) tetap aman: buat wadahnya bila belum ada.
        let photos = review.querySelector('[data-review-photos]');

        if (!photos) {
            photos = document.createElement('span');
            photos.className = 'review__photos';
            photos.dataset.reviewPhotos = '';
            photo.before(photos);
            photos.append(photo);
        }

        photo.replaceChildren();

        const image = source.dataset.photoLarge;

        if (image) {
            const img = document.createElement('img');
            img.src = image;
            img.alt = `Foto ${source.dataset.name}`;
            photo.append(img);
        } else {
            const initials = document.createElement('span');
            initials.className = 'photo__initials';
            // Belum ada foto: siluet orang (sama seperti kartu calon).
            initials.innerHTML = '<svg class="photo__silhouette" viewBox="0 0 100 100" aria-hidden="true"><circle cx="50" cy="38" r="19"></circle><path d="M14 100c0-21 16-36 36-36s36 15 36 36z"></path></svg>';
            photo.append(initials);
        }

        const badge = document.createElement('span');
        badge.className = 'badge';
        badge.textContent = source.dataset.number;
        photo.append(badge);

        // Calon berpasangan: foto wakil di samping foto ketua.
        review.querySelectorAll('[data-review-mate]').forEach((element) => element.remove());

        if (source.dataset.mateName) {
            const mate = document.createElement('span');
            mate.className = 'photo photo--mate';
            mate.dataset.reviewMate = '';

            if (source.dataset.matePhoto) {
                const img = document.createElement('img');
                img.src = source.dataset.matePhoto;
                img.alt = `Foto ${source.dataset.mateName}`;
                mate.append(img);
            } else {
                const silhouette = document.createElement('span');
                silhouette.className = 'photo__initials';
                silhouette.innerHTML = '<svg class="photo__silhouette" viewBox="0 0 100 100" aria-hidden="true"><circle cx="50" cy="38" r="19"></circle><path d="M14 100c0-21 16-36 36-36s36 15 36 36z"></path></svg>';
                mate.append(silhouette);
            }

            photos.append(mate);
        }

        review.querySelector('[data-review-number]').textContent = `Nomor ${source.dataset.number}`;

        const name = review.querySelector('[data-review-name]');
        name.replaceChildren();

        if (source.dataset.mateName) {
            const ticket = document.createElement('span');
            ticket.className = 'ticket';

            [['Ketua', source.dataset.name], ['Wakil', source.dataset.mateName]].forEach(([role, person]) => {
                const row = document.createElement('span');
                row.className = 'ticket__row';
                const label = document.createElement('span');
                label.className = 'ticket__role';
                label.textContent = role;
                row.append(label, document.createTextNode(person));
                ticket.append(row);
            });

            name.append(ticket);
        } else {
            name.textContent = source.dataset.name;
        }

        const origin = review.querySelector('[data-review-origin]');

        if (origin) {
            origin.textContent = source.dataset.origin ? `Asal ${source.dataset.origin}` : '';
        }

        choose.classList.add('hidden');
        nextBar.classList.add('hidden');
        review.classList.remove('hidden');
        reviewBar.classList.remove('hidden');
        window.scrollTo({ top: 0 });
        review.querySelector('h1').focus();
    });

    back.addEventListener('click', () => {
        review.classList.add('hidden');
        reviewBar.classList.add('hidden');
        choose.classList.remove('hidden');
        nextBar.classList.remove('hidden');
    });

    preventDoubleSubmit();
}

/* Selesai: kembali ke awal otomatis (dengan hitung mundur) agar HP bisa dipinjamkan ke warga berikutnya. */
if (page === 'done' && Number(body.dataset.autoReturn) > 0) {
    let left = Number(body.dataset.autoReturn);
    const counter = document.querySelector('[data-return-seconds]');

    const tick = () => {
        if (left <= 0) {
            window.location.replace(body.dataset.startUrl);

            return;
        }

        if (counter) {
            counter.textContent = String(left);
        }

        left--;
        setTimeout(tick, 1000);
    };

    tick();
}

function preventDoubleSubmit() {
    document.querySelectorAll('form[data-once]').forEach((form) => {
        form.addEventListener('submit', () => {
            form.querySelectorAll('button[type="submit"]').forEach((button) => {
                button.disabled = true;
                button.textContent = 'Menyimpan...';
            });
        });
    });
}

/*
 * Visi & misi calon: tombol di kartu calon membuka <dialog>. Klik tombol tidak ikut memilih calon
 * (tombol berada di dalam label radio), dan klik di luar kotak menutup dialog.
 */
document.addEventListener('click', (event) => {
    const opener = event.target.closest('[data-profile-open]');

    if (opener) {
        event.preventDefault();
        event.stopPropagation();
        document.getElementById(opener.dataset.profileOpen)?.showModal();

        return;
    }

    if (event.target.closest('[data-profile-close]')) {
        event.target.closest('dialog')?.close();

        return;
    }

    if (event.target instanceof HTMLDialogElement && event.target.classList.contains('profile')) {
        event.target.close();
    }
});
