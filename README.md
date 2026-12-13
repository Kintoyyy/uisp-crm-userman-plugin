# UISP CRM → MikroTik User Manager

A small native UISP CRM plugin that provisions PPPoE accounts from CRM services into RouterOS v7 User Manager across multiple routers.

The sync logic is adapted from [uisp-bridge](https://github.com/Kintoyyy/uisp-bridge) and keeps only the requested PPPoE user/group-sync flow. This derivative keeps the bridge's GPL-2.0 license.

## Sync flow

- Reads the service custom attributes `pppoe-username` and `pppoe-password`.
- Uses the exact CRM service plan name as the User Manager group. That group must already exist on every router receiving the user; the plugin never creates or modifies groups.
- Adds and updates active users. Suspended CRM services keep their user but set `disabled=yes`.
- Removes users for ended services only when this plugin previously created and tracked that user.
- Skips duplicate usernames, incomplete credentials, missing groups, and pre-existing User Manager users that this plugin does not own.
- Adds one bridge-style status tag to each relevant CRM client: `UM: synced`, `UM: missing creds`, `UM: error`, or `UM: no active service`. Other CRM tags are preserved.
- Runs manually or on the interval configured by UISP CRM.

## Router manager & UI

The UISP plugin **Settings** form contains the CRM username and password attribute names, while the full admin interface lives on **Network → MikroTik routers** with an auto Light/Dark theme (plus a manual Auto/Light/Dark toggle) and six tabbed views:

- **Overview** — KPI summary cards (routers, tracked accounts, sync safety mode, recent status), a **Sync All Routers** action, router health table, and recent log preview.
- **Routers** — Searchable router table with notes/location, optional per-router **Allowed CRM Service Plans** filtering, Test, Pause/Resume, Push, **Bindings** (checks CRM plans against router groups and allowlist), Edit, Delete, source IP/CIDR detection, and copyable RouterOS setup commands. Deleting a router only removes it from the plugin and leaves router-side accounts unchanged.
- **Managed Users** — Browse and filter plugin-tracked accounts across routers, plus an on-demand **Live Router User Manager Inspection** view.
- **Dry-Run Preview** — Simulate a sync against all eligible routers or a single router to inspect planned creates, updates, removals, and skips before applying changes live.
- **Logs** — Searchable, level-filtered viewer for `data/plugin.log` with download and clear actions.
- **Settings** — In-app global settings for CRM attribute keys, CRM status tagging (enable/disable, custom tag prefix, and tag colors with live preview), global **Dry-Run Mode**, suspended-service disabling toggle, HTTP timeout, and max retained log lines.

Each router has one **Role**. A **Main** router syncs from CRM; its plan groups must already exist. A **Mirror** copies the main router: its User Manager groups (missing ones created, changed ones updated) and this CRM's accounts. When the main router is down, the first mirror that answers takes over as acting main for that sync: it syncs from CRM, other mirrors copy it, and CRM status tags follow it (logged as `[FAILOVER]`). The main takes over again once it is back. A mirror that fails never marks a client as an error. **Read-only** routers are skipped by scheduled sync and cannot receive manual pushes.

Several UISP CRMs can share one User Manager: each plugin stamps its users with its own **Branch / Instance ID** and never touches users stamped by another branch. When you change the Branch ID, the old ID is remembered, so users stamped with it stay this CRM's and are re-stamped on the next sync. If users from an earlier ID were never remembered, Settings → Doctor lists the branch and its **Fix** claims it; only do that for an ID this CRM really used.

**Fix Tags** (next to Sync All Routers) re-tags every client in CRM from the main router's current state without changing any router. **Test** pings the router, checks the API port, then logs in to User Manager, and shows a likely fix when a step fails (for example the `/ip service` "available-from" list when the router drops the API connection).

User Manager mirroring requires the main router's API account to have the RouterOS `sensitive` policy so the plugin can read managed passwords. Keep that account limited to the RouterOS permissions needed for this plugin.

The plugin uses UISP's generated plugin app key to read CRM data and write only its status tags. Per router, you can choose from four MikroTik RouterOS v7 connection protocols:

- **HTTPS REST (`www-ssl`, port 443)** — recommended when TLS is enabled; requires `read`, `write`, `rest-api` policies.
- **HTTP REST (`www`, port 80)** — plain HTTP `/rest` API for trusted management networks; requires `read`, `write`, `rest-api` policies.
- **RouterOS Native API (`api`, port 8728)** — binary RouterOS API protocol; requires `read`, `write`, `api` policies.
- **RouterOS Native API-SSL (`api-ssl`, port 8729)** — binary RouterOS API over TLS; requires `read`, `write`, `api` policies.

Keep TLS verification enabled when using `www-ssl` or `api-ssl` with a trusted certificate.

## Install

1. Run `build.ps1` from this repository to create `uisp-crm-userman-plugin.zip`.
2. In UISP CRM, open **System → Plugins**, upload the ZIP, then open **Network → MikroTik routers** to add a router.
3. Create User Manager groups whose names exactly match the CRM service plan names.
4. The router form generates a strong API password automatically. Enter the router host to detect the plugin's source IP/subnet, then expand **Minimal RouterOS REST API user** for commands prefilled with the username, password, port, and detected address. If UISP is behind NAT, replace the detected address with the egress address the router sees. Use the optional `sensitive` policy only when backup routers mirror users from the main router.
5. Test the router connection, then run once manually and review the plugin log. Set the desired schedule in the plugin settings.

The router form automatically adapts the minimal RouterOS CLI setup commands to the selected protocol (`www-ssl`, `www`, `api`, or `api-ssl`). Router settings are stored with the plugin's data; the page checks the UISP admin session and requires plugin edit permission.

## Source

`src/` is the installable UISP plugin payload. `manifest.json` and `main.php` are placed at the root of the generated ZIP, as required by UISP.
