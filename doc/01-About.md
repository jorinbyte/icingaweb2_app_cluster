# About App Clusters

**App Clusters** (`appclusters`) is a native Icinga Web 2 module built directly on **`icinga-php-library` (IPL)** and **Icinga DB** that automatically groups monitored hosts sharing the same string inside their `host.vars.appid` list (or single scalar string).

Because a single server often supports multiple applications (for example `vars.appid = [ "billing-api", "checkout-web", "shared-postgres" ]`), **App Clusters** automatically:

1. Creates one cluster for every unique App ID string.
2. Displays multi-app hosts inside **every** cluster they belong to, tagged with clickable sibling App ID badges.
3. Detects and visualizes cross-cluster relationships wherever two clusters share one or more hosts.
4. Rolls up host and service health states live from Icinga DB + Redis (`VolatileStateResults`).

## Key Capabilities

- **100% Native `icinga-php-library` (IPL)**: Built on `ipl\Web\Compat\CompatController`, `ipl\Html` widgets, `ipl\Sql\Select`, and Icinga DB ORM (`Host`, `Service`) — zero Composer dependencies and zero Node/npm build steps.
- **Automatic List & Scalar Clustering**: Reads `host.vars.appid` (or any configured host custom variable) directly from Icinga DB's `host_customvar` + `customvar_flat` tables, supporting arrays (`appid[0]`, `appid[1]`, …) and single strings (`appid`).
- **Cluster Overview**: KPI filter bar, search by App ID or hostname, quick filters (`All`, `Problems`, `Multi-App`), sorting (`Severity`, `Name`, `Host Count`, `Multi-App Overlap`), pagination, proportional health bars, host & service state rollups, clickable `Shares hosts with` chips, and direct drilldown actions — without rendering individual hosts on every card.
- **Native Split-Column Drilldown View**: Clicking any cluster opens `appclusters/cluster?id=<appid>` in Icinga Web 2's secondary detail column with SQL-scoped, searchable, paginated member host details, inline problem services, connected clusters, sibling App ID jump pills, and one-click drilldown into `icingadb/hosts`, `icingadb/host`, `icingadb/services`, and `icingadb/service`.
- **Interactive Cluster Relationship Map**: Visualizes lightweight cluster summaries and weighted cross-cluster links for shared multi-app hosts, with pan/zoom/fit, live search, `Problems Only` / `Linked Only` toggles, a slide-out Inspector drawer that lazily fetches hosts on demand, and compact summary JSON polling.
- **Native Access Control**: Integrates with **Configuration → Authentication → Roles** (`appclusters/view`, `appclusters/config`, and `appclusters/filter/appids`) stacked on top of Icinga DB's own object restrictions.
- **Theme-Aware Styling**: Uses Icinga Web 2's native LESS theme variables so Dark Mode, Light Mode, High Contrast, and custom themes render cleanly automatically.

## Status Color Reference

| Status | Color | Meaning |
| --- | --- | --- |
| **OK** | Green | All hosts in the cluster are `UP` and (when service rollup is enabled) all services are `OK`. |
| **WARNING** | Amber | No critical issues, and at least one host is `UNREACHABLE` or at least one service is `WARNING` / `UNKNOWN`. |
| **CRITICAL** | Red | At least one host is `DOWN` or `OVERDUE`, or (when service rollup is enabled) at least one service is `CRITICAL` / `OVERDUE`. |
| **PENDING** | Blue | All hosts in the cluster are still in `PENDING` state. |

## Documentation Index

1. [Installation](02-Installation.md)
2. [Configuration & Icinga 2 Host Variables](03-Configuration.md)
3. [Access Rights & Role Restrictions](04-Access-Rights.md)
4. [Troubleshooting & Performance](05-Troubleshooting.md)
