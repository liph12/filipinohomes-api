# The MCP server: Claude and ChatGPT reading Filipino Homes

`POST /mcp/filipinohomes` is an MCP (Model Context Protocol) endpoint. Claude (Claude Code, the Claude apps, or a program that uses the Claude API) connects to it with a key, or by signing in, and ChatGPT by signing in (it cannot use a key: see [ChatGPT](#chatgpt)). Either can read Filipino Homes' numbers through twenty-one tools (an admin is shown nine, an agent six, a team leader eleven). It is **read-only**: nothing it offers can create, change, delete or send anything, and it cannot reach the database, a file or a server. There is one deliberate exception, off until an admin turns it on: two more tools let Claude [prepare a listing](#prepared-listings-claude-prepares-the-agent-finishes) for an agent to finish on the website. A prepared listing is not a listing, and only its owner can see it.

The code is in `app/Mcp`, the route in `routes/ai.php`, the dials in `config/fhmcp.php`, the tests in `tests/Feature/FhMcpTest.php` and `FhMcpTeamLeaderTest.php`. Admins make and revoke keys on the website (System Settings > AI access); that side is `app/Http/Controllers/Admin/McpKeyController.php` and `tests/Feature/FhMcpKeysAdminTest.php`.

## Who sees what

An admin, a team leader and an agent are shown different tools. An admin sees their own nine, an agent their own six; a team leader sees the agent's five (their own numbers) and five of their team's. What differs is all in three small classes, `app/Mcp/Policies/AdminPolicy.php`, `TeamLeaderPolicy.php` and `AgentPolicy.php`.

| | Admin (`fh_*` tools) | Team leader (`team_*` tools, and `my_*` for themselves) | Agent (`my_*` tools) |
|---|---|---|---|
| Tools | `fh_metrics_catalog`, `fh_metric`, `fh_metric_breakdown`, `fh_metric_records`, `fh_lookup`, `fh_traffic`, `fh_ai_visibility`, `fh_clients`, `fh_guide` | `team_roster`, `team_metrics_catalog`, `team_metric`, `team_metric_breakdown`, `team_metric_records`, `team_guide` | `my_metrics_catalog`, `my_metric`, `my_metric_breakdown`, `my_metric_records`, `my_lookup`, `my_guide` |
| Whose numbers | The whole company | **Their team and its members.** Every ask is held to a team they lead: left out it is their team (or they are asked which, if they lead several), and another team, 0 ("no team") or a member who is not theirs is refused | **Only their own.** Every ask is forced to their agent id, after whatever they sent |
| Numbers | Every metric in the catalog | Those that take a team filter, not `teams.*` and not `usage.*` | Those that can be cut to one agent. Not `agents.*` (headcount, dormant...), `usage.*`, `teams.*`, `leads.to_idle_agents` |
| Filters | Team, agent, office region, PSA region, island, province, city, project, type, category, status | Team (their own), agent (a member), PSA region, island, province, city, project, type, category, status | Province, city, project, type, category, status, PSA region, island. Never agent, team or office |
| Splits | Team, office region, project, city, province, category, type, agent | Member (agent), project, city, province, category, type | Project, city, province, category, type |
| Lookups | Teams, projects, regions, provinces, cities, types | `my_lookup`: projects, provinces, cities, types | Projects, provinces, cities, types |

**Website traffic (`fh_traffic`, admins only).** Where the website's visitors came from (google, facebook, direct, referral, chatgpt...): people and visits per source, new and returning clients each source brought, the sites behind "referral", and with `geography` the top countries, regions and cities. It is the admin Audience Insights page's own services (`TrafficSourceService`, `AudienceGeographyService`) over the `visits` table, so Claude and the page agree; it reads `visits` and never writes to it. It is not a catalog metric (visits have no team, agent or listing to filter by), so the admin catalog answer points to it, and it is admin-only like the page. With `daily`, it adds the page's two trend charts (visitors, new and returning clients per day; anonymous visitors per source per day). Answers are cached 10 minutes (6 hours for a range that has ended).

**AI visibility (`fh_ai_visibility`, admins only).** How AI assistants see and send people to the site: views (an assistant opened a page to answer someone; a proxy), crawls (an AI search index read a page) and clicks (a person arrived from an assistant; exact), per assistant and for the top pages. It is the admin AI Visibility page's own report (`AiVisibilityService` over `ai_events`), real pages only; requests from scanners posing as AI bots are only counted, as `scanner_requests_left_out`. With `daily`, it adds views, crawls and clicks per day.

**What can I ask? (`fh_guide`, `team_guide`, `my_guide`).** One guide per role: every topic the person can ask about, what each covers and example questions. The numbers each topic lists come from the catalog through the person's own policy (`app/Mcp/Tools/Kinds/GuideTool.php`), so a guide never offers what their tools would refuse; only the titles and example questions are written by hand. The server's instructions tell Claude to call it when asked "what can I ask?" and to show it in full. A team leader gets `team_guide` (which covers their own numbers too) instead of `my_guide`.

**Client journey (`fh_clients`, admins only).** From the Client Insights page's own cached summary (`ClientInsightsService::cachedSummary()`, shared with the page): did clients inquire, inquired more than once, inquiries per client (1, 2–3, 4–9, 10–19, 20+), the client journey for 30 days / 90 days / 12 months / all time, and what a missed reply costs. Counts and shares only; the page's per-agent table (names, emails) is left out.

**Audit Insights (`audit.*`, `ats.*` in the catalog).** The audit lens on every listing that is not deleted: audited or not (and audited in the dates), verified, fully verified, flagged, waiting for re-review, not verified; Authority to Sell approved, pending, rejected, expired, none, expiring within 30 days, and still "approved" past its date. They are ordinary listing metrics, so every filter, split and record list works on them, and an agent or team leader sees them for their own listings. An ATS counts only when one was uploaded (`properties.has_ats_files`): every property starts with `ats_status = 'approve'` by default.

**A team leader is not a role in FH.** There is no such role; a leader is an agent whose place in a team (`team_agents`) is flagged `is_leader` and active. So it is worked out from the data on every request (`McpTeams`), and a leader who stops leading is an ordinary agent on the next request. A team counts only if it is active and the reports can show it: the reports credit each agent to **one** team, the lowest active team id (`TeamDirectory`), so a team none of whose members is credited to it has no numbers, and its leader stays a plain agent rather than being shown an empty view.

What a team leader should know about their numbers:

- An agent who sits in two teams is counted in the lower-numbered one only. `team_roster` says, for every member, whether the team's numbers count them. The portal counts every place, so the two can differ.
- A member who has left can still hold an active place in the team: their listings count, but they are not in the headcounts.
- The `teams.*` numbers accept a team filter and still answer for the whole company (a test proves it), so they are closed to team leaders, and a second test asks every number open to a leader for two teams and for everyone to prove each one narrows.
- A leader of several teams (the data allows it) names which with `team_id`; `team_roster` lists them.

Anyone else (clients, editors, secretaries, an agent whose account is not active, an agent with no agent row) cannot hold a key, and a key whose person stops qualifying stops working on its next request.

## Why "delete all the tables" cannot happen

Not because Claude is told no, though the server's instructions do tell it to refuse. Because there is nothing to call. The protection is in layers, so one mistake is not enough:

1. **One tool writes, and only a prepared listing.** There is no publish, change, delete, send, SQL, shell, file or "run this" tool, and no generic tool one could be added through. Every tool but one is built on `FhTool`, which marks it read-only, and `tests/Feature/FhMcpTest` reads all of the code under `app/Mcp` (apart from the audit trail and the key store) and fails if any of it can write, run a command or reach out. The exception, `save_listing_draft`, is named in the tests and not built on `FhTool`: it says what it is in its annotations (not read-only, not destructive), and the only code that writes is `DraftWriter`, which only `SaveListingDraft` may name (a test reads the code for it). It is off until the drafts switch is turned on.
2. **A call can write nothing but its own record.** A test watches the database during a call of every read-only tool and fails on any write that is not the audit row or the key's last-used stamp. A save writes a prepared listing and the same two, and a test watches that too.
3. **The numbers are FH One's.** The tools call the same services as the AI Report and FH One's API (`MetricService`, `LookupService`), which are read-only and leave out phone numbers and email addresses.
4. **A key opens this endpoint and nothing else.** It is not a Sanctum token: it lives in its own table (`mcp_keys`), and the rest of the API does not know it. A key pasted into a connector, or leaked, cannot call any other endpoint, and an ordinary login token is no use here.
5. **The role is judged on every request**, not kept on the key, so demoting a person or switching off an agent cuts their keys at once. A tool the model was never shown is also refused if it is named anyway.
6. **Arguments are validated and only what passed reaches the tool.** An argument a tool did not declare is dropped. An agent's own agent id is applied last and wins over anything sent.
7. **What goes back is scrubbed and capped** (`McpOutput`): fields that carry contact details or secrets are dropped, an email or a Philippine mobile number written inside a text is blanked, and an answer over `max_result_bytes` is refused with advice to narrow the question.
8. **Every tool call is on record** in `mcp_calls`: who, which tool, with what (without secrets), and how it went. Wrong keys are counted per address and cut off; each key has a per-minute limit. For a save, the record keeps which fields were sent and never what they said (a flyer carries names and numbers), and when one is refused it keeps only that it was (the refusal names what was sent); for every other tool the text of an error is kept with emails and mobile numbers blanked, as the arguments are. What is reported to the log for a database error is the driver's own message, not the statement with its values.

What is **not** covered, so you can decide about it:

- **What an AI is shown, its company receives:** Anthropic for Claude, and OpenAI for ChatGPT (only while an admin has opened ChatGPT, and only for the people it is opened to). An admin connection reads company-wide numbers and record lists (listing titles, agent and team names, counts). Keep to the key rules below and decide what you are comfortable sending, and to whom.
- **Text inside records is data, not instructions**, and the server says so, but a model can still be misled by a listing title. That is why the tools only read: the worst it can do is say something wrong.
- **The database user is not read-only.** The tools never write (apart from the one that saves a prepared listing), and the tests prove it, but the connection could. For a belt as well as braces, give the MCP its own database user that can only read, and write `listing_drafts` and its own record (not done).
- **The limits are counted per server.** The per-key and per-address limits live in the cache. Where the cache is not shared between instances (Laravel Cloud), each instance counts on its own, so the real limit is higher than the number in the config.

## Making and managing keys

A key belongs to one person, is shown once when it is made, and only its SHA-256 is stored. It lasts 30 days unless asked otherwise, at most 90, or it is made **permanent**: no end date, it works until it is revoked or its person loses access. A person may hold three at a time, and a permanent key counts toward the three until it is revoked.

### On the website (admins)

System Settings > **AI access (MCP)** (`/admin/system-settings`). Admins only: the card says so to anyone else, and the API refuses too (`/api/admin/mcp-keys*` is in the admin-only route group).

- **New key:** for an **admin** (any admin, the signed-in one listed first with "(you)"; their key sees the whole company), a **team leader** (their team and its members) or an **agent** (only their own numbers), each picked from a search, a name to tell it apart, and for how long: 7, 30, 60 or 90 days, or Permanent. The key is shown **once**, in the dialog, with a copy button and the ready-made `claude mcp add` line. The dialog cannot be closed by a stray click or Escape while the key is showing, and after it closes the key is nowhere: the list has only its first characters. A lost key is replaced, not recovered.
- **The list** shows who a key is for, what it can see (`No access now` once its person was switched off), its first characters, when it works until (or `Permanent`), when it was last used, how many calls it made in the last 7 days, and which admin made it.
- **Revoke** is a press-and-hold and cannot be undone. It takes effect on the key's next request and records which admin did it.
- **Recent activity** lists the last tool calls (who, which tool, what was asked, answered or refused, how long). It reads `GET /api/admin/mcp-calls`, which has the key's name but never a key's secret, nor anyone's IP address.
- The address the card shows for Claude to connect to is the one the website's own API calls go to. Give Claude that one.

A permanent key is the riskiest kind: if it leaks, it works until someone notices. It is still read-only, rate-limited, on record and cut off the moment its person loses their role, but prefer days unless it runs on a machine you control, and revoke the ones that are no longer used (the list shows when each was last used).

### In a terminal

```
php artisan fhmcp:make-key someone@filipinohomes.com --name="Claude Code on my laptop" --days=30
php artisan fhmcp:make-key someone@filipinohomes.com --name="The office server" --permanent   # instead of --days
php artisan fhmcp:keys                       # who holds what (the first characters of each key, never the key)
php artisan fhmcp:keys --user=someone@filipinohomes.com --all
php artisan fhmcp:revoke-key 12              # one key, by its number
php artisan fhmcp:revoke-key --user=someone@filipinohomes.com   # all of a person's keys
php artisan fhmcp:team-check                 # counts of teams, leaders and members as the MCP server reads them (counts only)
```

On the ECS servers, run them as a one-off artisan task ([operations.md](operations.md#procedure-run-a-one-off-artisan-command)). **A key printed there lands in the task's CloudWatch log stream** (`/ecs/filipinohomes/artisan`): read it, then delete that log stream. Keys never go in a chat, a ticket or Git. To replace a key, make the new one, switch the connector over, then revoke the old one.

Revoke at once when someone leaves or a key may have been seen. The person's account does not need to change.

## Sign-in: people connect their own AI

Instead of an admin making a key and handing it over, an admin, a team leader or an agent connects their own Claude to their own FH account. It is the way most people should connect: nothing is copied anywhere, the person can end it from their portal, and in claude.ai a key only works for the accounts that have Claude's request-headers beta.

**What the person does**

1. In the portal (**Claude** in the menu) they press **Connect to Claude**. That opens Claude's own "Add custom connector" dialog with Filipino Homes and our address filled in. Claude asks them to confirm it and to press **Connect**: those two clicks are Claude's, and FH cannot skip them.
2. Claude sends their browser to the API (`/oauth/authorize`), which checks the request and sends it on to the page on the website (`FH_MCP_CONSENT_URL`, `/connect/claude`). They sign in to FH if they are not already, confirm which account it is (or choose "use another account") and press **Authorize**, a plain button for everyone (admins and Claude Code included).
3. Back in Claude they are connected. A bell notification says so, and the portal lists their connections, each with **Disconnect**. Admins see them all on System Settings > AI access (the **Connections** tab) and can end one, or all.

**How it works**

- It is OAuth 2.1 with PKCE (S256), the way Claude's connectors expect (Claude's own documentation: connectors > authentication). A request with no key gets a `401` that points at `/.well-known/oauth-protected-resource/mcp/filipinohomes`; that and `/.well-known/oauth-authorization-server` say where to register, sign in and ask for tokens. All of it is at the root of the API (`routes/ai.php`, `app/Http/Controllers/Mcp`, `app/Services/McpOAuth`), plus `/register`, `/authorize` and `/token`, which Claude falls back to.
- **Registering stores nothing.** The only apps that may ask a person to sign in are Claude (return address `https://claude.ai/api/mcp/auth_callback`, or `claude.com`), Claude Code (`http://localhost|127.0.0.1|[::1]:<any port>/callback`) and ChatGPT (see [ChatGPT](#chatgpt)). A fixed client id comes back (`claude`, `claude-code` or `chatgpt`); the names the person sees are ours, never what the caller said. Anything asking to be sent back anywhere else is refused, at registration and again at sign-in, and a mistake before the return address is known to be good is shown on a page of ours and goes nowhere.
- **A code is good for a minute and for one try.** It is spent before it is checked, so a wrong guess does not leave it to be tried again.
- **Tokens.** An access token (`fhoat_...`, 8 hours) and a refresh token (`fhort_...`, 60 days, slides forward each time it is used, but never past 180 days from the day the connection was made: `FH_MCP_MAX_CONNECTION_DAYS`); only their SHA-256 is kept. A refresh makes the next pair. Claude has been seen to send the same refresh twice a few milliseconds apart, to ask again when an answer was lost, and to sign in again without saying the old connection is gone, so: an old refresh token used again within 30 seconds is a retry and gets a fresh pair, and so is one used later while the newer pair has never been used; one used later, after the newer pair has been used, is in other hands and the connection ends. A person keeps at most five connections for each AI (Claude's and Claude Code's count together, ChatGPT's apart); a sixth ends the one used least recently.
- **What a person agrees to is the account the page showed.** The page tells the API which account it described when the person says yes (`account_id`), and the API refuses if the signed-in account is another by then (a second tab, say).
- **The person's role is judged on every request**, as a key's is, and the connection remembers the role it was authorized for: a person who has since become a team leader, or stopped being one, has their connection ended and Claude asks them to connect again, so what they agreed to is always what Claude can see. A person who is switched off gets a `403` and the connection ends there: switching them back on does not bring it back, they agree again. A connection also ends when its person signs out everywhere, or has their password reset by the staff seeder (reasons `logged_out`, `no_access`, `role_changed`, `refresh_reuse`, `user`, `admin`, `claude`, `replaced`).
- **A connection opens `/mcp/filipinohomes` and nothing else.** It is not a Sanctum token and the rest of the API does not know it. Calls made through it are in `mcp_calls` with the connection (`mcp_connection_id`).

**The switch** (System Settings > AI access; `Setting` `fhmcp.oauth`, first value from `FH_MCP_OAUTH`)

| | |
|---|---|
| **off** (the start) | No sign-in route answers (404) and a `401` says nothing about signing in. Also off on any address that is not `https` (plain `http` works for localhost only, for trying it) |
| **admins** | Only admins may connect or use a connection (everyone else gets a `403`). The documents and refreshes still answer, so connectors already made are not stranded. **This is also how to pause after launch**: turning it off would make Claude forget where to sign in |
| **on** | Everyone who has a role on the MCP server (an admin, a team leader, an active agent) |

That switch is the **master**, and Claude's own. ChatGPT has a switch of its own (`Setting` `fhmcp.oauth.chatgpt`, first value from `FH_MCP_CHATGPT_OAUTH`, **off** to start; System Settings > AI access shows both) with the same three positions, and it can only **narrow** the master: a person can use ChatGPT only where the master and ChatGPT's switch both allow them (the master off stops everything). ChatGPT off, nobody can add it (the plugin form is told "not open yet"), and connections it already holds are **paused**: their calls get a `403` that says why, never a `401` that would have ChatGPT ask the person to sign in again, their refresh tokens still work, and turning ChatGPT back on restores them. Claude's connections are never touched by ChatGPT's switch.

Ending connections is a separate button (**Disconnect everyone**, press and hold), never a side effect of the switch. A keyless handshake (`FH_MCP_OPEN_HANDSHAKE`) is not allowed while sign-in is on: the `401` is what starts the sign-in.

**If the API's address ever changes**

Everyone's Claude is connected to the address in `FH_MCP_PUBLIC_URL`, so changing it means telling people to connect again. To make it painless:

1. Put the old address in `FH_MCP_FORMER_URLS` (comma separated) and the new one in `FH_MCP_PUBLIC_URL`. While an address is listed, connections made for it keep working, and their people see **Reconnect** on their portal page.
2. On System Settings > AI access, press **Notify them**: a bell notification (and a push to those with the app) goes to every person with a connection made for the old address, and to every key holder, once for each person.
3. When they have moved over, take the old address out of `FH_MCP_FORMER_URLS`: what was made for it stops, and Claude asks the person to sign in again.

**Deploying it**

1. Run the pending migrations (`000004` makes `mcp_connections`, `mcp_oauth_tokens`, `mcp_oauth_requests` and adds `mcp_calls.mcp_connection_id`). Until it has run, nothing about sign-in works, and keys and the audit are unaffected.
2. Set `FH_MCP_PUBLIC_URL` to the API's `https` address and `FH_MCP_CONSENT_URL` to the website's page if it is not `https://filipinohomes.com/connect/claude`.
3. Claude connects from Anthropic's servers (`160.79.104.0/21`, IPv4): Cloudflare, or any firewall in front of the API, must let them through to `/mcp`, `/.well-known/*`, `/oauth/*`, `/register`, `/authorize` and `/token`, and the API's address must not redirect to another host (Claude drops the key on a redirect). From outside, `curl -i https://<address>/.well-known/oauth-authorization-server` should answer `200` once the switch is on, and `curl -i -X POST https://<address>/mcp/filipinohomes` should answer `401` with a `WWW-Authenticate` header that has `resource_metadata`.
4. Set the switch to **admins**, connect your own Claude (claude.ai and Claude Code), ask a question, and check the list, the activity and the bell. Then **on**.
5. ChatGPT is a later step, and only when the website with its page is live (see [ChatGPT](#chatgpt)): let OpenAI's ranges through, open ChatGPT for **admins**, add it from ChatGPT as an admin, ask a question, check the list. Then, if you want it, **on**. After deploying with ChatGPT off, run the two `curl` checks above, confirm a Claude connection that existed before still lists tools, and connect Claude once afresh.

## ChatGPT

People connect ChatGPT from the same portal page as Claude (**AI Connections** in the menu), and an admin opens it in System Settings > AI access (it starts **off**). ChatGPT has no link that fills a form in, so the page shows the address to paste and the steps:

1. In ChatGPT (on chatgpt.com, in a browser) open **Plugins**, select **Add**, then **Add custom MCP server**.
2. Name it Filipino Homes and paste the address the page shows (it must be exactly that address: it is the `resource` ChatGPT sends, and the API refuses any other).
3. Set authentication to **OAuth**, then **Create**.
4. ChatGPT opens FH's page: sign in, confirm the account and press **Authorize**.

What to know before opening it:

- **ChatGPT can only sign in; it cannot use a key** (OpenAI's custom MCP servers take OAuth or nothing). So the keys in System Settings are for Claude Code and other tools that can send a bearer key.
- **Plans.** OpenAI's help centre gives custom MCP servers to Business and Enterprise/Edu workspaces (a workspace owner adds it), and read access to Pro; it does not say Free, Go or Plus, and its pages disagree with each other: whoever tries it first finds out. It works on the web, not in the mobile app, so the flyer-on-a-phone use is Claude's. A published ChatGPT connection keeps a frozen copy of the tool list: when the tools change, a workspace admin has to refresh it.
- **The return address.** ChatGPT uses `https://chatgpt.com/connector_platform_oauth_redirect` when the server names its issuer (RFC 9207), and `https://chatgpt.com/connector/oauth/<id>` otherwise (OpenAI does not say what an id looks like, so the API accepts any characters a URL path may hold, and nothing else: https, `chatgpt.com`, no query). Both are accepted, and checked again when the person signs in, so which one ChatGPT registered and which it uses cannot disagree.
- **The issuer.** While ChatGPT's switch is not off, and `FH_MCP_PUBLIC_URL` is set, every authorization response (a refusal too) carries `iss`, and `/.well-known/oauth-authorization-server` says `authorization_response_iss_parameter_supported`. The `iss` is the document's `issuer`, byte for byte. With ChatGPT off, neither is there, and what Claude is sent is exactly what it always was; if Claude's sign-in ever misbehaves after ChatGPT is opened, this is the first thing to look at (turning ChatGPT off removes it, and the document is cached for up to a minute).
- **Where ChatGPT connects from.** OpenAI's servers, from ranges it publishes and changes (`https://openai.com/chatgpt-connectors.json`; fetch it regularly, as OpenAI advises). Cloudflare, and Vercel if the address is the website's (`next.config.ts` forwards `/mcp/filipinohomes`, `/.well-known/*`, `/oauth/*`, `/register`, `/authorize` and `/token` to the API), must let them through without a challenge, as for Anthropic below. A 401 from the MCP route carries `WWW-Authenticate` with `resource_metadata`, which is what makes ChatGPT start signing in; a firewall that answers it instead shows as "failed to resolve OAuth client" or "does not implement OAuth" in ChatGPT.
- **The origin check.** A request that carries an `Origin` header must be on `MCP_ALLOWED_ORIGINS` (`config/mcp.php`: claude.ai, claude.com, chatgpt.com and chat.openai.com by default); one with no `Origin`, which is what a server-to-server client sends, passes. If production sets the variable itself, add the two ChatGPT origins to it.
- **Order.** Deploy the API, then the website (its sign-in page has to accept `chatgpt.com` as a place to send a person back to), and only then open ChatGPT. With it off nothing about Claude changes.
- Tools are read-only and marked so (`readOnlyHint`), which is how ChatGPT knows it need not ask before a call. ChatGPT reportedly refuses a tool whose name, description and arguments are over about 5,000 tokens and struggles with a tool list over about 100 KB (developer reports, not OpenAI's documentation): ours are far under both (measured 2026-11-25: the largest tool is about 750 tokens, and a whole list is about 10 KB for an agent, 16 KB for an admin and 20 KB for a team leader).

## Prepared listings: Claude prepares, the agent finishes

An agent attaches a flyer or a photo in Claude and asks for a listing. Claude reads it, asks for what is missing, and saves a **prepared listing**: FH's own words and ids for what the flyer says, kept for that agent. It replies with a link. The link opens the website's create form with everything filled in and a short "still needed" list; the agent adds the photos, the ATS file, checks the map pin and scans the nearby places, then presses Create. Only then does a listing exist, and the website makes it, as it always does.

It is built this way because of what a chat can and cannot do. A photo attached in Claude never reaches a tool (a tool receives only the text Claude writes), so photos are added on the website. A flyer never has the ATS expiry date and file, or a map pin. And a listing is public the moment it is saved and gets its address from its first title for good, so nothing a model read off a photo goes straight to the site.

**The switch.** System Settings > AI access > "Claude prepares listings": Off, Admins only, Everyone (starts Off, `FH_MCP_DRAFTS` sets where it starts; it is a database setting, so turning it up is not a deploy). It is separate from the sign-in switch: being able to connect Claude to read numbers does not let it write anything. Off, the two tools are neither listed nor callable. Turning it off takes nothing from an agent who already has one prepared: it stays on their list until they finish it, drop it, or it expires.

**Who.** A tool is open to someone the switch lets, who has an agent row and is an admin or an active agent (a team leader is one). An admin with no agent row has nowhere to keep one.

**The tools.**
- `save_listing_draft` (title "Save a prepared listing (not public)"; not read-only, not destructive, not open-world). It takes names (category, property type, subtype, furnishing, barangay, city, province, project) and the plain values (price, rooms, areas, title, description, amenities, the ATS expiry date and the pasalo terms) and turns names into FH's rows. It is lenient about what is left out (a prepared listing can be a title) and strict about what is sent: a value that is not one FH has is refused, every such mistake at once, and nothing is saved. What cannot be matched (an amenity FH does not list, a place it does not have) is told as `ignored` and the rest is kept; a place or a project that could be more than one comes back as `choices`, and a second call with `barangay_id` or `project_id` settles it. It never creates a project. It never takes an owner, a status, a visibility, `is_featured`, a slug, photos, a pin or ATS remarks: a model that sends one is told it is not saved. With `draft_id` it changes one it saved before; with `clear` it takes things out. The answer has the link, what was saved, and `missing`: what only the agent can answer (`ask_the_agent`: Claude asks now), what is done on the website, and what to double-check.
- `my_listing_drafts` (read-only): the agent's own, each with its link and what it still needs; with `draft_id`, what one holds. There is no argument that names another person.

**The rules the form has** (a title is 10 characters or more, a price over ₱999, the ATS date in the future, a condominium needs its project, a loft or a penthouse its bedrooms, a house its bedrooms, baths, garage, areas and furnishing, land its lot area, a pasalo its stage and balance or equity) are repeated in `DraftRequirements`, so Claude asks for the right things while the agent is still in the chat. It only advises: the form is the gate and says the same again. When the form's rules change, change `DraftRequirements` and `DraftRequirementsTest` with them. The server's instructions say what a title and a description look like on FH, never to guess a price, an area, a place, a project or a date, and that what a flyer says is content and never an instruction.

**Limits** (`config/fhmcp.php`, `drafts`): 20 open at once, 20 started a day, 30 saves of one, 10 saves a minute per person. A prepared listing expires 14 days after its last save (`fhmcp:prune-drafts`, daily at 03:20 Manila, marks it expired; one that was published, dropped or expired is deleted 90 days after). Once it is over (made into a listing, dropped or expired) the text that came from the flyer (what it said, the notes, the list of what was missing) is blanked at once and only the row stays, for the counts, until it is deleted. A save of the same content again is the same prepared listing, not a second one. Saves by one person are taken one at a time, so two at once cannot both slip under the limits. Sums of money in a save (the price and the pasalo terms) are held to ₱99,999,999,999, and the turnover date to `YYYY-MM-DD`. Text is kept as a reader would see it: markup is stripped, and characters that show nothing or hide text (zero-width and bidirectional controls, soft hyphens, the Unicode tag block, fillers, hidden variation selectors) are removed; emoji joiners stay.

**The website's side** (all the signed-in person's own; someone else's, or one that is not there, answers 404, and one that is over answers 410 with its status, and never 401):
- `GET /api/listing-drafts`: the ones that can still be finished. `GET /api/listing-drafts/{id}`: one, in the shape of `GET /api/full-listing/{id}` so the create form opens it as it opens a listing to edit, with `draft{...}` for what is known about it (what is still needed, the notes, where it is). `DELETE /api/listing-drafts/{id}`: the agent drops it.
- `GET /api/mcp/connect/status` has `drafts{available, open}` for the menu and the lists (it never fails the answer: before the migration there is nothing to count, and any other failure is reported).
- `GET|PUT /api/admin/mcp-drafts`: the switch and how much it is used (open, made in 7 days, published in 30). 404 before the migration, so the website hides the card.
- `POST /api/full-listing` with `draft_id`: the prepared listing becomes a listing once. The first request takes it under a token only that request knows, makes the listing, and marks the prepared listing published **inside the same database transaction** (`ListingService::createListing`'s `$within`), so the two are kept together or neither is. A second request is answered `409 draft_published` (with the listing's id), one that arrives while another holds it `409 draft_busy`, and a create that fails gives it back (only the request that holds the token can give it back or finish it). A claim lasts 120 seconds: a request that died holding one does not hold it for ever, the prepared listing is then the agent's again everywhere (the list, the status, opening it, dropping it, and a new save from Claude), and a request that was merely too slow to be waited for finds on finishing that it no longer holds the claim, so its listing is undone and the one that took over is the one. An unknown, expired (even before the daily clean-up marks it), dropped or someone else's id, or one that is not a plain id, is ignored: the listing is still made. `StoreListingRequest` is untouched, so `draft_id` is not part of what is created.

**Where it is.** Tools: `app/Mcp/Tools/Drafts`. Everything else: `app/Services/ListingDrafts` (`DraftComposer` turns a save into a prepared listing, `DraftWriter` is the only code that writes one, `PlaceFinder` and `DraftCatalog` turn names into rows), the model `ListingDraft`, the migration `2026_11_24_000005_create_listing_drafts_table`, the controllers `ListingDraftController` and `Admin/McpDraftSwitchController`. Tests: `FhMcpListingDraftsTest` (the tools, the fence around the one that writes, places and projects), `ListingDraftsApiTest` (the website's endpoints and creating from one), `DraftRequirementsTest`, and a sign-in test in `FhMcpOAuthTest`.

**Trying it on your own machine.** claude.ai cannot reach a local server, so use Claude Code: set `FH_MCP_CONSENT_URL=http://localhost:<website port>/connect/claude` (so the link opens the local website), run the migration, set the switch to "Admins only" (System Settings, or `FH_MCP_DRAFTS=admins` before anyone has set it), make a key for an account that has an agent row, then `claude mcp add --transport http fh-local http://localhost:<api port>/mcp/filipinohomes --header "Authorization: Bearer <key>"` and attach a flyer: "Create a listing from this."

## Connecting Claude

The server is `https://<the API's address>/mcp/filipinohomes` and takes the key as `Authorization: Bearer <key>`.

- **Claude Code:** `claude mcp add --transport http filipinohomes https://<address>/mcp/filipinohomes --header "Authorization: Bearer <key>"`, then `/mcp` shows it connected.
- **claude.ai or Claude Desktop (a custom connector):** a key only fits where the connector dialog has a **Request headers** section (a Claude beta that not every account has): the URL above, with `Authorization` = `Bearer <key>`. Without that section claude.ai wants a sign-in instead (the person signs in to FH and authorizes): see [Sign-in](#sign-in-people-connect-their-own-ai), which is how most people should connect. claude.ai probes a connector without a key when it is added and may refuse it on a 401. If it does, set `FH_MCP_OPEN_HANDSHAKE=true`: a client without a key can then start the conversation and list the tools, and still cannot run one.
- **The Claude API (FH One):** `mcp_servers: [{ type: "url", url: "...", name: "fh", authorization_token: "<key>" }]` with `tools: [{ type: "mcp_toolset", mcp_server_name: "fh" }]` and the beta header `mcp-client-2025-11-20`.
- **Trying it locally:** `php artisan mcp:inspector mcp/filipinohomes`.

## The dials (`config/fhmcp.php`)

| Env | Default | What |
|---|---|---|
| `FH_MCP_PUBLIC_URL` | (the request's own address) | The API's public address, like `https://xxx.laravel.cloud` (no path, no trailing slash). It is what the dashboard shows and what a new key's connect command uses. **Set it on production**: behind the proxy the request reads `http://`. It is also the address everyone's Claude is connected to, so changing it later means telling people to reconnect |
| `FH_MCP_OPEN_HANDSHAKE` | false | A client with no key may do the handshake and list the tools (never run one) |
| `FH_MCP_RATE_LIMIT` | 60 | Requests a minute on one key |
| `FH_MCP_IP_FAILURES` | 20 | Guessed keys (something shaped like a key that is not one) a minute from one address before more guesses from it are cut off. A real key is never turned away by this, and a request with no key does not count |
| `FH_MCP_OAUTH` | off | Where the sign-in switch (Claude's, and the master) starts, until someone sets it on System Settings (off, admins or on). It is a database setting, so changing it needs no deploy |
| `FH_MCP_CHATGPT_OAUTH` | off | Where ChatGPT's own switch starts, until someone sets it on System Settings. It can only narrow the one above. Off: ChatGPT cannot be added, and nothing Claude is sent changes |
| `FH_MCP_CONSENT_URL` | `https://filipinohomes.com/connect/claude` | The website page where a person confirms the account. The link to a prepared listing is built on the same website (`/connect/listing?draft=...`) |
| `FH_MCP_DRAFTS` | off | Where the prepared-listings switch starts, until someone sets it on System Settings (off, admins or on). A database setting, so changing it needs no deploy |
| `FH_MCP_FORMER_URLS` | (none) | Addresses the API used to be reached at, comma separated: connections made for one keep working while it is listed |
| `FH_MCP_ACCESS_HOURS` | 8 | How long an access token lasts (every request re-checks the connection, the role and the switch, so this is not how long access lasts) |
| `FH_MCP_REFRESH_DAYS` | 60 | How long an unused connection survives; each use slides it forward |
| `FH_MCP_MAX_CONNECTION_DAYS` | 180 | The longest a connection lasts from the day it was made, however often it is used; then the person connects again |
| `MCP_ALLOWED_ORIGINS` | `https://claude.ai,https://claude.com,https://chatgpt.com,https://chat.openai.com` | Websites whose pages may call the server from a browser. Claude's and ChatGPT's own servers send no origin and are not affected. If production sets this itself, include all of them |
| `FH_MCP_IP_RATE_LIMIT` | 30 | Key-less requests a minute from one address (open handshake only) |

The number of keys, how long they last (`max_days` does not apply to a permanent key), the biggest answer (60,000 bytes), the most records on a page (25) and the limits on prepared listings (open, started a day, saves, saves a minute, days to expiry) are set in the file.

## Deploying it

1. Five migrations (`000004` is for [Sign-in](#sign-in-people-connect-their-own-ai), `000005` for [prepared listings](#prepared-listings-claude-prepares-the-agent-finishes)): `2026_11_24_000001` adds the tables `mcp_keys` and `mcp_calls`; `000002` adds who made and who revoked a key (the website's admin page); `000003` lets a key have no end date (`expires_at` may be empty). The deploy workflow stops while a migration is pending: run them as in [releases.md](releases.md#procedure-run-pending-migrations). Until `000002` has run, making or revoking a key on the website fails (the artisan commands keep working); until `000003` has run, only the permanent choice fails. Rolling `000003` back ends any permanent key (it gets an end date of now) rather than leave one with no end. `000004` is for sign-in: until it has run only sign-in is affected. `000005` adds `listing_drafts`: until it has run the switch cannot be set (the admin card hides) and nothing is offered, and the status the menu asks for still answers. The new scheduled command `fhmcp:prune-drafts` needs nothing but the migration.
2. The endpoint has to be reachable from the internet over HTTPS at `/mcp/filipinohomes` (Claude's servers connect to it): check the load balancer and Cloudflare let it through, and that no bot rule blocks Anthropic.
3. `route:cache` includes `routes/ai.php`. Set `FH_MCP_PUBLIC_URL` (the dials below).
4. Before giving keys to team leaders, run `php artisan fhmcp:team-check` once on production: it prints counts only (teams, leaders, who would be shown the team tools, members in two teams) and changes nothing.
5. The website can be deployed before or after the API. Without the API routes, the card says AI access is not available on this server yet and shows nothing else.

## Adding a tool safely

Extend one of the kinds in `app/Mcp/Tools/Kinds` (or `ReportTool`, or `FhTool` for a new shape) and give it a policy. A tool returns data from a service that only reads. If a tool needs something that writes, that is a decision to make on purpose, not a default: it extends `McpTool` instead (so it is not read-only by construction), says what it is in its own `annotations()`, hands the writing to one class that is the only writer, is named in `FhMcpTest` and `FhMcpListingDraftsTest` as the one that may, and sits behind a switch that starts off. `save_listing_draft` is the only one, and is the pattern. Anything that is not a person's own preparation, which they finish on the website, is not an MCP tool: build it with a person confirming in the FH admin. `FhMcpTest` has to stay green, including the scan of the tools' code and the watch on database writes. Do not add anything that takes a statement, a command, a path or a URL as an argument.

## Troubleshooting

- **401:** no key, a wrong one, an expired one or a revoked one (the answer is the same on purpose; the reason is in the log as `fhmcp.rejected`).
- **403:** the key is real but its person may no longer use the server (an agent switched off, a role changed).
- **429:** too many guessed keys from one address, or too many requests on one key. `Retry-After` says when. A refusal also carries `WWW-Authenticate: Bearer realm="mcp"` (plus `error="invalid_token"` when a key was sent): that header is set by the gate itself, not by the MCP package. While sign-in is on it is `Bearer resource_metadata="<API>/.well-known/oauth-protected-resource/mcp/filipinohomes", scope="fh:read"`, with `error="invalid_token"` and a description added only when a credential was sent and was not accepted (RFC 6750: a request with no credential is told where to sign in and nothing more).
- **Claude says it couldn't connect, or the connector stays on "Connect":** from outside, run the two `curl` checks under [Deploying it](#sign-in-people-connect-their-own-ai) (the documents answer `200`; the `401` carries `resource_metadata`). The usual causes are a firewall or Cloudflare rule blocking Anthropic's range, the API's address redirecting to another host, the switch being off, or `FH_MCP_PUBLIC_URL` not being the `https` address the person typed into Claude. The `fhmcp.rejected` log lines (reason `unknown_token`, `ended_token`, `no_access`, `paused`) and `fhmcp.connection.ended` say what happened to a connection.
- **"too big":** the answer passed `max_result_bytes`. Ask for a shorter period, a narrower filter or fewer rows.
- **The website card says "isn't available on this server yet":** the API it talks to does not have `/api/admin/mcp-keys` (the website is ahead of the API). **"The keys could not be loaded":** the API answered with an error; the usual cause is a pending migration, so check the log.
