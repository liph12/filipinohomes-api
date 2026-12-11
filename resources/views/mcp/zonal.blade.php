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
            h1 { font-size: 16px; margin: 0; }
            h2 { font-size: 12px; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); margin: 16px 0 8px; }
            .sub, .meta { color: var(--muted); font-size: 12.5px; }
            .top { display: flex; gap: 10px; align-items: flex-start; justify-content: space-between; flex-wrap: wrap; }
            .notice { background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 8px 10px; font-size: 12.5px; margin-top: 10px; }
            .kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap: 8px; margin-top: 12px; }
            .kpi { background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 8px 10px; }
            .kpi b { display: block; font-size: 17px; font-variant-numeric: tabular-nums; }
            .card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 12px; margin-top: 12px; }
            .fields { display: flex; gap: 10px; flex-wrap: wrap; margin: 8px 0; }
            .fields label { flex: 1 1 150px; font-size: 12px; font-weight: 700; color: var(--muted); }
            .fields input { display: block; width: 100%; margin-top: 4px; font: inherit; font-weight: 700; color: var(--ink); background: var(--bg); border: 1px solid var(--line); border-radius: 8px; padding: 7px 9px; }
            .chips { display: flex; gap: 6px; flex-wrap: wrap; margin: 8px 0; }
            .chip { font: inherit; font-size: 12px; font-weight: 700; border: 1px solid var(--line); border-radius: 999px; padding: 4px 10px; background: var(--bg); color: var(--ink); cursor: pointer; }
            .chip.on { background: var(--accent); border-color: var(--accent); color: #fff; }
            .pick { display: flex; flex-direction: column; gap: 6px; margin: 6px 0; }
            .row { display: flex; align-items: baseline; gap: 10px; padding: 7px 4px; border-bottom: 1px solid var(--line); }
            .row .l { flex: 1; min-width: 0; }
            .row .v { font-weight: 800; font-variant-numeric: tabular-nums; white-space: nowrap; }
            .row.tap { cursor: pointer; border-radius: 8px; }
            .row.tap:hover, .row.tap:focus-visible, .row.on { background: color-mix(in srgb, var(--accent) 10%, transparent); outline: none; }
            .row .t { font-weight: 700; font-size: 13px; }
            .row .s { color: var(--muted); font-size: 12px; }
            .tax .v.big { color: var(--accent); font-size: 15px; }
            .side { font-size: 11.5px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); margin: 10px 0 2px; }
            .bar { height: 6px; background: var(--line); border-radius: 3px; overflow: hidden; margin-top: 4px; }
            .bar i { display: block; height: 100%; background: var(--accent); }
            input.search { font: inherit; width: 100%; max-width: 320px; border: 1px solid var(--line); border-radius: 8px; padding: 6px 9px; background: var(--bg); color: var(--ink); }
            button.go { font: inherit; font-weight: 700; font-size: 12.5px; border: 0; border-radius: 8px; padding: 7px 12px; cursor: pointer; background: var(--accent); color: #fff; white-space: nowrap; }
            button.ghost { font: inherit; font-weight: 700; font-size: 12.5px; border: 1px solid var(--line); border-radius: 8px; padding: 6px 12px; cursor: pointer; background: none; color: var(--accent); }
            .ratio { font-weight: 800; font-size: 12px; border-radius: 999px; padding: 2px 8px; background: color-mix(in srgb, var(--accent) 14%, transparent); }
            .deals { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px; }
            .deal { position: relative; display: flex; flex-direction: column; gap: 5px; background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 10px; overflow: hidden; }
            .deal .photo { width: calc(100% + 20px); margin: -10px -10px 4px; aspect-ratio: 4 / 3; object-fit: cover; display: block; background: var(--line); }
            .deal .badge { position: absolute; top: 8px; left: 8px; background: var(--accent); color: #fff; font-weight: 800; font-size: 12px; border-radius: 999px; padding: 3px 9px; box-shadow: 0 1px 4px rgb(0 0 0 / .3); }
            .deal .badge.flat { position: static; align-self: flex-start; box-shadow: none; }
            .deal .t { font-weight: 800; font-size: 13.5px; line-height: 1.3; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
            .deal .price { font-size: 17px; font-weight: 800; font-variant-numeric: tabular-nums; }
            .vs { display: grid; grid-template-columns: auto 1fr auto; gap: 4px 8px; align-items: center; font-size: 12px; font-variant-numeric: tabular-nums; }
            .vs .bar { margin-top: 0; }
            .vs .bar i.zonal { background: var(--muted); }
            .deal button.go { margin-top: auto; align-self: flex-start; }
            .foot { color: var(--muted); font-size: 11.5px; margin-top: 12px; }
            .empty { color: var(--muted); }
        </style>
        <script type="module">
        // Draws zonal_value's answer (the JSON in its text) the way the website's zonal panel does. Values go in as text,
        // never as HTML. The one thing it asks the server for is zonal_value itself, for a barangay or a city tapped here.
        const FIRST_ROWS = 15;
        let app = null;
        const stack = []; // answers drawn before a drill-down, for Back

        const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined && text !== null) n.textContent = String(text); return n; };
        const peso = (n) => n === null || n === undefined || Number.isNaN(Number(n)) ? '—' : '₱' + Math.round(Number(n)).toLocaleString('en-PH');
        const range = (a, b) => Math.round(a) === Math.round(b) ? peso(a) : peso(a) + ' – ' + peso(b);
        const pct = (v) => Number(Number(v).toFixed(2)) + '%';
        const title = (s) => String(s || '').toLowerCase().replace(/(^|[\s(/-])([a-zñ])/g, (m, a, b) => a + b.toUpperCase());
        const num = (s) => { const n = Number(String(s).replace(/[,₱\s]/g, '')); return Number.isFinite(n) && n > 0 ? n : null; };
        const root = () => document.getElementById('root');

        function open(url) {
            if (!url) return;
            const fallback = () => window.open(url, '_blank', 'noopener');
            try { const asked = app?.openLink?.({ url }); if (asked?.catch) asked.catch(fallback); else if (!asked) fallback(); } catch (e) { fallback(); }
        }

        function button(cls, text, onClick) { const b = el('button', cls, text); b.type = 'button'; b.addEventListener('click', onClick); return b; }

        // ── The taxes, as PropertyTaxes works them out (the rates come with the answer) ──
        function rates(r = {}) {
            return { cgt: r.cgt ?? 6, dst: r.dst ?? 1.5, transfer: r.transfer ?? 0.75, registration: r.registration ?? 0.25, notarial: r.notarial ?? 1, estate: r.estate ?? 6, standard: r.estate_standard ?? 5000000, homeCap: r.family_home_cap ?? 10000000, donor: r.donor ?? 6, exempt: r.donor_exempt ?? 250000 };
        }
        function taxRows(box, purpose, zonal, price, r, conjugal, home) {
            const value = Math.max(price || 0, zonal || 0);
            const line = (label, note, amount, big = false) => { const row = el('div', 'row tax'); const l = el('div', 'l'); l.append(el('div', 't', label)); if (note) l.append(el('div', 's', note)); row.append(l, el('div', 'v' + (big ? ' big' : ''), amount)); box.append(row); };
            const on = price !== null && price >= (zonal || 0) ? (zonal ? 'the price, higher than the zonal value' : 'the price') : 'the zonal value';
            if (purpose === 'sale') {
                const notary = (price ?? value) * r.notarial / 100;
                box.append(el('div', 'side', 'The seller pays'));
                line('Capital gains tax ' + pct(r.cgt), 'on ' + peso(value) + ', ' + on, peso(value * r.cgt / 100));
                const buyer = value * (r.dst + r.transfer + r.registration) / 100 + notary;
                box.append(el('div', 'side', 'The buyer pays · about ' + peso(buyer)));
                line('Documentary stamp tax ' + pct(r.dst), '', peso(value * r.dst / 100));
                line('Transfer tax up to ' + pct(r.transfer), 'to the city or province', peso(value * r.transfer / 100));
                line('Registration fee about ' + pct(r.registration), 'Registry of Deeds, by schedule', peso(value * r.registration / 100));
                line('Notarial fee about ' + pct(r.notarial), 'commonly 1–2% of the price, negotiable', peso(notary));
                return;
            }
            if (purpose === 'estate') {
                const share = conjugal ? value / 2 : value;
                const homeOff = home ? Math.min(share, r.homeCap) : 0;
                const spouse = conjugal ? value / 2 : 0;
                const net = Math.max(0, value - r.standard - homeOff - spouse);
                line('Value of the land', on, peso(value));
                line('Standard deduction', '', '− ' + peso(r.standard));
                if (homeOff) line('Family home', 'up to ₱10,000,000', '− ' + peso(homeOff));
                if (spouse) line('The surviving spouse\'s half', '', '− ' + peso(spouse));
                line('Net estate', '', peso(net));
                line('Estate tax ' + pct(r.estate), net > 0 ? 'for a death from 2018 on' : 'none due — the return is still filed for the eCAR', peso(net * r.estate / 100), true);
            } else {
                const donors = conjugal ? 2 : 1;
                const taxable = donors * Math.max(0, value / donors - r.exempt);
                line('Value of the land', on, peso(value));
                line('Exemption', donors > 1 ? '₱250,000 for each spouse' : '₱250,000 of a year\'s gifts', '− ' + peso(Math.min(value, r.exempt * donors)));
                line('Taxable', '', peso(taxable));
                line('Donor\'s tax ' + pct(r.donor), taxable > 0 ? 'paid by the donor within 30 days' : 'none due — the return is still filed for the eCAR', peso(taxable * r.donor / 100), true);
            }
            box.append(el('div', 'side', 'Putting the title in the new name'));
            line('Transfer tax up to ' + pct(r.transfer), '', peso(value * r.transfer / 100));
            line('Registration fee', 'about ' + pct(r.registration) + ', by schedule', peso(value * r.registration / 100));
        }

        // ── The calculator: a rate (one record, one picked, or the typical), a size, a price, and the taxes ──
        const calc = { rate: null, rateNote: '', area: null, price: null, purpose: 'sale', conjugal: false, home: false, rates: rates(), kind: 'lot', results: null, noPlace: false };

        function setRate(rate, note) {
            calc.rate = rate; calc.rateNote = note;
            drawResults();
        }

        function drawResults() {
            const box = calc.results;
            if (!box) return;
            box.replaceChildren();
            const total = calc.rate !== null && calc.area !== null ? calc.rate * calc.area : null;
            // With no place there is no rate or zonal value: only the value given, which the field above changes.
            if (!calc.noPlace) {
                const kpis = el('div', 'kpis');
                const kpi = (label, value, note) => { const k = el('div', 'kpi'); k.append(el('div', 'meta', label), el('b', '', value)); if (note) k.append(el('div', 'meta', note)); kpis.append(k); };
                kpi('BIR rate', calc.rate !== null ? peso(calc.rate) : 'pick one', calc.rateNote || 'per sqm');
                kpi('Zonal value', total !== null ? peso(total) : '—', total !== null ? calc.area.toLocaleString() + ' sqm × ' + peso(calc.rate) : 'enter the ' + (calc.kind === 'floor' ? 'floor' : 'lot') + ' area');
                if (calc.price !== null) kpi('Price', peso(calc.price), total ? (calc.price >= total ? (calc.price / total).toFixed(1) + '× the zonal value' : 'below the zonal value') : '');
                box.append(kpis);
            }
            if (total === null && calc.price === null) return;
            const chips = el('div', 'chips');
            chips.append(el('span', 'meta', 'Taxes if it is'));
            for (const [p, label] of [['sale', 'Sold'], ['estate', 'Inherited'], ['donation', 'Donated']]) {
                const c = button('chip' + (calc.purpose === p ? ' on' : ''), label, () => { calc.purpose = p; drawResults(); });
                chips.append(c);
            }
            box.append(chips);
            if (calc.purpose !== 'sale') {
                const flags = el('div', 'chips');
                flags.append(button('chip' + (calc.conjugal ? ' on' : ''), calc.purpose === 'estate' ? 'Owned with a living spouse' : 'Owned with a spouse', () => { calc.conjugal = !calc.conjugal; drawResults(); }));
                if (calc.purpose === 'estate') flags.append(button('chip' + (calc.home ? ' on' : ''), 'The family home', () => { calc.home = !calc.home; drawResults(); }));
                box.append(flags);
            }
            taxRows(box, calc.purpose, total, calc.price, calc.rates, calc.conjugal, calc.home);
            app?.autoResize?.();
        }

        function calculator(e, place) {
            const card = el('div', 'card');
            card.append(el('div', 't', e.class ? e.class + ' · ₱ per sqm' : 'Work out the zonal value'));
            // In the person's words (the answer's "means" is written for Claude).
            const basis = { record: 'One BIR rate applies: this is its zonal value.', pick: 'Several BIR rates fit: pick the stretch or building.', median: 'No single record matched, so this is the typical rate here. Tap your street below for its exact rate.' }[e.basis];
            if (basis) card.append(el('div', 'meta', basis));
            Object.assign(calc, { rates: rates(e.tax_rates || {}), purpose: e.purpose || 'sale', conjugal: !!e.conjugal, home: !!e.family_home, kind: e.area_kind || 'lot', area: e.area_sqm ?? null, price: e.price ?? null, noPlace: false });
            calc.rate = e.basis === 'record' ? e.rate_per_sqm : (e.basis === 'median' ? e.rates_per_sqm?.median ?? null : null);
            calc.rateNote = e.basis === 'median' ? 'typical in ' + place + ' · tap a street below for its own' : 'per sqm';
            if (e.basis === 'pick' && (e.records || []).length) {
                card.append(el('div', 'meta', (e.records.length) + ' records fit — pick the stretch or building:'));
                const pick = el('div', 'pick');
                for (const r of e.records) {
                    const row = el('div', 'row tap');
                    row.tabIndex = 0;
                    const l = el('div', 'l'); l.append(el('div', 't', title(r.street)), el('div', 's', [r.vicinity ? title(r.vicinity) : null, r.class + ' (' + r.code + ')', r.barangay].filter(Boolean).join(' · ')));
                    row.append(l, el('div', 'v', peso(r.per_sqm)));
                    row.addEventListener('click', () => { pick.querySelectorAll('.row').forEach((x) => x.classList.remove('on')); row.classList.add('on'); setRate(r.per_sqm, title(r.street)); });
                    pick.append(row);
                }
                card.append(pick);
            }
            const fields = el('div', 'fields');
            const field = (label, value, onInput) => { const l = el('label', '', label); const i = document.createElement('input'); i.inputMode = 'decimal'; i.value = value ? Number(value).toLocaleString() : ''; i.placeholder = '0'; i.addEventListener('input', () => { onInput(num(i.value)); drawResults(); }); l.append(i); fields.append(l); };
            field((calc.kind === 'floor' ? 'Floor' : 'Lot') + ' area (sqm)', calc.area, (v) => { calc.area = v; });
            field(e.price ? 'Price' : 'Selling price (optional)', calc.price, (v) => { calc.price = v; });
            card.append(fields);
            calc.results = el('div', '');
            card.append(calc.results);
            for (const note of [e.land_only, e.tax_note]) if (note) card.append(el('div', 'meta', note));
            drawResults();
            return card;
        }

        // ── The tables ──
        function classesBlock(classes) {
            if (!classes?.length) return null;
            const box = el('div', '');
            box.append(el('h2', '', 'By land class · typical ₱ per sqm'));
            const top = Math.max(1, ...classes.map((c) => c.median));
            for (const c of classes) {
                const row = el('div', 'row');
                const l = el('div', 'l'); l.append(el('div', 't', c.class), el('div', 's', range(c.min, c.max) + ' · ' + c.records + ' record' + (c.records === 1 ? '' : 's')));
                const bar = el('div', 'bar'); const fill = el('i'); fill.style.width = Math.round(c.median / top * 100) + '%'; bar.append(fill); l.append(bar);
                row.append(l, el('div', 'v', peso(c.median)));
                box.append(row);
            }
            return box;
        }

        function recordsBlock(rows, total, withCalc) {
            if (!rows?.length) return null;
            const box = el('div', '');
            box.append(el('h2', '', 'Street records · ' + (total ?? rows.length) + (withCalc ? ' · tap one to price it' : '')));
            const search = el('input', 'search'); search.placeholder = 'Search a street, building or subdivision';
            const classes = [...new Set(rows.map((r) => r.class))];
            const chips = el('div', 'chips');
            let only = null, all = false;
            const list = el('div', '');
            const more = button('ghost', '', () => { all = !all; draw(); });
            function draw() {
                const q = search.value.trim().toLowerCase();
                const hits = rows.filter((r) => (!only || r.class === only) && (!q || [r.street, r.vicinity, r.barangay].join(' ').toLowerCase().includes(q)));
                list.replaceChildren();
                for (const r of (all || q ? hits : hits.slice(0, FIRST_ROWS))) {
                    const row = el('div', 'row' + (withCalc ? ' tap' : ''));
                    const l = el('div', 'l'); l.append(el('div', 't', title(r.street) + (r.landmark_only ? '  (names it as a landmark)' : '')), el('div', 's', [r.vicinity ? title(r.vicinity) : null, r.class + ' (' + r.code + ')', r.barangay].filter(Boolean).join(' · ')));
                    row.append(l, el('div', 'v', peso(r.per_sqm)));
                    if (withCalc) { row.tabIndex = 0; row.addEventListener('click', () => { list.querySelectorAll('.row').forEach((x) => x.classList.remove('on')); row.classList.add('on'); setRate(r.per_sqm, title(r.street)); calc.results?.scrollIntoView?.({ block: 'nearest', behavior: 'smooth' }); }); }
                    list.append(row);
                }
                if (!hits.length) list.append(el('p', 'empty', 'No record matches.'));
                more.hidden = !!q || hits.length <= FIRST_ROWS;
                more.textContent = all ? 'Show fewer' : 'Show all ' + hits.length;
                app?.autoResize?.();
            }
            if (classes.length > 1) {
                for (const c of [null, ...classes]) chips.append(button('chip' + (c === only ? ' on' : ''), c || 'All classes', (ev) => { only = c; chips.querySelectorAll('.chip').forEach((x) => x.classList.remove('on')); ev.currentTarget.classList.add('on'); draw(); }));
            }
            search.addEventListener('input', draw);
            box.append(search, chips, list, more);
            draw();
            return box;
        }

        function drill(args) {
            if (!app?.callServerTool) return;
            const current = window.__answer;
            root().replaceChildren(el('p', 'empty', 'Loading…'));
            app.callServerTool('zonal_value', args).then((result) => { stack.push(current); show(result); }).catch(() => show(current));
        }

        function barangaysBlock(d) {
            if (!d.barangays?.length) return null;
            const box = el('div', '');
            box.append(el('h2', '', 'Barangays by typical value · ' + (d.barangays_total ?? d.barangays.length) + ' · tap one for its streets'));
            const search = el('input', 'search'); search.placeholder = 'Find a barangay';
            const list = el('div', '');
            let all = false;
            const more = button('ghost', '', () => { all = !all; draw(); });
            function draw() {
                const q = search.value.trim().toLowerCase();
                const hits = d.barangays.filter((b) => !q || b.barangay.toLowerCase().includes(q));
                list.replaceChildren();
                for (const b of (all || q ? hits : hits.slice(0, FIRST_ROWS))) {
                    const row = el('div', 'row tap'); row.tabIndex = 0;
                    const l = el('div', 'l'); l.append(el('div', 't', b.barangay), el('div', 's', range(b.min, b.max) + ' · ' + b.records + ' records'));
                    row.append(l, el('div', 'v', peso(b.median)));
                    row.addEventListener('click', () => drill({ barangay: b.barangay, city: d.city, province: d.province }));
                    list.append(row);
                }
                more.hidden = !!q || hits.length <= FIRST_ROWS;
                more.textContent = all ? 'Show fewer' : 'Show all ' + hits.length;
                app?.autoResize?.();
            }
            search.addEventListener('input', draw);
            box.append(search, list, more);
            draw();
            return box;
        }

        function marketBlock(items) {
            if (!items?.length) return null;
            const box = el('div', '');
            box.append(el('h2', '', 'Asking vs zonal · our listings for sale'));
            const kinds = items[0].kinds ? items.flatMap((b) => b.kinds.map((k) => ({ ...k, where: b.barangay }))) : items;
            for (const k of kinds) {
                const row = el('div', 'row');
                const l = el('div', 'l'); l.append(el('div', 't', (k.where ? k.where + ' · ' : '') + k.kind), el('div', 's', k.listings + ' for sale · per sqm of ' + k.per_sqm_of + ' · zonal ' + peso(k.zonal_median_per_sqm)));
                row.append(l, el('div', 'v', peso(k.median_asking_per_sqm)), el('span', 'ratio', k.asking_is_times_zonal.toFixed(1) + '×'));
                box.append(row);
            }
            return box;
        }

        function budgetBlock(b, d) {
            const box = el('div', '');
            const kpis = el('div', 'kpis');
            const kpi = (label, value, note) => { const k = el('div', 'kpi'); k.append(el('div', 'meta', label), el('b', '', value)); if (note) k.append(el('div', 'meta', note)); kpis.append(k); };
            if (b.budget) kpi('Budget', peso(b.budget), b.area_sqm ? 'for ' + b.area_sqm + ' sqm' : '');
            kpi('Up to', peso(b.max_per_sqm), 'per sqm · ' + String(b.class).toLowerCase());
            kpi('Records within', (b.complete ? '' : '≥ ') + b.records_within.toLocaleString(), 'of ' + b.records_of_the_class.toLocaleString());
            kpi('Barangays', String(b.barangays_within ?? b.barangays.length));
            box.append(kpis);
            if (!b.records_within && b.lowest) box.append(el('div', 'notice', 'Nothing is that low here. The lowest is ' + peso(b.lowest.per_sqm) + ' per sqm, at ' + title(b.lowest.street) + (b.lowest.barangay ? ', ' + b.lowest.barangay : '') + '.'));
            box.append(el('h2', '', 'Where it fits · tap a barangay'));
            b.barangays.forEach((g, i) => {
                const row = el('div', 'row tap'); row.tabIndex = 0;
                if (i >= FIRST_ROWS) row.hidden = true;
                const l = el('div', 'l'); l.append(el('div', 't', g.barangay), el('div', 's', g.records_within + ' records within · ' + range(g.min, g.max)));
                const list = el('div', ''); list.hidden = true;
                for (const r of g.highest_records || []) {
                    const rr = el('div', 'row'); const ll = el('div', 'l'); ll.append(el('div', 't', title(r.street)), el('div', 's', r.vicinity ? title(r.vicinity) : ''));
                    rr.append(ll, el('div', 'v', peso(r.per_sqm) + (b.area_sqm ? ' · ' + peso(r.per_sqm * b.area_sqm) : '')));
                    list.append(rr);
                }
                l.append(list);
                row.append(l, el('div', 'v', range(g.min, g.max)));
                row.addEventListener('click', () => { list.hidden = !list.hidden; app?.autoResize?.(); });
                box.append(row);
            });
            if (b.barangays.length > FIRST_ROWS) {
                const more = button('ghost', 'Show all ' + b.barangays.length, () => { box.querySelectorAll('.row.tap[hidden]').forEach((r) => { r.hidden = false; }); more.remove(); app?.autoResize?.(); });
                box.append(more);
            }
            return box;
        }

        // Our listings closest to their zonal value, as cards: the photo, how many times the zonal value it asks, and the
        // asking and zonal rates side by side.
        function bargainsBlock(b) {
            const box = el('div', '');
            box.append(el('h2', '', 'Closest to the zonal value · asking per sqm vs zonal'));
            const grid = el('div', 'deals');
            for (const it of b.listings || []) {
                const card = el('div', 'deal');
                const name = typeof it.name === 'object' ? it.name?.text : it.name;
                const badge = el('span', it.photo ? 'badge' : 'badge flat', Number(it.asking_is_times_zonal).toFixed(1) + '× zonal');
                if (it.photo) {
                    const img = el('img', 'photo');
                    img.alt = name || 'Listing photo';
                    img.loading = 'lazy';
                    img.src = it.photo;
                    img.onerror = () => { img.remove(); badge.classList.add('flat'); };
                    card.append(img);
                }
                card.append(badge, el('div', 't', name || 'Listing'));
                const area = it.area_sqm ? Math.round(it.area_sqm).toLocaleString('en-PH') + ' sqm ' + (it.area_kind === 'floor' ? 'floor area' : 'lot') : null;
                card.append(el('div', 's meta', [it.kind, it.barangay, area].filter(Boolean).join(' · ')));
                card.append(el('div', 'price', peso(it.price)));
                const vs = el('div', 'vs');
                const top = Math.max(Number(it.asking_per_sqm) || 0, Number(it.zonal_per_sqm) || 0) || 1;
                for (const [label, v, cls] of [['Asking', it.asking_per_sqm, ''], ['Zonal', it.zonal_per_sqm, 'zonal']]) {
                    const bar = el('div', 'bar'); const fill = el('i', cls); fill.style.width = Math.round(Math.min(1, (Number(v) || 0) / top) * 100) + '%'; bar.append(fill);
                    vs.append(el('span', 'meta', label), bar, el('b', '', peso(v) + '/sqm'));
                }
                card.append(vs);
                card.append(el('div', 'meta', it.zonal_of === 'its building or street' ? 'Zonal: its own building\'s or street\'s record' : 'Zonal: typical for its class in ' + (it.barangay || 'the barangay')));
                if (it.link) card.append(button('go', 'Open', () => open(it.link)));
                grid.append(card);
            }
            box.append(grid);
            box.append(el('div', 'foot', 'Checked ' + b.listings_checked + ' listings in ' + b.barangays_checked + ' barangays. ' + (b.prices_to_check ? b.prices_to_check + ' were left out as prices to check (under half the zonal value, rent-to-own or assume-balance).' : '')));
            return box;
        }

        // ── One answer ──
        function show(result) {
            window.__answer = result;
            const box = root();
            box.replaceChildren();
            const text = result?.content?.find?.((c) => c.type === 'text')?.text;
            if (!text) return;
            if (result.isError) { box.append(el('p', 'empty', text)); backButton(box); return; }
            let d; try { d = JSON.parse(text); } catch (e) { return; }

            const top = el('div', 'top');
            const head = el('div', '');
            const name = d.scope === 'listing' ? (d.listing?.name || d.place) : d.scope === 'taxes' ? 'The taxes on ' + peso(d.price) : d.place;
            head.append(el('h1', '', name || 'BIR zonal value'), el('div', 'sub', [d.scope === 'listing' ? d.place : null, d.scope === 'city' ? 'every barangay' : d.scope === 'street' ? 'a street search' : null, d.province && d.province !== d.city ? d.province : null, d.scope === 'taxes' ? 'taxes and fees' : '₱ per sqm'].filter(Boolean).join(' · ')));
            top.append(head);
            if (d.page && d.page !== 'https://zonalvalue.ph') top.append(button('ghost', 'zonalvalue.ph', () => open(d.page)));
            box.append(top);
            backButton(box);

            if (d.located) box.append(el('div', 'notice', 'From the pin: ' + [d.located.found?.street, d.located.found?.barangay, d.located.found?.city].filter(Boolean).join(', ') + '. ' + d.located.how));
            for (const n of d.notes || []) box.append(el('div', 'meta', n));

            if (d.scope === 'province') {
                box.append(el('h2', '', 'Its cities and municipalities · tap one'));
                const chips = el('div', 'chips');
                for (const c of d.cities || []) chips.append(button('chip', c, () => drill({ city: c, province: d.place })));
                box.append(chips);
                return finish(box, d);
            }
            if (d.scope === 'taxes') {
                Object.assign(calc, { rate: null, area: null, noPlace: true, price: d.price, purpose: { 'inheritance (estate tax)': 'estate', 'donation (donor\'s tax)': 'donation' }[d.taxes?.kind] || 'sale', conjugal: !!d.taxes?.conjugal, home: !!d.taxes?.family_home, rates: rates() });
                const card = el('div', 'card');
                const fields = el('div', 'fields');
                const label = el('label', '', calc.purpose === 'sale' ? 'Selling price' : 'Value of the land');
                const input = document.createElement('input'); input.inputMode = 'decimal'; input.value = Number(d.price).toLocaleString();
                input.addEventListener('input', () => { calc.price = num(input.value); drawResults(); });
                label.append(input); fields.append(label); card.append(fields);
                calc.results = el('div', ''); card.append(calc.results); box.append(card);
                drawResults();
                return finish(box, d);
            }

            if (d.per_sqm) {
                const kpis = el('div', 'kpis');
                for (const [label, v] of [['Lowest', d.per_sqm.min], ['Typical', d.per_sqm.median], ['Highest', d.per_sqm.max]]) { const k = el('div', 'kpi'); k.append(el('div', 'meta', label), el('b', '', peso(v)), el('div', 'meta', 'per sqm')); kpis.append(k); }
                const k = el('div', 'kpi'); k.append(el('div', 'meta', 'Records'), el('b', '', String(d.per_sqm.records))); kpis.append(k);
                box.append(kpis);
            }
            if (d.budget) { box.append(budgetBlock(d.budget, d)); return finish(box, d); }
            if (d.bargains) { box.append(bargainsBlock(d.bargains)); return finish(box, d); }

            if (d.estimate) box.append(calculator(d.estimate, d.place));
            const parts = [classesBlock(d.classes), d.scope === 'city' ? barangaysBlock(d) : null, marketBlock(d.asking_vs_zonal), recordsBlock(d.records, d.records_of_the_class ?? d.records_total, !!d.estimate)];
            for (const p of parts) if (p) box.append(p);
            if (d.all_other_lots) box.append(el('div', 'meta', 'A lot on none of these streets: "All other lots" at ' + peso(d.all_other_lots.per_sqm) + ' per sqm.'));
            return finish(box, d);
        }

        function backButton(box) {
            if (!stack.length) return;
            box.append(button('ghost', '← Back', () => show(stack.pop())));
        }

        function finish(box, d) {
            box.append(el('div', 'foot', (d.disclaimer || 'BIR zonal values are for tax purposes and may differ from market prices.') + ' Source: zonalvalue.ph.'));
            app?.autoResize?.();
        }

        createMcpApp(async (mcp) => {
            app = mcp;
            mcp.onToolResult((params) => { stack.length = 0; show(params); });
            mcp.autoResize?.();
        });
        </script>
    </x-slot:head>

    <div id="root"><p class="empty">Loading the zonal values…</p></div>
</x-mcp::app>
