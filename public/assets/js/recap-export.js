(function () {
    'use strict';

    function localImageUrl(value) {
        if (typeof value !== 'string' || !value.startsWith('/api/image.php?')) return value;
        try {
            const url = new URL(value, window.location.href);
            if (url.origin !== window.location.origin || url.pathname !== '/api/image.php') return value;
            if (!url.searchParams.has('locale') && document.documentElement?.lang) url.searchParams.set('locale', document.documentElement.lang);
            return url.pathname + url.search + url.hash;
        } catch (_) { return value; }
    }


    const button = document.querySelector('[data-recap-export]');
    if (!button || typeof HTMLCanvasElement === 'undefined') {
        return;
    }

    const tr = (key, fallback, params = {}) => {
        try { const value = window.JellydashI18n?.t('recap.' + key, params); return value && value !== 'recap.' + key ? value : fallback; } catch (_) { return fallback; }
    };
    const countLabel = (count) => tr('play_count', `${count} ${count === 1 ? 'play' : 'plays'}`, { count });
    const number = (value) => {
        try { return window.JellydashI18n?.number(Number(value)) ?? String(value); } catch (_) { return String(value); }
    };
    const W = 1080;
    const H = 1350;
    const PAD = 72;
    const PURPLE = '#9274ed';
    const PURPLE_SOFT = '#d2c3ff';
    const TEXT = '#f4f2fb';
    const MUTED = 'rgba(255,255,255,.58)';
    const LOW = 'rgba(255,255,255,.56)';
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
            image.src = localImageUrl(width ? url.replace(/maxWidth=\d+/, 'maxWidth=' + width) : url);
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

    function drawPoster(ctx, image, x, y, w, h, index) {
        ctx.save();
        ctx.beginPath();
        ctx.roundRect(x, y, w, h, 14);
        ctx.clip();
        const gradient = ctx.createLinearGradient(x, y, x + w, y + h);
        gradient.addColorStop(0, ['#564581', '#295354', '#754454'][index]);
        gradient.addColorStop(1, '#120f1c');
        ctx.fillStyle = gradient;
        ctx.fillRect(x, y, w, h);
        if (image) {
            cover(ctx, image, x, y, w, h);
        } else {
            ctx.fillStyle = TEXT;
            ctx.font = font(800, Math.round(Math.min(w, h) * .58));
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(String(index + 1).padStart(2, '0'), x + w / 2, y + h / 2, w - 24);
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

    function privacyCopy(source, hide) {
        return {
            ...source,
            scope: hide.names
                ? (source.personal ? tr('private_scope', 'Personal recap') : tr('all_viewers', 'All viewers'))
                : source.scope,
            viewers: source.viewers.map((person, i) => ({
                ...person,
                name: hide.names ? tr('private_viewer', 'Viewer ' + (i + 1), {rank: i + 1}) : person.name,
                initials: hide.names ? String(i + 1) : person.initials,
                avatarUrl: hide.avatars ? null : person.avatarUrl,
            })),
            titles: hide.titles ? [] : source.titles,
        };
    }

    function drawActivity(ctx, data, y, height) {
        const points = data.annual ? data.months : (data.days || []).map((seconds, i) => ({
            seconds, label: i === 0 || (i + 1) % 5 === 0 ? number(i + 1) : '',
        }));
        heading(ctx, data.annual ? tr('monthly_watch', 'Watch time by month') : tr('daily_watch_time', 'Daily watch time'), y);
        const peak = Math.max(1, ...points.map(point => point.seconds));
        const spacing = (W - PAD * 2) / points.length;
        const width = spacing * (data.annual ? 0.72 : 0.76);
        ctx.textAlign = 'center';
        ctx.font = font(600, 20);
        points.forEach((point, i) => {
            const x = PAD + spacing * (i + 0.5);
            const h = Math.max(5, height * point.seconds / peak);
            ctx.fillStyle = point.future ? LOW : MUTED;
            ctx.fillText(fit(ctx, point.label, spacing), x, y + height + 60);
            if (point.future) return;
            ctx.fillStyle = point.seconds === 0 ? 'rgba(255,255,255,.12)' : point.seconds === peak ? PURPLE_SOFT : PURPLE;
            ctx.beginPath();
            ctx.roundRect(x - width / 2, y + height + 28 - h, width, h, 6);
            ctx.fill();
        });
        ctx.textAlign = 'left';
    }

    function drawYearViewers(ctx, data, avatars, hideAvatars, y) {
        heading(ctx, tr('top_viewers', 'Top viewers'), y);
        const width = (W - PAD * 2) / data.viewers.length;
        data.viewers.forEach((person, i) => {
            let x = PAD + i * width;
            const end = x + width - 18;
            if (!hideAvatars) {
                drawAvatar(ctx, person, avatars[i], x, y + 28, 64, i);
                x += 82;
            }
            ctx.textAlign = 'left';
            ctx.textBaseline = 'alphabetic';
            ctx.fillStyle = TEXT;
            ctx.font = font(700, 26);
            ctx.fillText(fit(ctx, person.name, end - x), x, y + 52);
            ctx.fillStyle = PURPLE_SOFT;
            ctx.font = font(600, 22);
            ctx.fillText(person.duration, x, y + 84, end - x);
        });
    }

    function drawHighlights(ctx, data, y, compact = false) {
        const items = data.annual ? [
            [tr('busiest_month', 'Busiest month'), data.bestMonth, data.bestMonthDuration],
            [tr('longest_day', 'Longest viewing day'), data.bestDay, data.bestDuration],
            [tr('peak_weekday', 'Most popular weekday'), data.weekday],
            [tr('peak_hour', 'Most popular hour'), data.hour],
        ] : [[tr('busiest_day', 'Busiest day'), data.bestDay, data.bestDuration]];
        const width = (W - PAD * 2) / 2;
        const visible = items.filter(([, value]) => value);
        visible.slice(0, compact ? 2 : visible.length).forEach(([label, value, duration], index) => {
            const x = PAD + (index % 2) * width;
            const top = y + 170 * Math.floor(index / 2);
            ctx.fillStyle = MUTED;
            ctx.font = font(600, 24);
            ctx.fillText(fit(ctx, label, width - 12), x, top);
            ctx.fillStyle = TEXT;
            ctx.font = font(800, 44);
            ctx.fillText(fit(ctx, value, width - 12), x, top + 55);
            if (duration) {
                ctx.fillStyle = PURPLE_SOFT;
                ctx.font = font(600, 26);
                ctx.fillText(fit(ctx, duration, width - 12), x, top + 96);
            }
        });
    }

    async function render(source, hide = {}) {
        const data = privacyCopy(source, hide);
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
        const showProfile = data.personal && !hide.avatars && data.viewers.length;
        const headerWidth = W - PAD * 2 - (showProfile ? 134 : 0);
        if (showProfile) drawAvatar(ctx, data.viewers[0], avatars[0], W - PAD - 112, PAD + 4, 112, 0);
        let y = PAD + 22;
        ctx.fillStyle = PURPLE_SOFT;
        ctx.font = font(700, 22);
        const kicker = data.annual ? 'JELLYDASH · ' + tr('year_title', 'Year in Review').toLocaleUpperCase(document.documentElement?.lang)
            : tr('png_kicker', `JELLYDASH · ${data.year} MONTHLY RECAP`, { year: String(data.year) });
        ctx.fillText(fit(ctx, kicker, headerWidth), PAD, y);
        y += 104;
        // A complete message allows the month to move in either language while
        // retaining the two type treatments used in the original heading.
        const marker = '__MONTH__';
        const headingText = tr('cover_title', `${marker} on screen.`, { month: marker });
        const name = String(data.monthName ?? '');
        const coverMonth = name ? name[0].toLocaleUpperCase(document.documentElement?.lang || 'en') + name.slice(1) : name;
        const pieces = headingText.split(marker);
        if (data.annual) {
            ctx.fillStyle = TEXT;
            ctx.font = font(800, 108);
            ctx.fillText(data.year, PAD, y);
        } else if (pieces.length === 2) {
            ctx.font = font(600, 44);
            const prefixWidth = ctx.measureText(pieces[0]).width;
            const suffixWidth = ctx.measureText(pieces[1]).width;
            ctx.font = font(800, 104);
            const monthWidth = ctx.measureText(coverMonth).width;
            const scale = Math.min(1, headerWidth / Math.max(1, prefixWidth + monthWidth + suffixWidth));
            ctx.save();
            ctx.translate(PAD, y);
            ctx.scale(scale, scale);
            ctx.fillStyle = PURPLE;
            ctx.font = font(600, 44);
            ctx.fillText(pieces[0], 0, 0);
            ctx.fillStyle = TEXT;
            ctx.font = font(800, 104);
            ctx.fillText(coverMonth, prefixWidth, 0);
            ctx.fillStyle = PURPLE;
            ctx.font = font(600, 44);
            ctx.fillText(pieces[1], prefixWidth + monthWidth, 0);
            ctx.restore();
        } else {
            ctx.fillStyle = TEXT;
            ctx.font = font(800, 74);
            ctx.fillText(fit(ctx, headingText, headerWidth), PAD, y);
        }
        y += 46;
        ctx.fillStyle = MUTED;
        ctx.font = font(500, 26);
        const scope = data.annual ? data.scope + ' · ' + data.period : data.scope;
        ctx.fillText(fit(ctx, scope, headerWidth), PAD, y);

        // Stats
        y += 58;
        const stats = [
            [tr('watch_time', 'Watch time'), data.watch],
            [tr('plays', 'Plays'), number(data.plays)],
            [tr('movies_series', 'Movies & series'), number(data.titleCount)],
            [tr('active_days', 'Active days'), number(data.activeDays)],
        ];
        const statWidth = (W - PAD * 2) / stats.length;
        const textWidth = statWidth - 16;
        stats.forEach(([label, value], index) => {
            const x = PAD + index * statWidth;
            ctx.fillStyle = LOW;
            ctx.font = font(600, 19);
            ctx.fillText(fit(ctx, label.toLocaleUpperCase(document.documentElement?.lang || 'en'), textWidth), x, y);
            ctx.fillStyle = index === 0 ? PURPLE_SOFT : TEXT;
            const valueText = String(value);
            const valueSize = 42;
            ctx.font = font(800, valueSize);
            const valueWidth = ctx.measureText(valueText).width;
            if (valueWidth > textWidth) {
                ctx.font = font(800, Math.max(1, Math.floor(valueSize * textWidth / valueWidth)));
            }
            ctx.fillText(valueText, x, y + 52, textWidth);
        });
        if (data.estimated) {
            ctx.fillStyle = MUTED;
            ctx.font = font(500, 20);
            ctx.fillText(tr('estimated_label', `${data.estimated} estimated`, { duration: data.estimated }), PAD, y + 84);
        }

        y += 120;
        divider(ctx, y);
        if (data.personal) {
            // Show when this viewer watched instead of ranking one person.
            const height = data.titles.length ? 114 : 238;
            drawActivity(ctx, data, y + 54, height);
            y += height + 172;
            if (data.titles.length) {
                drawHighlights(ctx, data, y, true);
                y += 128;
            }
        } else if (data.annual) {
            const height = data.titles.length ? 98 : 150;
            drawActivity(ctx, data, y + 54, height);
            y += height + 184;
            drawYearViewers(ctx, data, avatars, hide.avatars, y);
            y += 132;
        } else {
            drawMonthlyViewers(ctx, data, avatars, hide.avatars, y + 58);
            y += 118 + Math.max(1, data.viewers.length) * 104;
        }

        divider(ctx, y);
        if (data.titles.length) {
            drawTitles(ctx, data, posters, y + 58);
        } else if (data.annual || data.personal) {
            drawHighlights(ctx, data, y + 64);
        } else {
            drawActivity(ctx, data, y + 58, 158);
            drawHighlights(ctx, data, y + 347);
        }

        ctx.fillStyle = LOW;
        ctx.font = font(500, 19);
        ctx.textAlign = 'right';
        const footer = data.interrupted ? tr('png_interrupted', 'Some plays may be missing · Jellydash')
            : tr('png_footer', 'Recorded History · Jellydash');
        ctx.fillText(footer, W - PAD, H - 40, W - 2 * PAD);

        return canvas;
    }

    function drawMonthlyViewers(ctx, data, avatars, hideAvatars, y) {
        heading(ctx, tr('top_viewers', 'Top viewers'), y);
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
            if (!hideAvatars) drawAvatar(ctx, person, avatars[index], PAD + 40, top, size, index);
            const textX = PAD + 40 + (hideAvatars ? 0 : size + 24);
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
            ctx.fillText(fit(ctx, tr('watch_share', `${person.plays} ${person.plays === 1 ? 'play' : 'plays'} · ${person.percent}% of watch time`, { plays: countLabel(person.plays), percent: person.percent }), right - textX), textX, top + 78);
        });

    }

    function drawTitles(ctx, data, posters, y) {
        heading(ctx, tr('most_watched', 'Most watched'), y);
        y += 30;
        const gap = 36;
        const posterWidth = (W - PAD * 2 - gap * 2) / 3;
        const posterHeight = Math.min(posterWidth * 1.5, H - y - 170);
        if (data.titles.length === 1) {
            const title = data.titles[0];
            const height = Math.min(380, H - y - 100);
            const width = Math.round(height * 2 / 3);
            drawPoster(ctx, posters[0], PAD, y, width, height, 0);
            const x = PAD + width + gap;
            const available = W - PAD - x;
            ctx.fillStyle = TEXT;
            ctx.font = font(700, 38);
            const lines = wrap(ctx, title.title, available, 4);
            const top = y + height / 2 - (lines.length - 1) * 23 - 5;
            lines.forEach((line, i) => ctx.fillText(line, x, top + i * 46));
            ctx.fillStyle = MUTED;
            ctx.font = font(500, 26);
            ctx.fillText(`${title.duration} · ${countLabel(title.plays)}`, x, top + lines.length * 46, available);
            return;
        }

        const left = PAD + (3 - data.titles.length) * (posterWidth + gap) / 2;
        data.titles.forEach((title, index) => {
            const x = left + index * (posterWidth + gap);
            drawPoster(ctx, posters[index], x, y, posterWidth, posterHeight, index);
            if (posters[index]) {
                ctx.fillStyle = 'rgba(11,10,17,.82)';
                ctx.beginPath();
                ctx.arc(x + 30, y + 30, 20, 0, Math.PI * 2);
                ctx.fill();
                ctx.fillStyle = TEXT;
                ctx.font = font(800, 22);
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillText(String(index + 1), x + 30, y + 31);
            }
            ctx.fillStyle = TEXT;
            ctx.textAlign = 'left';
            ctx.textBaseline = 'alphabetic';
            ctx.font = font(700, 25);
            const lines = wrap(ctx, title.title, posterWidth, 2);
            lines.forEach((line, lineIndex) => {
                ctx.fillText(line, x, y + posterHeight + 38 + lineIndex * 30);
            });
            ctx.fillStyle = MUTED;
            ctx.font = font(500, 20);
            ctx.fillText(`${title.duration} · ${countLabel(title.plays)}`, x, y + posterHeight + 38 + lines.length * 30 + 4, posterWidth);
        });
    }

    const dialog = document.querySelector('[data-recap-export-dialog]');
    const preview = dialog?.querySelector('[data-recap-export-preview]');
    const status = dialog?.querySelector('[data-recap-export-status]');
    const image = dialog?.querySelector('[data-recap-export-image]');
    const download = dialog?.querySelector('[data-recap-export-download]');
    const share = dialog?.querySelector('[data-recap-export-share]');
    const data = JSON.parse(button.dataset.recapExport);
    let exported = null;

    const privacy = dialog ? Array.from(dialog.querySelectorAll('[data-recap-hide]')) : [];
    const summary = dialog?.querySelector('[data-private-summary]');
    const fullSummary = summary?.textContent;
    let generation = 0;

    function clearExport() {
        ++generation;
        if (exported) URL.revokeObjectURL(exported.url);
        exported = null;
        image.replaceChildren();
        download.disabled = true;
        share.hidden = true;
    }

    function setLoading(message) {
        preview.setAttribute('aria-busy', 'true');
        status.textContent = message;
        status.hidden = false;
        image.hidden = true;
        download.disabled = true;
        share.hidden = true;
    }

    async function refresh() {
        clearExport();
        const current = generation;
        const hide = Object.fromEntries(privacy.map(input => [input.dataset.recapHide, input.checked]));
        if (summary) summary.textContent = Object.values(hide).some(Boolean) ? summary.dataset.privateSummary : fullSummary;
        setLoading(tr('preparing_preview', 'Preparing preview…'));
        try {
            const canvas = await render(data, hide);
            if (generation !== current || !dialog.open) return;
            const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/png'));
            if (generation !== current || !dialog.open) return;
            if (!blob) throw new Error('PNG export failed');
            // Show the exact canvas we encoded. Only the download uses a blob URL.
            exported = {blob, url: URL.createObjectURL(blob)};
            image.replaceChildren(canvas);
            image.hidden = false;
            status.hidden = true;
            preview.removeAttribute('aria-busy');
            download.disabled = false;
        } catch (error) {
            if (generation !== current) return;
            clearExport();
            setLoading(tr('image_error', 'The image could not be created. Close this window and try again.'));
            preview.removeAttribute('aria-busy');
            return;
        }

        try {
            const file = new File([exported.blob], data.file, {type: 'image/png'});
            share.hidden = !(navigator.share && navigator.canShare?.({files: [file]}));
        } catch (_) {
            share.hidden = true;
        }
    }

    button.addEventListener('click', () => {
        if (!dialog || typeof dialog.showModal !== 'function') return;
        if (!dialog.open) dialog.showModal();
        refresh();
    });
    privacy.forEach(input => input.addEventListener('change', refresh));
    dialog?.addEventListener('close', () => { if (!dialog.open) clearExport(); });

    const selectors = Array.from(button.form?.querySelectorAll('select') || []);
    const matchReport = () => {
        button.disabled = selectors.some(select => !select.selectedOptions[0]?.defaultSelected);
    };
    selectors.forEach(select => select.addEventListener('change', matchReport));
    window.addEventListener?.('pageshow', matchReport);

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
                title: data.annual ? tr('year_share', data.year + ' in review', {year: data.year})
                    : tr('share_title', `${data.monthName} ${data.year} recap`, { month: String(data.monthName), year: String(data.year) }),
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
