<p align="center">
  <img src="docs/banner.svg" alt="UISP User Manager Sync: sync PPPoE accounts from UISP CRM into MikroTik RouterOS v7 User Manager" width="100%">
</p>

<p align="center">
  <a href="src/manifest.json"><img alt="Version" src="https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FKintoyyy%2Fuisp-crm-userman-plugin%2Fmain%2Fsrc%2Fmanifest.json&query=%24.information.version&label=version&color=0ea5e9"></a>
  <a href="LICENSE"><img alt="License: GPL-2.0" src="https://img.shields.io/github/license/Kintoyyy/uisp-crm-userman-plugin?color=blue"></a>
  <img alt="UISP CRM plugin" src="https://img.shields.io/badge/UISP-CRM%20plugin-0095da">
  <img alt="MikroTik RouterOS v7" src="https://img.shields.io/badge/RouterOS-v7%20User%20Manager-293239">
  <img alt="No dependencies" src="https://img.shields.io/badge/dependencies-none-22c55e">
</p>

<p align="center">
  <a href="#features">Features</a> ·
  <a href="#how-it-works">How it works</a> ·
  <a href="#installation">Installation</a> ·
  <a href="#configuration">Configuration</a> ·
  <a href="#troubleshooting">Troubleshooting</a> ·
  <a href="#contributing">Contributing</a>
</p>

**UISP User Manager Sync** is an open-source UISP CRM plugin that provisions PPPoE accounts from CRM services into **MikroTik RouterOS v7 User Manager**, across one or many routers. Set a PPPoE username and password on a CRM service, and the plugin creates the User Manager user in the group for that service plan. It keeps the user in step when the service is suspended, paused, ended or changed, and tags the client in CRM with the result.

It runs entirely inside UISP: no extra server, no database, no dependencies.

## Features

**Provisioning**
- Creates, updates, disables and removes User Manager users from CRM service custom attributes (`pppoe-username` / `pppoe-password` by default).
- Maps each CRM service plan to a User Manager group: same name by default, or any group through per-plan **bindings**.
- Lifecycle rules for suspended, paused and ended services: switch to an `expired` group, disable, remove or keep, with an optional grace period for overdue invoices.
- Only touches users it created or adopted; pre-existing users and other systems' users are left alone.

**Multiple routers**
- Each router has a role: **Main** (syncs from CRM), **Mirror** (copies the main router's groups, bindings and accounts) or **Read-only**.
- **Automatic failover:** when the main router is down, the first mirror that answers takes over as acting main until the main is back.
- **Several CRMs, one User Manager:** each plugin stamps its users with its own branch ID and never touches another branch's users.
- Four connection protocols per router: REST over HTTPS or HTTP, and the native API with or without TLS.

**CRM integration**
- **Real-time sync** through a UISP webhook, plus a scheduled full sync as a safety net.
- **Status tags** on each client (`UM: synced`, `UM: missing creds`, `UM: error`, `UM: no active service`), with a configurable prefix and colors.
- **Client widgets** on the client and service pages: PPPoE accounts, credential edits, sync now, and lifecycle overrides (keep active or force expired).

**Operations**
- Admin UI under **Network → MikroTik routers**: overview, routers, a PPPoE/RADIUS session monitor, managed users, dry-run preview, logs and settings.
- **Doctor:** health and sanity checks (CRM key, status tags, attributes, groups per router, branch conflicts, webhook queue) with one-click fixes.
- **Test** checks each router step by step (ping, API port, User Manager login) and suggests a fix when a step fails.
- **Dry-run mode**, live router inspection, configuration export/import, and migration from [uisp-bridge](https://github.com/Kintoyyy/uisp-bridge).
- Built not to slow UISP down: webhooks only queue work and return at once, and slow or unreachable routers are time-limited.

## How it works

```mermaid
flowchart LR
    CRM["UISP CRM<br/>services · plans · clients"] -- "webhook (real time)<br/>+ scheduled full sync" --> P["UISP User Manager Sync<br/>(this plugin)"]
    P -- "users & groups" --> M["Main router<br/>User Manager"]
    M -. "mirror copies<br/>groups and accounts" .-> R["Mirror router<br/>User Manager"]
    P -- "status tags" --> CRM
    C(("PPPoE clients")) --> M
    C --> R
```

1. A service changes in CRM. The webhook queues it, and the plugin syncs just that service to every router. The scheduled run does a full sync of everything.
2. The **main** router is synced from CRM. Each **mirror** then copies the main router: its User Manager groups and this CRM's accounts, passwords included.
3. If the main router cannot be reached, the first mirror that answers syncs from CRM instead and the other mirrors copy it. This is logged as `[FAILOVER]`.
4. The client's CRM status tag follows the main router, or the mirror standing in for it. A mirror that fails never marks a client as an error.

## Requirements

- UISP with CRM, and permission to install plugins (**System → Plugins**).
- MikroTik **RouterOS v7** with the **User Manager** package, reachable from the UISP server over REST or the RouterOS API.
- Two **service** custom attributes in CRM for the PPPoE username and password (names are configurable).
- On each main router, a User Manager group for every service plan in use (or a binding to an existing group).

## Installation

1. Download [`uisp-crm-userman-plugin.zip`](uisp-crm-userman-plugin.zip) from this repository, or build it yourself (see [Development](#development)).
2. In UISP CRM, open **System → Plugins**, upload the ZIP and enable the plugin.
3. Set the **Execution period**. Use **15 minutes** once the webhook is set up (step 6); without the webhook, use **5 minutes**.
4. Open **Network → MikroTik routers** and click **Add Router**. The form generates a strong API password and the RouterOS commands that create a minimal API user, limited to the UISP server's address.
5. Click **Test** on the router, then **Sync All Routers** (or try **Dry-Run Preview** first).
6. For real-time sync, copy the webhook URL from **Settings → Real-Time Auto-Sync** into **System → Webhooks → Endpoints** in UISP, with the `service.*` events (or *Any event*).
7. Open **Settings → Doctor** and run it to confirm everything is green.

## Configuration

### Router protocols and permissions

| Protocol | RouterOS service | Default port | Router user policies |
| --- | --- | --- | --- |
| REST over HTTPS (recommended) | `www-ssl` | 443 | `read`, `write`, `rest-api` |
| REST over HTTP (trusted networks only) | `www` | 80 | `read`, `write`, `rest-api` |
| Native API | `api` | 8728 | `read`, `write`, `api` |
| Native API over TLS | `api-ssl` | 8729 | `read`, `write`, `api` |

A main router that mirrors copy from also needs the `sensitive` policy, so the plugin can read User Manager passwords. Keep TLS verification on when the router has a trusted certificate.

### Router roles

| Role | What it does |
| --- | --- |
| **Main** | Syncs from CRM. Its plan groups must exist (or be bound). Plan bindings are edited here. |
| **Mirror** | Copies the main router: groups (missing ones created, changed ones updated), plan bindings and this CRM's accounts. Takes over as acting main while every main is down. |
| **Read-only** | Never changed: skipped by syncs and cannot receive pushes. |

### Plan bindings

By default a plan named `Residential 50` goes to the User Manager group `Residential 50`. Use **Routers → Bindings** on the main router to map a plan to a different group, and to see which plans have no group yet. A **plan allowlist** per router limits which plans a router receives.

### Service lifecycle

| CRM service state | Default action | Options |
| --- | --- | --- |
| Active | Create or update the user in the plan's group | |
| Suspended | Move the user to the `expired` group | switch group, disable, remove, keep |
| Paused | Disable the user | switch group, disable, remove, keep |
| Ended or deleted | Remove the user | switch group, disable, remove, keep |

An **overdue grace period** (default 5 days) and an option to expire active services with overdue invoices are in **Settings**. Per-service overrides (keep active, or force expired, optionally until a date) are set from the client widget.

### CRM status tags

Each client gets one status tag: `UM: synced`, `UM: missing creds`, `UM: error` or `UM: no active service`. The plugin only touches its own tags, so your other tags are kept. Prefix and colors are configurable. **Fix Tags** (next to Sync All Routers) re-tags every client from the main router's current state without changing any router.

### Several CRMs on one User Manager

Give each CRM's plugin its own **Branch / Instance ID** in Settings. Users are stamped `uisp-crm-userman-plugin:<branch>`, and each plugin only manages its own. When you change the Branch ID, the old ID is remembered and its users are re-stamped on the next sync. If the Doctor lists a branch from an ID this CRM used before, its **Fix** claims it.

### Data and settings

Everything lives in the plugin's `data/` folder: routers (`routers.json`), settings (`settings.json`), tracked users (`managed.json`) and the log (`plugin.log`). Settings are kept in `settings.json` because UISP may rewrite `config.json`. Use **Settings → Backup, Export & Import** to move a configuration between servers.

## Troubleshooting

Start with **Settings → Doctor**: it checks the CRM key, status tags, attributes, groups on each router, branch conflicts and the webhook queue, and offers a **Fix** where it can.

| Symptom | Likely cause and fix |
| --- | --- |
| `RouterOS API closed the connection during login` | The router refuses this client. Check `/ip service print detail`: the `available-from` list must include the UISP server's IP, and the port must match the service (8728 `api`, 8729 `api-ssl`). |
| `port … unreachable (Connection refused)` | The service is disabled or on another port: `/ip service enable api` (or `www-ssl`), or check the NAT rule. |
| `User Manager group "…" does not exist` | Create the group on the main router or bind the plan in **Bindings**. Mirrors copy groups from the main on the next sync. |
| `Owned by another UISP branch ("…")` | The username already belongs to another CRM sharing this User Manager. Change the PPPoE username in one CRM, or claim the branch in the Doctor if this CRM used that ID before. |
| `Backup mirroring needs … sensitive policy` | Add the `sensitive` policy to the main router's API user group. |
| `CRM status tags failed: … HTTP 401` | The CRM refused the plugin app key; the log line includes the CRM's own reason. Try disabling and re-enabling the plugin in **System → Plugins**, then run the Doctor. One failing client does not stop the others from being tagged. |
| The client widget shows "This content is blocked" | Check the Doctor's **Widget address** row: open the CRM at the same address UISP uses for its public URL. |

Each router's **Test** button and the router list also show a "Possible fix" line under router errors.

## Development

```text
.
├── src/                  # the plugin payload (root of the ZIP)
│   ├── manifest.json     # UISP plugin manifest (name, version, widgets)
│   ├── main.php          # sync engine, also run by UISP on the schedule
│   ├── public.php        # admin UI, client widgets and webhook endpoint
│   ├── routeros_api.php  # RouterOS native API client
│   ├── views/            # admin and widget pages
│   └── data/             # default config shipped in the ZIP
├── docs/banner.svg
└── build.ps1             # builds uisp-crm-userman-plugin.zip from src/
```

Build the installable ZIP on Windows PowerShell:

```powershell
./build.ps1
```

The code is plain PHP with `declare(strict_types=1)` and no Composer dependencies. Please lint every file you touch (`php -l`) and try changes with **Dry-Run Preview** against a lab router before syncing live.

## Contributing

Issues and pull requests are welcome.

- **Bugs:** include the plugin version, RouterOS version, protocol, and the relevant lines from **Logs** or the Doctor. Remove passwords, app keys and webhook tokens first.
- **Pull requests:** keep them focused, describe how you tested them, and bump `version` in `src/manifest.json` for user-facing changes.
- **Security issues:** please report them privately to the maintainer, [Kintoyyy](https://github.com/Kintoyyy), rather than in a public issue.

## License and credits

Licensed under the [GNU General Public License v2.0](LICENSE). The sync logic is adapted from [uisp-bridge](https://github.com/Kintoyyy/uisp-bridge), which is also GPL-2.0.

This is a community project. It is not affiliated with or endorsed by Ubiquiti Inc. or MikroTik; UISP and RouterOS are trademarks of their respective owners.
