<x-mcp::app :title="$title">
    <x-slot:head>
        <style>
            :root {
                color-scheme: light dark;
                --bg: var(--color-background-primary, light-dark(#ffffff, #1c1f26));
                --card: var(--color-background-secondary, light-dark(#f5f7fb, #242a36));
                --ink: var(--color-text-primary, light-dark(#1f2a44, #e8ecf5));
                --muted: var(--color-text-secondary, light-dark(#6b7280, #9aa3b5));
                --line: var(--color-border-primary, light-dark(#dfe3ec, #3a4252));
                --accent: #245ee0;
            }
            * { box-sizing: border-box; }
            [hidden] { display: none !important; }
            body { margin: 0; padding: 12px; font: 14px/1.45 var(--font-sans, system-ui, -apple-system, "Segoe UI", sans-serif); color: var(--ink); background: var(--bg); }
            h1 { font-size: 15px; margin: 0; }
            .sub, .meta { color: var(--muted); font-size: 12.5px; }
            .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px; margin-top: 10px; }
            .card { display: flex; flex-direction: column; gap: 6px; background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 10px; }
            .photo { width: calc(100% + 20px); margin: -10px -10px 2px; aspect-ratio: 4 / 3; object-fit: cover; border-radius: 12px 12px 0 0; background: var(--line); display: block; }
            .title { font-weight: 800; font-size: 15px; line-height: 1.3; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
            .price { font-size: 13.5px; font-weight: 700; font-variant-numeric: tabular-nums; }
            .units { font-size: 12.5px; font-weight: 700; color: light-dark(var(--accent), #8db1ff); }
            .chips { display: flex; gap: 5px; flex-wrap: wrap; }
            .chip { font-size: 11px; font-weight: 700; border: 1px solid var(--line); border-radius: 999px; padding: 2px 8px; color: var(--muted); }
            .facts { font-size: 12.5px; }
            button.open { margin-top: auto; align-self: flex-start; font: inherit; font-weight: 700; font-size: 12.5px; border: 0; border-radius: 8px; padding: 7px 14px; cursor: pointer; background: var(--accent); color: #fff; }
            .notes { margin-top: 10px; display: flex; flex-direction: column; gap: 4px; }
            .empty { color: var(--muted); }
        </style>
        <script type="module">
        // Draws find_projects' answer (the JSON in its text) as cards. Values go in as text, never as HTML; the one
        // thing a card does is open the development's page on the website.
        let app = null;
        const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined && text !== null) n.textContent = String(text); return n; };
        const peso = (n) => '₱' + Math.round(Number(n)).toLocaleString('en-PH');
        // ₱1.3M, ₱950K: short, for a sale price range.
        const short = (n) => { n = Number(n); const s = (v, u) => '₱' + (Math.round(v * 10) / 10).toLocaleString('en-PH') + u; return n >= 1e9 ? s(n / 1e9, 'B') : n >= 1e6 ? s(n / 1e6, 'M') : n >= 1e3 ? s(n / 1e3, 'K') : peso(n); };
        const span = (r, f) => !r ? null : (r.from === r.to ? f(r.from) : f(r.from) + ' – ' + f(r.to));
        const plural = (n, one, many) => n + ' ' + (n === 1 ? one : many);

        function open(url) {
            if (!url) return;
            const fallback = () => window.open(url, '_blank', 'noopener');
            try { const asked = app?.openLink?.({ url }); if (asked?.catch) asked.catch(fallback); else if (!asked) fallback(); } catch (e) { fallback(); }
        }

        function searched(s) {
            if (!s) return '';
            const price = s.price ? [s.price.from ? 'from ' + peso(s.price.from) : null, s.price.to ? 'up to ' + peso(s.price.to) : null].filter(Boolean).join(' ') : null;
            return [s.name ? '"' + s.name + '"' : null, s.type, s.category, s.place, s.bedrooms ? (s.bedrooms === 'studio' ? 'studio' : s.bedrooms + ' bedrooms') : null, price].filter(Boolean).join(' · ');
        }

        function card(r) {
            const c = el('div', 'card');
            if (r.photo) {
                const img = el('img', 'photo');
                img.alt = r.name?.text || 'Development photo';
                img.loading = 'lazy';
                img.src = r.photo;
                img.onerror = () => img.remove();
                c.append(img);
            }
            c.append(el('div', 'title', r.name?.text || 'Development'));
            const where = [r.place?.barangay, r.place?.city, r.place?.province].filter(Boolean).join(', ');
            if (where) c.append(el('div', 'meta', where));
            const u = r.live_units || {};
            const counts = [u.for_sale ? u.for_sale + ' for sale' : null, u.for_rent ? u.for_rent + ' for rent' : null, u.foreclosed ? u.foreclosed + ' foreclosed' : null].filter(Boolean).join(' · ');
            c.append(el('div', 'units', u.total ? plural(u.total, 'live unit', 'live units') + (counts ? ': ' + counts : '') : 'No live units now'));
            const p = r.price || {};
            if (p.for_sale) c.append(el('div', 'price', 'For sale ' + span(p.for_sale, short)));
            if (p.for_rent_a_month) c.append(el('div', 'price', 'For rent ' + span(p.for_rent_a_month, peso) + ' a month'));
            if (p.foreclosed) c.append(el('div', 'price', 'Foreclosed ' + span(p.foreclosed, short)));
            const beds = r.bedrooms ? span(r.bedrooms, (n) => n === 0 ? 'Studio' : String(n)) : null;
            const facts = [
                beds ? (beds === 'Studio' ? beds : beds + (r.bedrooms.to === 0 ? '' : ' bed')) : null,
                r.floor_area_sqm ? span(r.floor_area_sqm, (n) => Number(n).toLocaleString(undefined, { maximumFractionDigits: 1 })) + ' sqm' : null,
            ].filter(Boolean).join(' · ');
            if (facts) c.append(el('div', 'facts', facts));
            if ((r.unit_kinds || []).length) {
                const chips = el('div', 'chips');
                for (const k of r.unit_kinds.slice(0, 5)) chips.append(el('span', 'chip', k));
                c.append(chips);
            }
            if (r.link) { const b = el('button', 'open', 'Open'); b.type = 'button'; b.title = 'Open the development on filipinohomes.com'; b.addEventListener('click', () => open(r.link)); c.append(b); }
            return c;
        }

        function draw(result) {
            const root = document.getElementById('root');
            const text = result?.content?.find?.((c) => c.type === 'text')?.text;
            if (!text) return;
            root.replaceChildren();
            if (result.isError) { root.append(el('p', 'empty', text)); return; }
            let d; try { d = JSON.parse(text); } catch (e) { return; }
            const rows = d.rows || [];
            root.append(el('h1', '', rows.length ? rows.length + (d.more ? '+' : '') + ' Filipino Homes development' + (rows.length === 1 ? '' : 's') : 'No development fits that'));
            const s = searched(d.searched_for);
            if (s) root.append(el('div', 'sub', s));
            if (rows.length) { const grid = el('div', 'grid'); for (const r of rows) grid.append(card(r)); root.append(grid); }
            const notes = el('div', 'notes');
            for (const n of d.notes || []) notes.append(el('div', 'meta', n));
            root.append(notes);
            app?.autoResize?.();
        }

        createMcpApp(async (mcp) => {
            app = mcp;
            mcp.onToolResult((params) => draw(params));
            mcp.autoResize?.();
        });
        </script>
    </x-slot:head>

    <div id="root"><p class="empty">Loading the developments…</p></div>
</x-mcp::app>
