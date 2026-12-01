/* Touch controls for the same HTML media element used by Moodle's progress tracker. */
(() => {
    'use strict';

    function initialise() {
        const deck = document.querySelector('.sam-mobile-deck');
        if (!deck) {
            return;
        }

        const video = deck.querySelector('video');
        const panel = deck.querySelector('.sam-mobile-controls');
        const overlay = deck.querySelector('.sam-mobile-overlay');
        const control = key => deck.querySelector('[data-sam-control="' + key + '"]');
        const seek = deck.querySelector('[data-sam-seek]');
        const now = deck.querySelector('[data-sam-time="position"]');
        const total = deck.querySelector('[data-sam-time="duration"]');
        const buffering = deck.querySelector('[data-sam-buffering]');
        const failure = document.querySelector('.sam-playback-error [data-sam-error-text]');
        const number = new Intl.NumberFormat('fa-IR', {minimumIntegerDigits: 2, useGrouping: false});
        let dragging = false;
        let errorRevision = 0;

        const time = seconds => {
            const value = Number.isFinite(seconds) ? Math.max(0, Math.floor(seconds)) : 0;
            const minutes = Math.floor(value / 60);
            const hours = Math.floor(minutes / 60);
            const tail = number.format(minutes % 60) + ':' + number.format(value % 60);
            return hours ? number.format(hours) + ':' + tail : tail;
        };
        function setIcon(button, icon, label) {
            button.firstElementChild.className = 'fa fa-' + icon;
            button.setAttribute('aria-label', label);
            button.title = label;
        }
        function updateTimeline() {
            const duration = Number.isFinite(video.duration) ? video.duration : 0;
            seek.disabled = duration === 0;
            seek.max = String(duration);
            if (!dragging) {
                seek.value = String(video.currentTime);
            }
            const position = Number(seek.value);
            seek.style.setProperty('--sam-played', (duration ? position / duration * 100 : 0) + '%');
            seek.setAttribute('aria-valuetext', time(position) + ' از ' + time(duration));
            now.textContent = time(position);
            total.textContent = time(duration);
        }
        function updatePlayback() {
            const stopped = video.paused || video.ended;
            overlay.hidden = !stopped;
            setIcon(control('play'), stopped ? 'play' : 'pause', stopped ? 'پخش ویدیو' : 'توقف موقت');
            buffering.hidden = true;
        }
        function waitForMedia() {
            if (!video.paused) {
                buffering.textContent = 'در حال بارگیری ویدیو…';
                buffering.hidden = false;
            }
        }
        async function explainError() {
            buffering.hidden = true;
            const url = video.currentSrc || video.querySelector('source')?.src;
            if (deck.dataset.samAndroid !== '1' || !url || !failure) {
                return;
            }
            const revision = ++errorRevision;
            try {
                const response = await fetch(url, {method: 'HEAD', credentials: 'same-origin', cache: 'no-store', redirect: 'manual'});
                if (revision !== errorRevision || video.readyState >= HTMLMediaElement.HAVE_METADATA) {
                    return;
                }
                failure.textContent = response.ok
                    ? 'فایل از سرور در دسترس است. اگر دوباره پخش نشد، نسخهٔ MP4 با تصویر H.264 و صدای AAC را از مدیر بخواهید.'
                    : 'اتصال پخش برقرار نشد. صفحهٔ جلسه را دوباره از داخل همان دوره باز کنید.';
            } catch {
                if (revision === errorRevision) {
                    failure.textContent = 'ارتباط با سرور قطع شد. اتصال گوشی به شبکهٔ آکادمی را بررسی کنید.';
                }
            }
        }
        function togglePlayback() {
            if (!video.paused) {
                video.pause();
                return;
            }
            if (video.error || video.networkState === HTMLMediaElement.NETWORK_NO_SOURCE) {
                video.load();
            }
            void video.play().catch(explainError);
        }
        function jump(seconds) {
            if (Number.isFinite(video.duration)) {
                video.currentTime = Math.max(0, Math.min(video.duration, video.currentTime + seconds));
            }
        }

        control('play-large').addEventListener('click', togglePlayback);
        control('play').addEventListener('click', togglePlayback);
        control('back').addEventListener('click', () => jump(-10));
        control('forward').addEventListener('click', () => jump(10));
        control('mute').addEventListener('click', () => { video.muted = !video.muted; });
        video.addEventListener('volumechange', () => {
            setIcon(control('mute'), video.muted ? 'volume-off' : 'volume-up', video.muted ? 'وصل صدا' : 'قطع صدا');
        });
        const rates = [1, 1.25, 1.5, 2, .75];
        control('speed').addEventListener('click', () => {
            video.playbackRate = rates[(rates.indexOf(video.playbackRate) + 1) % rates.length];
        });
        video.addEventListener('ratechange', () => {
            const rate = video.playbackRate.toLocaleString('fa-IR');
            control('speed').textContent = rate + '×';
            control('speed').setAttribute('aria-label', 'سرعت پخش ' + rate + ' برابر');
        });
        const captions = Array.from(video.textTracks).filter(track => ['subtitles', 'captions'].includes(track.kind));
        if (captions.length) {
            const label = document.createElement('label');
            label.className = 'sam-mobile-captions';
            const select = document.createElement('select');
            select.append(new Option('خاموش', '-1'));
            captions.forEach((track, index) => {
                select.append(new Option(track.label || track.language, String(index)));
            });
            select.value = String(captions.findIndex(track => track.mode === 'showing'));
            select.addEventListener('change', () => {
                captions.forEach((track, index) => {
                    track.mode = index === Number(select.value) ? 'showing' : 'disabled';
                });
            });
            label.append('زیرنویس', select);
            panel.append(label);
        }

        if (deck.requestFullscreen || video.webkitEnterFullscreen) {
            control('fullscreen').addEventListener('click', () => {
                if (document.fullscreenElement) {
                    void document.exitFullscreen().catch(() => {});
                } else if (deck.requestFullscreen) {
                    void deck.requestFullscreen().catch(() => video.webkitEnterFullscreen?.());
                } else {
                    video.webkitEnterFullscreen();
                }
            });
            document.addEventListener('fullscreenchange', () => {
                const expanded = document.fullscreenElement === deck;
                setIcon(control('fullscreen'), expanded ? 'compress' : 'expand', expanded ? 'خروج از تمام‌صفحه' : 'تمام‌صفحه');
            });
        } else {
            control('fullscreen').hidden = true;
        }

        seek.addEventListener('input', () => {
            dragging = true;
            updateTimeline();
        });
        seek.addEventListener('change', () => {
            video.currentTime = Number(seek.value);
            dragging = false;
            updateTimeline();
        });
        seek.addEventListener('pointercancel', () => {
            dragging = false;
            updateTimeline();
        });
        ['timeupdate', 'durationchange', 'loadedmetadata'].forEach(event => video.addEventListener(event, updateTimeline));
        ['play', 'pause', 'playing', 'ended'].forEach(event => video.addEventListener(event, updatePlayback));
        ['waiting', 'stalled'].forEach(event => video.addEventListener(event, waitForMedia));
        video.addEventListener('playing', () => { errorRevision++; });
        video.addEventListener('error', explainError);
        video.querySelector('source:last-of-type')?.addEventListener('error', explainError);

        panel.hidden = false;
        deck.classList.add('sam-mobile-ready');
        video.controls = false;
        updateTimeline();
        updatePlayback();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialise, {once: true});
    } else {
        initialise();
    }
})();
