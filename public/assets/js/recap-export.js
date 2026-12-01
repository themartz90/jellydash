(function () {
    'use strict';

    const button = document.querySelector('[data-recap-export]');
    if (!button || typeof HTMLCanvasElement === 'undefined') {
        return;
    }

    const W = 1080;
    const H = 1350;
    const PAD = 72;
    const PURPLE = '#9274ed';
    const PURPLE_SOFT = '#d2c3ff';
    const TEXT = '#f4f2fb';
    const MUTED = 'rgba(255,255,255,.58)';
    const LOW = 'rgba(255,255,255,.38)';
    const AVATAR_COLORS = [['#7c5cff', '#b06bff'], ['#1fb6a6', '#34d8a6'], ['#f0913a', '#f7b955']];

    const fontFamily = () => getComputedStyle(document.body).fontFamily || 'system-ui, sans-serif';
    const font = (weight, size) => `${weight} ${size}px ${fontFamily()}`;

    function loadImage(url, width) {
        return new Promise((resolve) => {
            if (!url) {
                resolve(null);
                return;
            }
            const image = new Image();
            image.decoding = 'async';
            image.onload = () => resolve(image.naturalWidth > 0 ? image : null);
            image.onerror = () => resolve(null);
            image.src = width ? url.replace(/maxWidth=\d+/, 'maxWidth=' + width) : url;
        });
    }

    function fit(ctx, text, maxWidth) {
        let value = String(text);
        if (ctx.measureText(value).width <= maxWidth) {
            return value;
        }
        while (value.length > 1 && ctx.measureText(value + '…').width > maxWidth) {
            value = value.slice(0, -1);
        }
        return value.trimEnd() + '…';
    }

    function wrap(ctx, text, maxWidth, maxLines) {
        const words = String(text).split(/\s+/);
        const lines = [];
        let line = '';
        for (const word of words) {
            const next = line ? line + ' ' + word : word;
            if (ctx.measureText(next).width <= maxWidth || line === '') {
                line = next;
            } else {
                lines.push(line);
                line = word;
            }
        }
        if (line) {
            lines.push(line);
        }
        if (lines.length > maxLines) {
            const rest = lines.slice(maxLines - 1).join(' ');
            lines.length = maxLines;
            lines[maxLines - 1] = fit(ctx, rest + '…', maxWidth);
        }
        return lines.map((value) => fit(ctx, value, maxWidth));
    }

    function cover(ctx, image, x, y, w, h) {
        const scale = Math.max(w / image.naturalWidth, h / image.naturalHeight);
        const sw = w / scale;
        const sh = h / scale;
        ctx.drawImage(image, (image.naturalWidth - sw) / 2, (image.naturalHeight - sh) / 2, sw, sh, x, y, w, h);
    }

    function drawAvatar(ctx, person, image, x, y, size, index) {
        ctx.save();
        ctx.beginPath();
        ctx.arc(x + size / 2, y + size / 2, size / 2, 0, Math.PI * 2);
        ctx.clip();
        if (image) {
            cover(ctx, image, x, y, size, size);
        } else {
            const [from, to] = AVATAR_COLORS[index % AVATAR_COLORS.length];
            const gradient = ctx.createLinearGradient(x, y, x + size, y + size);
            gradient.addColorStop(0, from);
            gradient.addColorStop(1, to);
            ctx.fillStyle = gradient;
            ctx.fillRect(x, y, size, size);
            ctx.fillStyle = '#fff';
            ctx.font = font(800, size * 0.36);
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(person.initials || '?', x + size / 2, y + size / 2 + 1);
        }
        ctx.restore();
    }

    function drawPoster(ctx, title, image, x, y, w, h) {
        ctx.save();
        ctx.beginPath();
        ctx.roundRect(x, y, w, h, 14);
        ctx.clip();
        const gradient = ctx.createLinearGradient(x, y, x + w, y + h);
        gradient.addColorStop(0, '#33284c');
        gradient.addColorStop(1, '#120f1c');
        ctx.fillStyle = gradient;
        ctx.fillRect(x, y, w, h);
        if (image) {
            cover(ctx, image, x, y, w, h);
        } else {
            ctx.fillStyle = MUTED;
            ctx.font = font(700, 22);
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            wrap(ctx, title.title, w - 32, 4).forEach((line, index, lines) => {
                ctx.fillText(line, x + w / 2, y + h / 2 + (index - (lines.length - 1) / 2) * 28);
            });
        }
        ctx.restore();
        ctx.strokeStyle = 'rgba(255,255,255,.08)';
        ctx.lineWidth = 2;
        ctx.beginPath();
        ctx.roundRect(x, y, w, h, 14);
        ctx.stroke();
    }

    function divider(ctx, y) {
        ctx.fillStyle = 'rgba(255,255,255,.08)';
        ctx.fillRect(PAD, y, W - PAD * 2, 2);
    }

    function heading(ctx, text, y) {
        ctx.fillStyle = TEXT;
        ctx.font = font(800, 34);
        ctx.textAlign = 'left';
        ctx.textBaseline = 'alphabetic';
        ctx.fillText(text, PAD, y);
    }

    async function render(data) {
        if (document.fonts && document.fonts.ready) {
            await document.fonts.ready;
        }
        // Same URLs as the page, so the browser reuses what is already loaded.
        const [avatars, posters] = await Promise.all([
            Promise.all(data.viewers.map((person) => loadImage(person.avatarUrl))),
            Promise.all(data.titles.map((title) => loadImage(title.poster))),
        ]);

        const canvas = document.createElement('canvas');
        canvas.width = W;
        canvas.height = H;
        const ctx = canvas.getContext('2d');

        // Background
        ctx.fillStyle = '#0b0a11';
        ctx.fillRect(0, 0, W, H);
        const glow = ctx.createRadialGradient(W * 0.85, 0, 0, W * 0.85, 0, W * 0.9);
        glow.addColorStop(0, 'rgba(124,92,255,.38)');
        glow.addColorStop(1, 'rgba(124,92,255,0)');
        ctx.fillStyle = glow;
        ctx.fillRect(0, 0, W, H);

        ctx.textAlign = 'left';
        ctx.textBaseline = 'alphabetic';

        // Header
        let y = PAD + 22;
        ctx.fillStyle = PURPLE_SOFT;
        ctx.font = font(700, 22);
        ctx.fillText(`JELLYDASH · ${data.year} MONTHLY RECAP`, PAD, y);
        y += 104;
        ctx.fillStyle = TEXT;
        ctx.font = font(800, 104);
        ctx.fillText(data.monthName, PAD, y);
        const monthWidth = ctx.measureText(data.monthName).width;
        ctx.fillStyle = PURPLE;
        ctx.font = font(600, 44);
        ctx.fillText(' on screen.', PAD + monthWidth, y);
        y += 46;
        ctx.fillStyle = MUTED;
        ctx.font = font(500, 26);
        ctx.fillText(fit(ctx, data.scope, W - PAD * 2), PAD, y);

        // Stats
        y += 58;
        const stats = [
            ['Watch time', data.watch],
            ['Plays', String(data.plays)],
            ['Movies & series', String(data.titleCount)],
            ['Active days', String(data.activeDays)],
        ];
        const statWidth = (W - PAD * 2) / stats.length;
        stats.forEach(([label, value], index) => {
            const x = PAD + index * statWidth;
            ctx.fillStyle = LOW;
            ctx.font = font(600, 19);
            ctx.fillText(label.toUpperCase(), x, y);
            ctx.fillStyle = index === 0 ? PURPLE_SOFT : TEXT;
            ctx.font = font(800, 42);
            ctx.fillText(fit(ctx, value, statWidth - 16), x, y + 52);
        });
        if (data.estimated) {
            ctx.fillStyle = MUTED;
            ctx.font = font(500, 20);
            ctx.fillText(`${data.estimated} estimated`, PAD, y + 84);
        }

        // Top viewers
        y += 120;
        divider(ctx, y);
        y += 58;
        heading(ctx, 'Top viewers', y);
        y += 34;
        const rowHeight = 104;
        const size = 72;
        data.viewers.forEach((person, index) => {
            const top = y + index * rowHeight;
            ctx.fillStyle = index === 0 ? PURPLE_SOFT : LOW;
            ctx.font = font(800, 30);
            ctx.textAlign = 'left';
            ctx.textBaseline = 'middle';
            ctx.fillText(String(index + 1), PAD, top + size / 2);
            drawAvatar(ctx, person, avatars[index], PAD + 40, top, size, index);
            const textX = PAD + 40 + size + 24;
            const right = W - PAD;
            ctx.textBaseline = 'alphabetic';
            ctx.fillStyle = MUTED;
            ctx.font = font(600, 26);
            ctx.textAlign = 'right';
            ctx.fillText(person.duration, right, top + 30);
            const durationWidth = ctx.measureText(person.duration).width;
            ctx.textAlign = 'left';
            ctx.fillStyle = TEXT;
            ctx.font = font(700, 30);
            ctx.fillText(fit(ctx, person.name, right - textX - durationWidth - 24), textX, top + 30);
            const barWidth = right - textX;
            ctx.fillStyle = 'rgba(255,255,255,.06)';
            ctx.beginPath();
            ctx.roundRect(textX, top + 44, barWidth, 8, 4);
            ctx.fill();
            ctx.fillStyle = PURPLE;
            ctx.beginPath();
            ctx.roundRect(textX, top + 44, Math.max(8, barWidth * Math.min(100, person.percent) / 100), 8, 4);
            ctx.fill();
            ctx.fillStyle = LOW;
            ctx.font = font(500, 20);
            ctx.fillText(`${person.plays} ${person.plays === 1 ? 'play' : 'plays'} · ${person.percent}% of watch time`, textX, top + 78);
        });

        // Most watched
        y += Math.max(1, data.viewers.length) * rowHeight + 26;
        divider(ctx, y);
        y += 58;
        if (data.titles.length) {
            heading(ctx, 'Most watched', y);
        } else {
            ctx.fillStyle = MUTED;
            ctx.font = font(500, 26);
            ctx.fillText('No movies or series to rank this month.', PAD, y);
        }
        y += 30;
        const gap = 36;
        const posterWidth = (W - PAD * 2 - gap * 2) / 3;
        const posterHeight = Math.min(posterWidth * 1.5, H - y - 170);
        data.titles.forEach((title, index) => {
            const x = PAD + index * (posterWidth + gap);
            drawPoster(ctx, title, posters[index], x, y, posterWidth, posterHeight);
            ctx.fillStyle = 'rgba(11,10,17,.82)';
            ctx.beginPath();
            ctx.arc(x + 30, y + 30, 20, 0, Math.PI * 2);
            ctx.fill();
            ctx.fillStyle = TEXT;
            ctx.font = font(800, 22);
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(String(index + 1), x + 30, y + 31);
            ctx.textAlign = 'left';
            ctx.textBaseline = 'alphabetic';
            ctx.font = font(700, 25);
            const lines = wrap(ctx, title.title, posterWidth, 2);
            lines.forEach((line, lineIndex) => {
                ctx.fillText(line, x, y + posterHeight + 38 + lineIndex * 30);
            });
            ctx.fillStyle = MUTED;
            ctx.font = font(500, 20);
            ctx.fillText(fit(ctx, `${title.duration} · ${title.plays} ${title.plays === 1 ? 'play' : 'plays'}`, posterWidth), x, y + posterHeight + 38 + lines.length * 30 + 4);
        });

        // Footer
        ctx.fillStyle = LOW;
        ctx.font = font(500, 19);
        ctx.textAlign = 'right';
        ctx.fillText('Recorded History · Jellydash', W - PAD, H - 40);

        return canvas;
    }

    const dialog = document.querySelector('[data-recap-export-dialog]');
    const preview = dialog?.querySelector('[data-recap-export-preview]');
    const status = dialog?.querySelector('[data-recap-export-status]');
    const image = dialog?.querySelector('[data-recap-export-image]');
    const download = dialog?.querySelector('[data-recap-export-download]');
    const share = dialog?.querySelector('[data-recap-export-share]');
    const data = JSON.parse(button.dataset.recapExport);
    let exported = null;

    async function prepare() {
        if (exported) {
            return exported;
        }
        const canvas = await render(data);
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
        if (!blob) {
            throw new Error('PNG export failed');
        }
        // The page CSP does not allow blob: images, so the preview shows the
        // canvas itself. The blob URL is only used for the download link.
        exported = { blob, canvas, url: URL.createObjectURL(blob) };
        return exported;
    }

    function setLoading(message) {
        preview.setAttribute('aria-busy', 'true');
        status.textContent = message;
        status.hidden = false;
        image.hidden = true;
        download.disabled = true;
        share.hidden = true;
    }

    button.addEventListener('click', async () => {
        if (!dialog || typeof dialog.showModal !== 'function') {
            return;
        }
        if (!dialog.open) {
            dialog.showModal();
        }
        if (!exported) {
            setLoading('Preparing preview…');
        }
        try {
            const { blob, canvas } = await prepare();
            if (canvas.parentNode !== image) {
                image.replaceChildren(canvas);
            }
            image.hidden = false;
            status.hidden = true;
            preview.removeAttribute('aria-busy');
            download.disabled = false;
            const file = typeof File === 'function' ? new File([blob], data.file, { type: 'image/png' }) : null;
            share.hidden = !(file && navigator.canShare && navigator.canShare({ files: [file] }));
        } catch (error) {
            console.error(error);
            setLoading('The image could not be created. Close this window and try again.');
            preview.removeAttribute('aria-busy');
        }
    });

    download?.addEventListener('click', () => {
        if (!exported) {
            return;
        }
        const link = document.createElement('a');
        link.href = exported.url;
        link.download = data.file;
        document.body.appendChild(link);
        link.click();
        link.remove();
    });

    share?.addEventListener('click', async () => {
        if (!exported) {
            return;
        }
        try {
            await navigator.share({
                files: [new File([exported.blob], data.file, { type: 'image/png' })],
                title: `${data.monthName} ${data.year} recap`,
            });
        } catch (error) {
            if (error && error.name !== 'AbortError') {
                console.error(error);
            }
        }
    });

    dialog?.querySelectorAll('[data-recap-export-close]').forEach((close) => {
        close.addEventListener('click', () => dialog.close());
    });
    dialog?.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });

    // Used by the browser smoke test to inspect the rendered PNG.
    window.jellydashRecapExport = { render };
})();
