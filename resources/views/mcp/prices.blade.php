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
            .tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px; margin-top: 10px; }
            .tile { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 12px; }
            .tile .label { color: var(--muted); font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; }
            .tile .big { font-size: 26px; font-weight: 800; font-variant-numeric: tabular-nums; line-height: 1.2; margin-top: 2px; }
            .tile .meta { margin-top: 2px; }
            table { width: 100%; border-collapse: collapse; margin-top: 10px; font-variant-numeric: tabular-nums; font-size: 13px; }
            th, td { text-align: right; padding: 6px 8px; border-bottom: 1px solid var(--line); }
            th:first-child, td:first-child { text-align: left; color: var(--muted); font-weight: 600; }
            thead th { color: var(--muted); font-size: 12px; font-weight: 700; }
            .wider { margin-top: 10px; background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 10px 12px; font-size: 13px; }
            .notes { margin-top: 10px; display: flex; flex-direction: column; gap: 4px; }
            .empty { color: var(--muted); }
            .warn { font-size: 12.5px; font-weight: 700; margin-top: 10px; }
        </style>
        <script type="module">
        // Draws market_prices' answer (the JSON in its text). Values go in as text, never as HTML; it opens nothing.
        let app = null;
        const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined && text !== null) n.textContent = String(text); return n; };
        const peso = (n) => n === null || n === undefined ? '—' : '₱' + Math.round(Number(n)).toLocaleString('en-PH');
        const short = (n) => { n = Number(n); const s = (v, u) => '₱' + (Math.round(v * 10) / 10).toLocaleString('en-PH') + u; return n >= 1e9 ? s(n / 1e9, 'B') : n >= 1e6 ? s(n / 1e6, 'M') : peso(n); };
        const KINDS = { House: 'Houses', Condominium: 'Condominiums', Land: 'Lots', Commercial: 'Commercial properties' };

        function heading(d) {
            const what = KINDS[d.type] || 'Listings';
            const how = d.category === 'For Rent' ? 'for rent' : d.category === 'Foreclosed' ? 'foreclosed' : 'for sale';
            return what + ' ' + how + ' in ' + d.place;
        }

        function tile(label, value, meta) {
            const t = el('div', 'tile');
            t.append(el('div', 'label', label), el('div', 'big', value));
            if (meta) t.append(el('div', 'meta', meta));
            return t;
        }

        function draw(result) {
            const root = document.getElementById('root');
            const text = result?.content?.find?.((c) => c.type === 'text')?.text;
            if (!text) return;
            root.replaceChildren();
            if (result.isError) { root.append(el('p', 'empty', text)); return; }
            let d; try { d = JSON.parse(text); } catch (e) { return; }
            const rent = d.category === 'For Rent';
            const month = rent ? ' a month' : '';
            root.append(el('h1', '', heading(d)));
            const when = d.as_of ? new Date(d.as_of).toLocaleString('en-PH', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Manila' }) : null;
            root.append(el('div', 'sub', [d.listings + ' live listing' + (d.listings === 1 ? '' : 's') + ' counted', 'asking prices', when ? 'as of ' + when : null].filter(Boolean).join(' · ')));

            // Too few listings for a typical price: said first, in words.
            const thin = (d.notes || []).filter((n) => n.startsWith('Only '));
            for (const n of thin) root.append(el('div', 'warn', '⚠ ' + n));

            if (d.price) {
                const tiles = el('div', 'tiles');
                tiles.append(tile('Median asking price' + month, rent ? peso(d.price.median) : short(d.price.median), rent ? null : peso(d.price.median)));
                if (d.per_sqm) tiles.append(tile('Median per sqm' + month, peso(d.per_sqm.median), 'of ' + d.per_sqm.listings + ' with an area'));
                root.append(tiles);

                const table = el('table');
                const head = el('thead'); const hr = el('tr');
                hr.append(el('th', '', ''), el('th', '', 'Price' + month), el('th', '', 'Per sqm'));
                head.append(hr); table.append(head);
                const body = el('tbody');
                const line = (label, a, b) => { const tr = el('tr'); tr.append(el('td', '', label), el('td', '', a), el('td', '', b)); body.append(tr); };
                const p = d.price, q = d.per_sqm || {};
                line('Average', peso(p.average), peso(q.average));
                line('Middle half', peso(p.middle_half?.from) + ' – ' + peso(p.middle_half?.to), q.middle_half ? peso(q.middle_half.from) + ' – ' + peso(q.middle_half.to) : '—');
                line('Lowest', peso(p.lowest), peso(q.lowest));
                line('Highest', peso(p.highest), peso(q.highest));
                table.append(body);
                // With one listing every row is the same number.
                if (d.listings > 1) root.append(table);
            } else {
                root.append(el('p', 'empty', 'No live listing of that kind has a price that counts there.'));
            }

            if (d.wider) {
                const w = el('div', 'wider');
                w.append(el('div', '', 'In ' + d.wider.place + ': ' + d.wider.listings + ' listing' + (d.wider.listings === 1 ? '' : 's')
                    + (d.wider.price ? ' · median ' + (rent ? peso(d.wider.price.median) : short(d.wider.price.median)) + month : '')
                    + (d.wider.per_sqm ? ' · ' + peso(d.wider.per_sqm.median) + ' per sqm' : '')));
                root.append(w);
            }

            // The notes a reader needs; how the figures are counted is for Claude, and is in the answer.
            const notes = el('div', 'notes');
            for (const n of d.notes || []) if (!thin.includes(n) && !/^(Counted:|per_sqm|Read from|The same for)/.test(n)) notes.append(el('div', 'meta', n));
            notes.append(el('div', 'meta', 'Counted: public listings of an active agent, not sold, rented or flagged, with a believable price.'));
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

    <div id="root"><p class="empty">Loading the prices…</p></div>
</x-mcp::app>
