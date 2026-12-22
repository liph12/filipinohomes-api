// Step 1 of the avatar-focus scan (see README.md). All agents the public API lists (public=1, no listing minimum = every active agent), with the photo URL it emits.
import { writeFileSync } from "node:fs";
const API = "https://filipinohomes-api-production-93oul3.laravel.cloud/api";
const g = await (await fetch("https://filipinohomes.com/api/guest-token")).json();
const h = { "X-Guest-Token": g.token, Accept: "application/json" };
const out = [];
let page = 1, last = 1;
do {
  const r = await fetch(`${API}/agents?public=1&per_page=100&page=${page}`, { headers: h });
  if (!r.ok) throw new Error(`page ${page}: ${r.status}`);
  const j = await r.json();
  last = j.meta?.last_page ?? j.last_page ?? 1;
  for (const a of j.data) {
    const av = Array.isArray(a.avatar) ? a.avatar[0] : a.avatar;
    out.push([a.id, a.full_name, typeof av === "string" && av ? av : null, a.public_listings_count ?? 0]);
  }
  page++;
} while (page <= last);
writeFileSync(process.argv[2] ?? "agents.json", JSON.stringify(out));
console.log("agents", out.length, "with photo", out.filter((r) => r[2]).length, "with listings", out.filter((r) => r[3] > 0).length);
