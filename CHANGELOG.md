# Changelog

All notable changes to **App Clusters** (`appclusters`) are documented in this file.

## [v0.1.0] - 2026-12-09

### Added
- Native Icinga Web 2 module built on `icinga-php-library` (IPL) and Icinga DB (`module.info`, `configuration.php`).
- Automatic clustering of monitored hosts by identical strings in `host.vars.appid` (supports both Icinga 2 array/list custom variables and single scalar strings).
- Multi-app host support: hosts carrying multiple `appid` values appear in every matching cluster with clickable sibling App ID badges and cross-cluster overlap detection.
- **Cluster Overview** (`appclusters`): native IPL KPI bar, search, status/multi-app filters, sorting, proportional health bars, service state rollups, and responsive Cluster Cards.
- **Cluster Detail** (`appclusters/cluster?id=<appid>`): native split-column detail view with connected clusters, member host list, inline problem services, sibling App ID jump chips, and direct drilldown to Icinga DB Web (`icingadb/host`, `icingadb/services`, `icingadb/service`).
- **Interactive Cluster Relationship Map** (`appclusters/map`): zero-dependency SVG map with curved cross-cluster links for shared hosts, pan/zoom/fit, live search, `Problems Only` / `Linked Only` toggles, slide-out Inspector drawer, and background polling (`/appclusters/data`).
- Native Icinga Web 2 theme-aware LESS styling supporting Dark Mode, Light Mode, and High Contrast themes automatically.
- Native role-based access control (`appclusters/view`, `appclusters/config`, and fail-closed `appclusters/filter/appids` wildcard restriction) stacked on top of Icinga DB object restrictions.
- Module configuration UI (`Configuration -> Modules -> appclusters -> Configuration`) with strict validation and CSRF protection.
- Complete documentation under `doc/` and a standalone memory-optimized Docker Compose test stack with 15 demo hosts across 6 clusters.
