# App Clusters — Icinga Web 2 Module

An Icinga Web 2 plugin built **natively on `icinga-php-library` (IPL)** and **Icinga DB** that automatically clusters monitored servers sharing the same string in their `host.vars.appid` list (or single string).

When a server carries multiple App IDs (for example `vars.appid = [ "billing-api", "checkout-web", "shared-postgres" ]`), **App Clusters** automatically places it in every matching cluster, badges its sibling App IDs, and visualizes cross-cluster host overlaps in an interactive **Cluster Relationship Map**.

---

## Features

- **100% Native `icinga-php-library` (IPL)**: Built directly on `ipl\Web\Compat\CompatController`, `ipl\Html` widgets (`BaseHtmlElement`, `HtmlElement`), `ipl\Web\Widget` (`Icon`, `Link`, `EmptyState`), `ipl\Sql\Select`, and Icinga DB ORM (`Host`, `Service`, `VolatileStateResults`) — zero Composer dependencies and zero Node/npm build tools required.
- **Automatic List & Scalar Clustering**: Reads `host.vars.appid` (or any configured host custom variable) directly from Icinga DB's `host_customvar` + `customvar_flat` tables, supporting Icinga 2 arrays (`appid[0]`, `appid[1]`, …) and scalar strings (`appid`).
- **Cluster Overview (`App Clusters → Cluster Overview`)**:
  - Live clickable KPI bar (Total Clusters, Critical, Warning, Healthy, Multi-App Hosts, Clustered/Unclustered Hosts).
  - Search by App ID or hostname, filter by status or multi-app overlap, sort by severity, name, host count, or shared host overlap, and paginate large cluster lists.
  - Low-memory Cluster Summary Cards with proportional host health bars, host state breakdowns, service state pills, clickable `Shares hosts with` chips, and direct **Drill down**, **Problems**, and **Map** buttons (without loading individual hosts on the overview).
- **Native Split-Column Cluster Detail Drilldown (`appclusters/cluster?id=<appid>`)**:
  - Opens in Icinga Web 2's secondary detail column with SQL-scoped, searchable, paginated member hosts, inline problem services, connected clusters, sibling App ID jump pills, and one-click drilldown into `icingadb/hosts`, `icingadb/host`, `icingadb/services`, and `icingadb/service`.
- **Interactive Cluster Relationship Map (`App Clusters → Cluster Map`)**:
  - Lightweight SVG canvas showing cluster summaries and curved cross-cluster links weighted by shared multi-app hosts.
  - Click any cluster or link to lazily fetch its paginated hosts in the slide-out Inspector drawer (`/appclusters/data/cluster` & `/appclusters/data/link`), pan/zoom/fit, search/jump, toggle `Problems Only` or `Linked Only`, and auto-refresh lightweight summaries in the background via `/appclusters/data`.
- **Automatic Dark Mode & Light Mode**: Uses Icinga Web 2's built-in LESS theme variables (`@body-bg-color`, `@gray-lightest`, `@text-color`, `@icinga-blue`, `@color-*`) so Dark Mode, Light Mode, High Contrast, and custom themes work natively.
- **Native Icinga Web 2 Access Control & Configuration**:
  - Permissions: `appclusters/view`, `appclusters/config`.
  - Role Restriction: `appclusters/filter/appids` (comma-separated `*` wildcard patterns), stacked on top of Icinga DB's `Auth::applyRestrictions()`.
  - Configurable under **Configuration → Modules → appclusters → Configuration**.

---

## Documentation

Complete administration and troubleshooting guides (also viewable inside Icinga Web 2's built-in **Documentation** module):

- [01 — About & Status Legend](doc/01-About.md)
- [02 — Installation (Linux Production)](doc/02-Installation.md)
- [03 — Configuration & Icinga 2 Host Variables](doc/03-Configuration.md)
- [04 — Access Rights & Role Restrictions](doc/04-Access-Rights.md)
- [05 — Troubleshooting & Performance](doc/05-Troubleshooting.md)

---

## Security

This module is built with defense-in-depth for multi-tenant Icinga Web 2 deployments:

- **Fail-Closed Authorization & Object Restrictions**: Enforces `appclusters/view`, `appclusters/config` (or `config/modules`), fail-closed per-role `appclusters/filter/appids` evaluation (with `404 Not Found` on unauthorized direct detail lookups and zero out-of-scope count leakage), and `Icinga\Module\Icingadb\Common\Auth::applyRestrictions()` on both `Host` and `Service` queries.
- **Zero SQL Injection**: All database queries use parameterized `ipl\Sql\Select` prepared statements and Icinga DB ORM queries.
- **Zero DOM XSS**: The frontend ([public/js/module.js](public/js/module.js)) uses **zero `innerHTML`**, building all SVG and HTML elements exclusively via `document.createElement` / `createElementNS` + `textContent`, allowlisted status classes, and strict same-origin `http:`/`https:` URL validation (`safeSameOriginUrl`).
- **Safe Output & JSON Encoding**: All IPL widgets escape text via `ipl\Html\Text`, view templates escape dynamic values via `$this->escape()`, and embedded/API JSON uses `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`.
- **Hardened Configuration & API Endpoints**: `ConfigForm` enforces Icinga Web 2 CSRF tokens, server-side `canConfigure()` checks, strict regex/length/range validators, and control-character stripping; `/appclusters/data` enforces `GET`-only requests (`405`), `X-Content-Type-Options: nosniff`, `Cache-Control: no-store, private`, and server-side error logging via `Icinga\Application\Logger`.

---

## Requirements

Zero third-party PHP packages, zero `npm`/Node build tools, and zero extra PHP extensions are required beyond a standard Icinga DB Web installation:

- Icinga Web 2 (`>= 2.10`)
- `icinga-php-library` (`>= 0.10.0`)
- `icingadb` module (`>= 1.0.0`)

---

## Production Installation

1. Clone or copy this repository into your Icinga Web 2 modules directory under the exact folder name **`appclusters`**:

   ```bash
   git clone <repo-url> /usr/share/icingaweb2/modules/appclusters
   ```

2. Enable the module:

   ```bash
   icingacli module enable appclusters
   ```

3. Grant `appclusters/view` (and optional `appclusters/filter/appids` restrictions) under **Configuration → Authentication → Roles**.

4. Configure settings under **Configuration → Modules → appclusters → Configuration** (stored in `/etc/icingaweb2/modules/appclusters/config.ini`).

---

## Icinga 2 Host Configuration Example

```icinga2
// Single-app host
object Host "billing-app-01.example.org" {
  import "generic-host"
  address = "10.10.1.11"
  vars.appid = [ "billing-api" ]
}

// Multi-app host (automatically appears in all 3 clusters and links them)
object Host "edge-gateway-01.example.org" {
  import "generic-host"
  address = "10.10.0.10"
  vars.appid = [ "billing-api", "checkout-web", "auth-sso" ]
}

// Single scalar string is also supported
object Host "legacy-poller-01.example.org" {
  import "generic-host"
  address = "10.10.9.11"
  vars.appid = "legacy-monitor"
}
```

---

## Configuration File Reference

Settings saved from the UI are written to `/etc/icingaweb2/modules/appclusters/config.ini`:

```ini
[variables]
appid_var = "appid"
case_sensitive = "1"

[health]
include_services = "1"
use_hard_state = "0"

[display]
default_sort = "severity"
refresh_interval = "30"
clusters_per_page = "60"
hosts_per_page = "50"
```

---

## License

Licensed under the [Apache License, Version 2.0](LICENSE).
