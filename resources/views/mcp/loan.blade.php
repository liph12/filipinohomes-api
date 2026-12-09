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
                --pick: light-dark(#e8efff, #23324f);
            }
            * { box-sizing: border-box; }
            body { margin: 0; padding: 12px; font: 14px/1.45 var(--font-sans, system-ui, -apple-system, "Segoe UI", sans-serif); color: var(--ink); background: var(--bg); }
            h1 { font-size: 15px; margin: 0; }
            h2 { font-size: 13px; margin: 14px 0 0; }
            .sub, .meta { color: var(--muted); font-size: 12.5px; }
            .tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 8px; margin-top: 10px; }
            .tile { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 10px 12px; }
            .tile .label { color: var(--muted); font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; }
            .tile .big { font-size: 21px; font-weight: 800; font-variant-numeric: tabular-nums; line-height: 1.2; margin-top: 2px; }
            .tile.main .big { font-size: 26px; }
            .tile .meta { margin-top: 2px; }
            .scroll { overflow-x: auto; }
            table { width: 100%; border-collapse: collapse; margin-top: 6px; font-variant-numeric: tabular-nums; font-size: 13px; }
            th, td { text-align: right; padding: 6px 8px; border-bottom: 1px solid var(--line); white-space: nowrap; }
            th:first-child, td:first-child { text-align: left; color: var(--muted); font-weight: 600; }
            thead th { color: var(--muted); font-size: 12px; font-weight: 700; }
            tr.pick td { background: var(--pick); font-weight: 700; }
            td.note { text-align: left; color: var(--muted); font-size: 12px; white-space: normal; }
            tfoot td { font-weight: 800; border-bottom: 0; }
            .listing { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-top: 8px; background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 8px 10px; font-size: 13px; }
            button.open { font: inherit; font-weight: 700; font-size: 12.5px; border: 0; border-radius: 8px; padding: 7px 14px; cursor: pointer; background: var(--accent); color: #fff; white-space: nowrap; }
            details { margin-top: 12px; }
            summary { cursor: pointer; font-weight: 700; font-size: 13px; }
            .notes { margin-top: 10px; display: flex; flex-direction: column; gap: 4px; }
            .empty { color: var(--muted); }
        </style>
        <script type="module">
        // Draws loan_calculator's answer (the JSON in its text). Values go in as text, never as HTML; the one thing it
        // opens is the listing's page, when the answer is about one.
        let app = null;
        const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined && text !== null) n.textContent = String(text); return n; };
        const peso = (n) => n === null || n === undefined ? '—' : '₱' + Math.round(Number(n)).toLocaleString('en-PH');
        const short = (n) => { n = Number(n); const s = (v, u) => '₱' + (Math.round(v * 100) / 100).toLocaleString('en-PH') + u; return n >= 1e9 ? s(n / 1e9, 'B') : n >= 1e6 ? s(n / 1e6, 'M') : peso(n); };
        const pct = (n) => Number(n).toLocaleString('en-PH', { maximumFractionDigits: 2 }) + '%';

        function open(url) {
            if (!url) return;
            const fallback = () => window.open(url, '_blank', 'noopener');
            try { const asked = app?.openLink?.({ url }); if (asked?.catch) asked.catch(fallback); else if (!asked) fallback(); } catch (e) { fallback(); }
        }

        function tile(label, value, meta, main) {
            const t = el('div', main ? 'tile main' : 'tile');
            t.append(el('div', 'label', label), el('div', 'big', value));
            if (meta) t.append(el('div', 'meta', meta));
            return t;
        }

        // Terms down, rates across; the row of the term asked is marked.
        function grid(rows, years, show) {
            if (!rows?.length) return null;
            const labels = Object.keys(rows[0]).filter((k) => k !== 'years');
            const table = el('table');
            const head = el('thead'); const hr = el('tr');
            hr.append(el('th', '', 'Term'));
            for (const l of labels) hr.append(el('th', '', l));
            head.append(hr); table.append(head);
            const body = el('tbody');
            for (const r of rows) {
                const tr = el('tr', r.years === years ? 'pick' : '');
                tr.append(el('td', '', r.years + ' years'));
                for (const l of labels) tr.append(el('td', '', show(r[l])));
                body.append(tr);
            }
            table.append(body);
            const wrap = el('div', 'scroll'); wrap.append(table);
            return wrap;
        }

        function fees(d) {
            const box = el('details');
            box.append(el('summary', '', 'Fees and taxes: ' + peso(d.fees_total)));
            const table = el('table'); const body = el('tbody');
            for (const f of d.fees || []) {
                const tr = el('tr');
                tr.append(el('td', '', f.label + (f.pct !== null && f.pct !== undefined ? ' (' + pct(f.pct) + ')' : '')), el('td', '', peso(f.amount)));
                body.append(tr);
                if (f.note) { const n = el('tr'); const td = el('td', 'note', f.note); td.colSpan = 2; n.append(td); body.append(n); }
            }
            const foot = el('tfoot'); const ft = el('tr');
            ft.append(el('td', '', 'Total'), el('td', '', peso(d.fees_total)));
            foot.append(ft); table.append(body, foot); box.append(table);
            return box;
        }

        function payment(root, d) {
            root.append(el('h1', '', 'Monthly payment for ' + short(d.price)));
            root.append(el('div', 'sub', [pct(d.down_payment.pct) + ' down (' + peso(d.down_payment.amount) + ')', peso(d.loan) + ' loan', d.term_years + ' years at ' + pct(d.rate_pct) + ' a year'].join(' · ')));
            if (d.listing) {
                const l = el('div', 'listing');
                l.append(el('div', '', '#' + d.listing.id + ' · ' + (d.listing.name?.text || 'Listing') + ' · ' + peso(d.price)));
                if (d.listing.link) { const b = el('button', 'open', 'Open'); b.type = 'button'; b.title = 'Open the listing on filipinohomes.com'; b.addEventListener('click', () => open(d.listing.link)); l.append(b); }
                root.append(l);
            }
            const tiles = el('div', 'tiles');
            tiles.append(tile('A month', peso(d.monthly_payment), 'for ' + d.term_years + ' years', true));
            tiles.append(tile('Cash up front', peso(d.cash_upfront), 'down payment + fees and taxes'));
            if (d.income_needed) tiles.append(tile('Income needed', peso(d.income_needed), 'a month, for most banks'));
            tiles.append(tile('Total interest', peso(d.total_interest), 'over the ' + d.term_years + ' years'));
            root.append(tiles);
            root.append(el('h2', '', 'A month, by term and rate'));
            const g = grid(d.monthly_by_term_and_rate, d.term_years, peso); if (g) root.append(g);
            root.append(fees(d));
        }

        function reach(root, d) {
            root.append(el('h1', '', 'What ' + peso(d.monthly_payment) + ' a month can buy'));
            root.append(el('div', 'sub', [d.from_income ? d.from_income.share_pct + '% of a ' + peso(d.from_income.income) + ' monthly income' : null, pct(d.down_payment.pct) + ' down', d.term_years + ' years at ' + pct(d.rate_pct) + ' a year'].filter(Boolean).join(' · ')));
            const tiles = el('div', 'tiles');
            tiles.append(tile('Price up to', short(d.max_price), peso(d.max_price), true));
            tiles.append(tile('Loan', peso(d.loan), null));
            tiles.append(tile('Down payment', peso(d.down_payment.amount), 'cash, plus fees and taxes'));
            root.append(tiles);
            root.append(el('h2', '', 'Price it reaches, by term and rate'));
            const g = grid(d.max_price_by_term_and_rate, d.term_years, short); if (g) root.append(g);
        }

        function draw(result) {
            const root = document.getElementById('root');
            const text = result?.content?.find?.((c) => c.type === 'text')?.text;
            if (!text) return;
            root.replaceChildren();
            if (result.isError) { root.append(el('p', 'empty', text)); return; }
            let d; try { d = JSON.parse(text); } catch (e) { return; }
            if (d.works_out === 'price_it_reaches') reach(root, d); else payment(root, d);
            // What a reader needs; the notes about the answer's own fields are for Claude.
            const notes = el('div', 'notes');
            for (const n of d.notes || []) if (!/^(cash_upfront|income_needed|To see our listings)/.test(n)) notes.append(el('div', 'meta', n));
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

    <div id="root"><p class="empty">Working it out…</p></div>
</x-mcp::app>
