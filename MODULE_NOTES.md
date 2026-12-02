# Hosted AI GPUaaS WHMCS Module — Internal Notes

Working documentation of how this module actually works, for whoever is maintaining or extending it next. Line numbers are approximate as of branch `feature/browser-ssh-terminal` and will drift as the files change — treat them as "look near here," not exact coordinates.

This extends the official [hostedai-whmcs](https://github.com/hostedai/hostedai-whmcs) server module with GPU instance provisioning, a GPU Credits wallet, a browser SSH terminal, and a Multibrand-aware wallet currency feature.

---

## 1. Architecture at a glance

```
modules/servers/hostedai/
  hostedai.php            Main WHMCS server module (CreateAccount, Suspend, Terminate,
                           ChangePackage, ConfigOptions, AdminServicesTabFields, ClientArea)
  lib/Helper.php           API wrapper for the Hosted AI REST API + WHMCS persistence helpers
  lib/ajax.php              AJAX endpoint: OTL login, terminal-token minting, status polling
  lib/terminal.php          Full-page browser SSH terminal (xterm.js)
  templates/manage.tpl      Client-area dashboard
  templates/error.tpl       Fallback error template
  assets/                   CSS/JS (incl. custom.js — OTL login wiring, currently unused, see §9)
  lang/english.php

modules/addons/hostedai_brand/
  hostedai_brand.php        Addon module: admin-editable local/Tunisia brand domain list

includes/
  hostedai_wallet.php        GPU Credits wallet core (balance, ledger, apply/credit/debit)
  hostedai_brand.php         Brand-domain lookup + currency decision (no hardcoded domains)
  hooks/
    hostedai_wallet_topup.php         AcceptOrder/InvoicePaid/InvoiceRefunded/InvoiceCancelled
    hostedai_brand_currency.php       ClientAdd — decides + locks in wallet currency at signup
    hostedai_auto_accept_on_payment.php  InvoicePaid — auto-accepts manually-paid hostedai orders
    hostedai_auto_provision.php       AcceptOrder — provisioning safety net
    hostedai_credit_widget.php        ClientAreaPage — injects wallet balance into every page
    hostedai_client_delete.php        PreDeleteClient — tears down the Hosted AI team
    hostedai_recipe_surcharge.php     InvoiceCreation — recipe % surcharge for subscription products

crons/
  hostedai_usage_cron.php    Pay-per-use billing: polls vendor usage, debits the wallet
  hostedai_cron.php          Monthly invoice generation + overdue suspension/termination

terminal-sidecar/
  ssh-websocket.js           Standalone Node.js WebSocket<->SSH bridge (not a WHMCS file)
```

A 4th piece of the terminal feature — the reverse-proxy rule forwarding `/ssh-ws` WebSocket upgrades to the sidecar on `127.0.0.1:3002` — lives outside this repo (server config) and is **not confirmed deployed** (see §9).

---

## 2. Core server module (`modules/servers/hostedai/hostedai.php`, `lib/Helper.php`)

`HOSTEDAI_MODULE_VERSION = '2.2.0'` (`hostedai.php:11`). `hostedai_MetaData()` (`:13-21`) declares `DisplayName: 'hosted·ai'`, `RequiresServer: true`.

### Auth / API transport

`Helper::__construct($params)` builds `baseUrl = "https://{hostname}/api/"` and reads the API key from `serverpassword`. If called with empty hostname/password (several hooks do this — see §6, §7), it falls back to querying `tblservers` for the first non-disabled `type='hostedai'` row and decrypts its password with WHMCS's own `decrypt()`.

Every call goes through `curlCall()`, sending `x-api-key`, logged via `logModuleCall('Hostedai', ...)` — **except** `getInstanceCredentials` and `createOneTimeLoginToken`, whose responses are redacted before logging (they carry live secrets). `CURLOPT_FOLLOWLOCATION` is explicitly `0` so the API key is never forwarded to a redirect target.

### Module Settings (`hostedai_ConfigOptions`, `hostedai.php:24-496`)

Resolves the right Hosted AI server via the product's Server Group, then populates live dropdowns from the API (each wrapped in try/catch, failures logged with HTTP code + truncated raw body): Pricing Policy, Resource Policy, Service Policy, Instance Type Policy, Image Policy, GPU Pool.

**Full configoption1–24 map** — this is the single most important table for anyone touching product config:

| # | Key | Purpose |
|---|-----|---------|
| 1 | `pricing_policy` | Pricing Policy dropdown |
| 2 | `resource_policy` | Resources Policy dropdown |
| 3 | `service_policy` | Service Policy dropdown |
| 4 | `instance_type_policy` | Instance Type Policy dropdown |
| 5 | `image_policy` | Image Policy dropdown |
| 6 | `color` | Team color (hex), 5 named options |
| 7 | `loginUrl` | Static fallback login URL |
| 8 | `suspentionDays` | **Unused/Reserved** — kept as a placeholder so renumbering doesn't scramble saved values on 9-24 |
| 9 | `usd_to_tnd_rate` | USD→TND rate for usage billing. Repurposed from a dead "No. of Termination Days" field — WHMCS caps server modules at 24 ConfigOptions, so a would-be 25th field could never actually save |
| 10 | `gpu_pool_id` | GPU pool to subscribe on provisioning |
| 11 | `vgpus` | vGPU count, default/min 1 |
| 12 | `gpu_instance_type` | Instance type UUID (Micro→4X-Large, 7 hardcoded UUIDs) |
| 13 | `gpu_storage_block` | Ephemeral storage block UUID (Block-10→Block-2000, 11 hardcoded UUIDs) |
| 14 | `gpu_service_id` | **Unused/Reserved** — real service_id comes from the recipe map (18) |
| 15 | `gpu_image_hash` | OS image hash |
| 16 | `gpu_region_id` | Region integer ID |
| 17 | `gpu_workspace_id` | Fallback workspace UUID if auto-detection from team fails |
| 18 | `recipe_map` | JSON: "GPU Environment" option name → Hosted AI service UUID |
| 19 | `usage_base_rate` | Flat DT/hour platform fee (default 0 — vendor cost already carries margin) |
| 20 | `usage_recipe_setup_fee_map` | JSON: recipe name → one-time TND setup fee (usage mode only) |
| 21 | `shared_storage_block_map` | JSON: "Shared Storage" option name → storage_block_id UUID |
| 22 | `billing_mode` | `usage` (cron deducts wallet) vs `subscription` (WHMCS invoice only) |
| 23 | `usage_recipe_percent_map` | JSON: recipe name → % surcharge (Fixed-Subscription only, see §7) |
| 24 | `client_choice_maps` | JSON `{accelerator_map, flavor_map, storage_map}` — client's priced option picks override pool/region/instance-type/storage |

**Design decision**: never delete/reorder a configoption slot — WHMCS numbers them by array position. Relabel unused slots "Unused/Reserved" and repurpose in place instead (8, 14 are such slots; 9 already repurposed this way).

`Helper::decodeAdminJsonMap()` (static) is required for every JSON-map field (18, 20, 21, 23, 24) — WHMCS's admin textarea HTML-encodes saved content and normalizes smart quotes/NBSP without decoding it back.

### `hostedai_TestConnection` (`hostedai.php:510-542`)

Calls `getPolicyItems('pricing-policy')`; success = HTTP 200. Powers the native "Test Connection" button on Setup → Servers.

> Minor bug: on failure it logs via `logModuleCall('openprovider_plesk_license', ...)` — a copy-paste leftover module name; everywhere else in the file uses `'hostedai'`.

### `hostedai_CreateAccount` (`hostedai.php:544-930`) — provisioning flow

1. **Team lookup/reuse** — one Hosted AI team per WHMCS **client**, not per service. `Helper::getClientTeamId()` reads a client-level custom field `hostedai_team_id`. If none: resolves `team_admin` role, builds team name `client-{id}-{name}`, calls `POST team` (policy IDs must be sent both top-level **and** bundled in a `general` object with `has_general_policies: true` — omitting the wrapper causes "invalid policy id" even though flat fields are silently accepted). If a team exists: `GET team/{id}` to re-extract the workspace. Team ID persisted into the client-level custom field (`ensureClientTeamIdField()` creates it on demand). Legacy per-service product custom field `team_id` is still read as fallback (`Helper::resolveTeamId()`) for services provisioned before this architecture change.
2. **Instance config resolution** — configoption10/11/12/13/15/16/17/18, with the client-choice override (configoption24) taking precedence when the client picked a priced "GPU Accelerator"/"Instance Flavor"/"Storage Size" option that resolves in its map.
3. **Recipe selection** — "GPU Environment" option → configoption18 JSON map → Hosted AI `service_id`.
4. **Pre-flight checks** (each fails loudly, never falls through to `'success'`): no team → fail; invalid GPU pool → fail with a verbose diagnostic dump; for usage-billing products, **wallet balance ≤ 0 blocks instance creation outright** (closes a gap where only the restart path was balance-gated).
5. **Instance creation** → `POST service/i/create-instance`, retried up to 3× with 2s sleep on non-200/201. Response body is the raw instance ID string, not JSON.
6. **Post-creation**: saves `pool_subscription_id`/`recipe`/`region_id` into `tblhosting.notes` (see Persistence below); overwrites `tblhosting.domain` with the instance ID; charges the one-time recipe setup fee (configoption20, usage mode only, idempotent ref `recipe_setup_{serviceId}`); optionally creates a shared volume (non-fatal on failure). **Instance-creation failure itself fails the whole function** and surfaces Hosted AI's real error — previously silently returned `'success'`, leaving an Active-looking WHMCS product with no real instance (fixed, commit `157f956`).

### `hostedai_SuspendAccount` / `UnsuspendAccount` / `TerminateAccount`

- Suspend: `PUT instance/{id}/stop` only — never touches the team (shared across the client's other services).
- Unsuspend: `POST team/{id}/unsuspend` first (covers team-level suspension), then `PUT instance/{id}/start`.
- Terminate: `DELETE instance/{id}` (200/204 both accepted; note cleared only on success, so failure stays retriable), deletes any shared volume (`DELETE shared-volumes/{id}`, integer id), clears the legacy `team_id` custom field, removes the `mod_hostdaiteam_details` row. **Team deletion is not handled here** — only on client deletion (§7, `hostedai_client_delete.php`).

### `hostedai_ChangePackage` → `Helper::changeHostedaiTeamPackage()`

Calls both `POST pricing-policy/{id}/assign-team` and `POST resource-policy/assign-team`; both must return 200.

### `hostedai_AdminServicesTabFields` and `hostedai_ClientArea`

Admin tab: instance ID/status (via `GET instances/unified/{id}`) always shown; if the team resolves, also suspend status, team members (`GET team/{id}/members`, HTML-escaped — rendered into an **admin** session, a higher-value injection target), and a resource-overview dashboard.

Client area (`templates/manage.tpl`) — see §9 for the terminal-specific parts. Every POST action (start/stop/restart/delete instance, create/delete shared volume) is gated on a **fresh** `tblhosting.domainstatus === 'Active'` read (not trusted from params) plus `check_token("WHMCS.default")` CSRF — closes a gap where a suspended/unpaid client could still reach instance actions, plus CSRF on every form (commit `b62c193`). Start/restart additionally blocked when wallet balance ≤ 0 for usage-mode services (commit `df933f8`/`24adb7d`). Deleting an instance also auto-terminates the WHMCS service via `localAPI('ModuleTerminate', ...)` — client-initiated deletion is treated as real cancellation, not a VM reset.

### Persistence pattern: `tblhosting.notes` as a mini key-value store

`pool_subscription_id`, `recipe`, `shared_volume_id`, `region_id` are each one `key:value` line inside the single `notes` text field, written/read via paired `save*()`/`get*FromNotes()` methods using regex find-and-replace-in-place. Not a dedicated table.

### Endpoints present on `Helper` but not wired into any `hostedai_*` entry point in `hostedai.php` itself

`generateBill`, `generateDetailedTeamBill`, `getWorkspaceBilling`, `getTeamSharedStorageBilling`, `getTeamGpuaasPoolBilling`, `getPoolMetrics`, `unsubscribeFromPool`/`subscribeToPool`, `getInstanceTypes`, `onboardUser`, `inviteTeamMembers`, `suspendHostedaiTeam`/`terminateHostedaiTeam` — these are used by the crons or other hooks/lib files (see below), not dead code, just not called from the main module file.

---

## 3. GPU Credits Wallet (`includes/hostedai_wallet.php`)

A credit pool **fully separate** from WHMCS's native `tblclients.credit` — pay-per-use hostedai services are charged from this wallet only; nothing else in WHMCS ever debits it. Client-facing branding is "GPU Credits" (renamed from "Hosted AI Wallet", commit `3e72e83`); internal code/table names still say `wallet`.

Tables, both lazily created via `hostedai_wallet_ensure_tables()` (`Capsule::schema()->hasTable()` check, create-if-missing — this codebase's standard migration pattern, no separate migration runner):

- `mod_hostedai_wallet` — `client_id` (PK), `balance` (decimal 12,4), `currency` (varchar 3, nullable — added this session, see §4), `updated_at`.
- `mod_hostedai_wallet_ledger` — `id`, `client_id`, `amount` (signed), `balance_after`, `type` (`topup`/`usage`/`adjustment`), `description`, `ref` (idempotency key), `created_at`. `ref` has a **unique index**, not just an app-level pre-check — commit `2958cbd` made this atomic at the DB level so two near-simultaneous calls with the same ref (duplicate payment webhook, overlapping cron run) can't both apply; the duplicate-key rejection is caught and treated as "already applied," not a failure.

Core functions:
- `hostedai_wallet_apply($clientId, $signedAmount, $type, $description, $ref)` — the only function that actually mutates balance, inside a locked transaction (`lockForUpdate()`).
- `hostedai_wallet_credit()` / `hostedai_wallet_debit()` — thin wrappers forcing sign.
- `hostedai_wallet_get_balance()`, `hostedai_wallet_get_history()` (supports per-service filtering via a notes-style text match on the description, since there's no `service_id` column on the ledger).
- `hostedai_wallet_get_currency()` — added this session, see §4.
- `hostedai_currency_convert_rate()` — added this session, see §4.

Top-up products live in a dedicated WHMCS Product Group named by `HOSTEDAI_WALLET_TOPUP_GROUP` (`'GPU Credits Top-Up'`, renamed from an earlier name per commit `bca23b7`). `includes/hooks/hostedai_wallet_topup.php` handles `AcceptOrder`/`InvoicePaid`/`InvoiceRefunded`/`InvoiceCancelled` for that group, gated strictly on invoice `status === 'Paid'` (restored/hardened in this engagement's prior session — a crediting loophole here was closed in commit `61954ad`, "point 4").

`includes/hooks/hostedai_credit_widget.php` (`ClientAreaPage`, fires on every clientarea.php view) injects `hostedaiWalletBalance`/`hostedaiWalletTopupUrl` for any theme template — but only for clients who own at least one non-cancelled hostedai service (since the balance getter always returns `0.0`, never `null`, this gate is required or every WHMCS client would see a "0.00 DT" banner).

**Known, already-fixed billing bug** (commit `cdbcfd0`): the usage cron used to debit Hosted AI's USD vendor cost directly as if it were TND (a $150 vendor cost emptied a 150 TND wallet as if it were $150). Fixed by converting via the admin-set `usd_to_tnd_rate` (configoption9) before debiting — see §5.

---

## 4. Multibrand wallet currency (built this session — `includes/hostedai_brand.php`, `includes/hooks/hostedai_brand_currency.php`, `modules/addons/hostedai_brand/`)

### Problem this solves

The business runs Multibrand (a separate, ionCube-encoded WHMCS addon — its brand/domain models are unreadable, confirmed via `file`/`head -c` showing `<?php //ICB0...` loader-check boilerplate, no public API) with (at minimum, in production) a local/Tunisia brand domain and an international brand domain. Multibrand itself is confirmed **purely domain-based and sticky** — no IP/GeoIP involved on its side. International clients were sometimes landing under the Tunisia brand incorrectly, and the wallet needs to know which currency to use per client: TND for Tunisia, whatever WHMCS's own multi-currency system assigned for everyone else.

### Design decisions (in order, and why)

1. **Rejected: GeoIP/MaxMind IP lookup at signup.** Fully built and tested in this engagement (MaxMind GeoLite2 + `MaxMind-DB-Reader-php`, confirmed correct against real Tunisian and US IPs) — then explicitly abandoned by the business owner: IP-based detection could disagree with Multibrand's own domain-based decision and create confusion, and was judged unnecessary complexity. **Do not reintroduce this.**
2. **Chosen: mirror Multibrand's domain signal independently**, rather than querying Multibrand's schema (which is encoded and unreadable anyway). Read `$_SERVER['HTTP_HOST']` directly in our own `ClientAdd` hook.
3. **Rejected: hardcoding the domain(s) in PHP.** Domains can change. The business explicitly asked for this to be a field they can edit themselves, not a code deploy or a raw SQL edit.
4. **Chosen: a tiny WHMCS Addon Module** (`modules/addons/hostedai_brand/hostedai_brand.php`) whose only job is to expose one admin-editable textarea field (`local_domains`, one domain per line) via WHMCS's native Setup → Addon Modules → Configure UI. Values persist to `tbladdonmodules` natively — no custom table, no custom admin page to build/maintain.

### How it works end to end

- **`includes/hostedai_brand.php`**:
  - `hostedai_brand_get_local_domains()` — reads `tbladdonmodules` where `module='hostedai_brand'`, `setting='local_domains'`, splits on newlines/commas, lowercases/trims, filters empty.
  - `hostedai_brand_is_local_domain($host)` — membership check. Anything not listed (including an empty host, or the addon not yet configured/activated) is treated as **international**, never local — a missing/stale setting can only under-apply TND, never wrongly force it.
  - `hostedai_brand_decide_currency($host, $clientId)` — local domain → `'TND'`; otherwise reads `tblclients.currency` → `tblcurrencies.code` for that client (falls back to `'USD'` only if totally unresolvable). This never re-decides EUR/USD/GBP — it just reads what WHMCS's own multi-currency system already assigned.

- **`includes/hooks/hostedai_brand_currency.php`** — `add_hook('ClientAdd', 1, ...)`. Fires once, at real signup (chosen over `CreateAccount`, which can be delayed/admin-triggered and has unreliable request context). Reads `$_SERVER['HTTP_HOST']`, decides the currency, and **creates the wallet row immediately** (`mod_hostedai_wallet`, balance 0, currency locked in) — so the currency is set before any top-up/usage ever touches the wallet. A client who somehow already has a wallet row is left untouched.

- **`modules/addons/hostedai_brand/hostedai_brand.php`** — the addon module itself: `hostedai_brand_config()` declares the `local_domains` textarea field; `_activate()`/`_deactivate()` are no-ops; `_output()` just prints a short pointer to the Configure tab.

### Wallet-side changes to support this

`includes/hostedai_wallet.php`:
- `currency` column added to `mod_hostedai_wallet` via the same lazy-migration pattern already used for the ledger's `ref` unique index (`hostedai_wallet_ensure_currency_column()`, checked once per process via a `static $checked` guard). Nullable — **every existing wallet row predates this feature and is implicitly TND**, so this is a zero-risk, zero-migration-step addition.
- `hostedai_wallet_get_currency($clientId)` — returns the stored currency, or `'TND'` if null/no row (preserves all current behavior for every client that existed before this feature).
- `hostedai_currency_convert_rate($fromCode, $toCode)` — converts using WHMCS's own `tblcurrencies.rate` (each currency's rate stored relative to the same WHMCS default currency, whatever that is), **not** the manual `usd_to_tnd_rate` config field, since TND is not itself a WHMCS currency and can't appear in `tblcurrencies` at all. Returns `null` (never a guessed rate) if either code isn't a registered WHMCS currency.

### Operational steps still required (not yet done as of this writing)

1. Upload the 6 new/changed files to preprod (see chat history for the exact list) and deploy to production when ready.
2. In WHMCS admin: Setup → Addon Modules → activate "Hosted AI Brand Currency", grant admin role access, open Configure, and enter the real local/Tunisia brand domain(s), one per line.
3. Preprod currently only has the Tunisia/local domain live — this validates the TND path end-to-end. The international path can't be fully exercised until preprod gets a second domain, or a very deliberate, explicitly-approved test is run on production (which already has both domains).

---

## 5. Pay-per-use billing cron (`crons/hostedai_usage_cron.php`)

Not a WHMCS hook — a standalone script meant for the server crontab (README suggests `*/5 * * * *` cadence based on its low-latency warning logic, though the exact crontab entry isn't in this repo). Guards itself against unauthenticated HTTP triggering: rejects any non-CLI request with HTTP 403 unless `HOSTEDAI_CRON_SECRET` is defined non-empty and matches `$_GET['key']` via `hash_equals` (constant-time, commit `48f4bdb`).

Per service, per run:
1. Skips Fixed-Subscription products entirely (billed via WHMCS's own recurring invoice + native overdue automation) — tracks hours for visibility only, never touches credit.
2. Computes the time window since `last_billed_at`; fetches `hours` + `vendorCost` (USD) from `Helper::getWindowUsage()` → `GET instance-billing/{id}/{start}/{end}/hourly?timezone=utc`. (Helper comment: the `GPU` resource's own `hour_consumption` field is always 0 on this API and must not be used for hours — the `Subscription Rate` resource's `hour_consumption` is used instead.)
3. **Currency-aware conversion (added this session)**:
   - Reads `hostedai_wallet_get_currency($service->userid)` once per service.
   - **TND wallets** (every wallet predating this session's feature, plus any new Tunisia-brand client): behavior is **byte-for-byte unchanged** — converts via `usd_to_tnd_rate` (configoption9); if that rate is ≤ 0, skips the window and retries next run rather than ever guessing or charging raw USD as TND; adds the flat platform rate (configoption19, entered directly in TND/hour).
   - **Non-TND wallets** (international clients): converts via `hostedai_currency_convert_rate('USD', $walletCurrency)` (WHMCS's own `tblcurrencies` rates); skips and retries if no rate resolves. **The flat platform rate (configoption19) is deliberately NOT applied here** — it was only ever defined as TND/hour, and there's no defined conversion for it into another currency yet. This is an open business decision, not a bug — see §10.
4. Charge = `vendorCost * conversionRate + platformRateCharge`, banked to 2dp (fractions-of-a-cent carried forward in `pending_charge`, never silently lost), debited via `hostedai_wallet_debit()` with an idempotent ref (`usage_{serviceId}_{startTs}_{endTs}`).
5. Low-credit warnings (5h / 1h thresholds) and auto-suspend-on-exhaustion (`domainstatus` → `Suspended`, `stopInstance()` called) — unit labels in logs/emails now read the actual wallet currency instead of a hardcoded "DT" (this session's change); the final aggregate log line no longer claims a single currency unit since a run can span multiple currencies.

---

## 6. Monthly billing sync cron (`crons/hostedai_cron.php`)

Also a standalone crontab script (README: `0 0 1 * * php .../crons/hostedai_cron.php`), same CLI/secret-key guard pattern. The bulk of its logic only runs on the 1st of the month (`date('d') == '01'`) unless a hardcoded `$debug_mode = false` is flipped for testing — explicit "PRODUCTION: always false" comment.

**Step A — per-team invoice generation**: iterates `mod_hostdaiteam_details` (populated only for One-Time billing-cycle services via `Helper::insert_teamDetail()`), calls `Helper::generateBill()`, and conditionally builds invoice line items from whichever of these the response contains: monthly base fee, per-workspace/per-instance resource billing, GPUaaS pool billing, PCI-device billing, team-metrics billing — plus (always, regardless of `generateBill`'s own success) shared-storage billing and an "enhanced" GPUaaS pool billing call. Creates one consolidated invoice via `Helper::createInvoice()` if `$totalWithoutTax > 0`. Separately, also checks for and creates a **second, independent** GPUaaS pool-*metrics* invoice (dedup-keyed by month/year/pool-id against existing invoice descriptions, so re-running the cron the same month doesn't double-invoice).

**Step B — overdue suspension/termination**: guarded by `Capsule::schema()->hasTable('mod_hostdaiteam_details')` (that table may not exist at all on an install where no One-Time service was ever created — an unguarded query would otherwise fatal the *entire* cron, including Step A). For each team-detail row with an unpaid invoice, computes days overdue against `$suspend_days`/`$terminate_days` read from the product.

> **Open issue, not yet fixed** (flagged by this audit, see §10): this read is `$suspend_days = $product->configoption8` / `$terminate_days = $product->configoption9`. Per the *current* configoption map (§2), **configoption8 is "Unused/Reserved" and configoption9 is the USD→TND exchange rate**, not day thresholds. This looks like stale code from before configoption9 was repurposed — it's almost certainly reading the exchange rate as a day-count and an always-empty field as the other threshold, meaning this suspension/termination logic likely never fires as intended. Needs a decision: either give it its own real configoption slot (if one is free) or rework how overdue One-Time-billing services get suspended/terminated.

---

## 7. Other hooks

| File | Hook point | Purpose |
|---|---|---|
| `hostedai_auto_accept_on_payment.php` | `InvoicePaid` | WHMCS doesn't auto-accept orders paid via a manual/offline method. If a Paid invoice's order is still Pending **and** contains a hostedai product, calls `localAPI('AcceptOrder', ['autosetup'=>true, 'sendemail'=>true])`. Non-hostedai orders untouched. |
| `hostedai_auto_provision.php` | `AcceptOrder` | Safety net for hostedai products missing the per-product "Auto Setup" admin checkbox. Re-checks `domainstatus === 'Pending'` first, so it's a no-op if WHMCS's own Auto Setup already provisioned it (naturally idempotent). Calls `localAPI('ModuleCreate', ...)`. |
| `hostedai_client_delete.php` | `PreDeleteClient` | The **only** place a Hosted AI team is actually torn down (service suspend/terminate deliberately never deletes the team — it lives as long as the client exists in WHMCS). Looks up the client's `hostedai_team_id` custom field and calls `terminateHostedaiTeam()` → `DELETE team/{id}`. |
| `hostedai_recipe_surcharge.php` | `InvoiceCreation` | Fixed-Subscription-only. A paid GPU "recipe" (e.g. vLLM/Ollama) can't be a flat WHMCS Configurable Option price because the same recipe must be a *percentage* of different products' different recurring amounts. Keeps the recipe option priced at $0 in WHMCS and instead inserts its own invoice line item (`product.amount * configoption23-percent`), recomputed fresh at every invoice generation so it tracks renewals/price changes. Resolves which recipe a service has from `tblhosting.notes` first, falling back to a direct Configurable-Option-selection query for a brand-new order's first invoice (which fires *before* `CreateAccount` has written the notes tag). Mutates the invoice's subtotal/tax/total via raw SQL increments after inserting the line. |
| `hostedai_wallet_topup.php` | `AcceptOrder`/`InvoicePaid`/`InvoiceRefunded`/`InvoiceCancelled` | Credits/claws back wallet balance for top-up-group products. Strictly gated on invoice `status === 'Paid'`. |
| `hostedai_brand_currency.php` | `ClientAdd` | See §4. |

---

## 8. Browser SSH Terminal

Three pieces (per the sidecar's own README and commit `29b24d7`), plus one piece not in this repo:

### Piece 1 — `terminal-sidecar/ssh-websocket.js` (standalone Node.js process)

Required env: `TERMINAL_JWT_SECRET`, `HOSTEDAI_API_HOSTNAME`, `HOSTEDAI_API_TOKEN`, `ALLOWED_ORIGIN`, `WHMCS_AJAX_URL`; optional `SSH_WS_PORT` (default 3002), `MAX_TOTAL_SESSIONS` (default 50), `MAX_SESSIONS_PER_SERVICE` (default 2). Missing any required var aborts startup.

Security hardening (commit `1d512aa`):
- **Replay protection** — a `Map<jti, exp>` rejects any token whose `jti` has already been used; a 60s sweep only removes entries whose `exp` has actually passed (fixes a prior design where a blind periodic clear created a window for replaying a token used just before the sweep).
- **Origin check** — `req.headers.origin` must exactly equal `ALLOWED_ORIGIN`, checked before the token is even parsed.
- **JWT verification** — `HS256` only; payload must include `jti`, `exp`, `instanceId`, `serviceId`.
- **Session limits** — global cap (`MAX_TOTAL_SESSIONS`) and per-service cap (`MAX_SESSIONS_PER_SERVICE`), tracked in-memory, released on close/end.
- **Suspension enforcement** — polls `WHMCS_AJAX_URL` (`action=check_service_status`) every 30s with a shared secret; ends the session if the service is no longer Active. A network failure talking to WHMCS defaults to "session survives" — intentional, so a transient WHMCS hiccup doesn't kill a good session.
- **Credentials** — fetched directly from Hosted AI's API using the instance ID carried in the JWT; the plaintext SSH password lives only in this process's memory for the session, never embedded in the token (commit `150a9ed`).
- **Private/reserved-IP guard** — refuses to connect to RFC1918/loopback/link-local ranges (IPv4 and IPv6), DNS failure fails closed. Defense-in-depth in case a forged token ever named an arbitrary instance.
- **SSH connection** — `ssh2` client, no host-key verification (instances get a new IP each provision — fingerprint is logged, not verified), 20s ready timeout, 15s SSH keepalive, plus a separate 20s WebSocket-level ping to stop a reverse proxy from timing out an idle tab.
- Top-level `uncaughtException` handler keeps the sidecar alive across a single bad session.

The sidecar's own `README.md` is stale (written for piece 1/3 only) and still lists two unresolved TODOs: the deployment method, and **the reverse-proxy rule forwarding `/ssh-ws` to port 3002** — not confirmed resolved anywhere in this repo.

### Piece 2 — `modules/servers/hostedai/lib/ajax.php` (PHP endpoint)

Three actions:

- **`generate_otl`** — mints a Hosted AI one-time-login URL. Client identity comes **only** from `$_SESSION['uid']`, never a client-supplied email (fixed in commit `ded6965`). Verifies the session's email actually belongs to the Hosted AI team before minting (commit `0b474c3`) — closes a real gap: Hosted AI's `create-otl` endpoint has no WHMCS-session concept and will mint a login for any email, and since a WHMCS client can self-edit their own email, without this check they could set it to someone else's Hosted AI email and get a login link for that account. Every failure path still returns a static `fallback_url`.
- **`generate_terminal_token`** — mints the JWT the sidecar verifies. Confirms service ownership + `domainstatus === 'Active'` + the product being `servertype === 'hostedai'`, confirms credentials exist (without embedding them), then signs a 2-minute-lifetime JWT (`jti`, `exp`, `instanceId`, `serviceId` only — explicitly never anything more, since a JWT payload is trivially recoverable and this token also rides in the WS URL, visible in reverse-proxy access logs). Uses `check_token()`-style same-origin verification via Origin/Referer instead of WHMCS's native CSRF token, because this script bootstraps WHMCS manually (not through `clientarea.php`'s full front controller) and testing showed the native CSRF check fails even for legitimate same-browser requests here.
- **`check_service_status`** — server-to-server only (the sidecar calling back), authenticated by a shared secret compared with `hash_equals`.

The JWT secret (`HOSTEDAI_TERMINAL_JWT_SECRET`) is `require`d from a file **outside the webroot** (`private/hostedai-secrets.php`, e.g. Plesk's per-domain private folder) — not a module constant (commit `8d20d01`).

### Piece 3 — `modules/servers/hostedai/lib/terminal.php` (the terminal page)

Opens in a new tab (commit `885fb44`, previously an in-page modal). Loads `xterm.js` + `xterm-addon-fit` from jsDelivr with SRI hashes (fixed a cdnjs 404, commit `a69303b`). Has a dark/light theme toggle and a virtual keyboard row for mobile/awkward-keyboard situations (commit `fd601d7`). Requests a terminal token from `ajax.php`, opens `wss://{host}/ssh-ws?token=...`, and bridges xterm input/output over that socket. A real connection error now surfaces its actual message instead of being overwritten by a generic "Disconnected" (commit `53379f0`).

The file's own comment is explicit that its page-load ownership check is **not** the real security boundary — the actual gate is `ajax.php`'s `generate_terminal_token` action.

### Client dashboard (`templates/manage.tpl`)

Renders, top to bottom: a blocked-action banner, Resource Overview cards, a (currently dead, see §10) Login button, the GPU Credits banner + ledger, Team Members, GPU Pool / instance list, Instance Details, Current Month Cost, SSH Access (host/port/user/password with show/hide + copy buttons, SSH one-liner, **Terminal button** — only rendered if credentials exist), Recent Logs, and Manage Instance / Manage Shared Volume action forms (CSRF-protected, status-gated, confirm-guarded delete).

---

## 9. Security measures summary (cross-cutting, collected from commit history)

- CSRF protection on every client-area POST action (`check_token`).
- Every service action re-checks `domainstatus` fresh from the DB rather than trusting request params.
- Wallet balance gates both instance creation and start/restart for usage-billing services.
- Terminal JWTs are short-lived (2 min), single-use (replay-protected), carry no secrets, and are scoped to one instance.
- Terminal sidecar enforces Origin checking, session caps, and private-IP connection refusal.
- OTL login verifies the requesting WHMCS session's email against actual Hosted AI team membership, not a client-supplied value.
- Credentials (SSH password, OTL URLs) are redacted before being written to WHMCS's Module Log.
- Both standalone crons refuse unauthenticated HTTP triggering (CLI-only by default, or a constant-time-compared secret key).
- All curl redirects disabled so the API key is never forwarded to a third party.

---

## 10. Open issues / known gaps

1. **International usage billing has no defined platform-margin rate.** The cron's flat per-hour platform fee (configoption19) was only ever entered as TND/hour; non-TND wallets currently get vendor-cost-only billing with margin explicitly skipped (logged plainly, not silently wrong) until a business decision is made on how to express/convert that margin per currency.
2. **`hostedai_cron.php`'s overdue suspend/terminate thresholds likely read the wrong config fields.** `configoption8`/`configoption9` are read as day-count thresholds, but the current config map defines 8 as Unused/Reserved and 9 as the USD→TND exchange rate (repurposed after this suspend/terminate code was written). Needs a fix — either a fresh configoption slot or a redesign of how One-Time-billing overdue handling gets its thresholds.
3. **The "Login" button in `manage.tpl` is dead.** It's gated on `$loginURL`, computed from `configoption7` in one place in `hostedai.php`, but the actual template-variables array returned to Smarty hardcodes `'loginURL' => ''` — the computed value is never passed through, so `{if $loginURL}` is always false.
4. **The verified-OTL flow (`generate_otl` in `ajax.php`) is built but unreachable from the UI.** `assets/js/custom.js` wires `generateOTLAndLogin()` to any element with class `otl-login-btn`, but no such element exists anywhere in the module's templates — the security work in commit `0b474c3` currently has no caller.
5. **The reverse-proxy rule for `/ssh-ws` → the sidecar (port 3002) is not confirmed deployed.** It's outside this repo and the sidecar's own README still lists it as an open TODO from piece 1.
6. **`terminal-sidecar/README.md` is stale** — written for piece 1/3 only; doesn't reflect the full env-var list or the security hardening added since.
7. **Brand-currency feature deployment is incomplete** (see §4): addon module not yet activated on preprod/production, domain list not yet populated, international path not yet fully testable until preprod gets a second brand domain.
8. **Monthly subscription products' billing cycle** (One Time vs Monthly) — a known data-entry issue on currently-deployed products, being corrected by the admin directly in WHMCS, not a code issue.

---

## 11. Deployment requirements (per README, still accurate)

- WHMCS 8.x+, PHP 7.4+
- Hosted AI platform account + API key
- At least one GPU pool available in the configured region
- Server crontab entries for both `crons/hostedai_cron.php` (monthly, 1st of month) and `crons/hostedai_usage_cron.php` (frequent, for usage-mode billing — exact interval not specified in-repo, inferred as every few minutes from the 5h/1h warning granularity)
- For the browser terminal: the Node sidecar running and reachable, `private/hostedai-secrets.php` present outside the webroot with `HOSTEDAI_TERMINAL_JWT_SECRET` defined, and the (currently unconfirmed) reverse-proxy WebSocket rule
