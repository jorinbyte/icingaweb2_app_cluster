# Configuration & Icinga 2 Host Variables

**App Clusters** automatically clusters hosts using a single Icinga 2 host custom variable stored in Icinga DB (`customvar_flat`). By default it reads `host.vars.appid`, which may be a list (array) of one or more strings or a single scalar string.

---

## Step 1: Tag Your Hosts in Icinga 2

### Using Icinga 2 DSL (`conf.d` / `zones.d`)

```icinga2
// Single-app host (list with 1 entry)
object Host "billing-app-01.example.org" {
  import "generic-host"
  address = "10.10.1.11"
  vars.appid = [ "billing-api" ]
}

// Multi-app host (list with 3 entries -> appears in all 3 clusters and links them)
object Host "edge-gateway-01.example.org" {
  import "generic-host"
  address = "10.10.0.10"
  vars.appid = [ "billing-api", "checkout-web", "auth-sso" ]
}

// Scalar string is also supported automatically
object Host "legacy-poller-01.example.org" {
  import "generic-host"
  address = "10.10.9.11"
  vars.appid = "legacy-monitor"
}
```

### Using Icinga Director

1. Under **Icinga Director → Define Data Fields**, create a Data Field named `appid` with data type **Array** (or **Datalist** with multiple selection enabled).
2. Attach the `appid` field to your Host Templates.
3. Assign one or more App IDs on your templates or individual hosts and **Deploy**.

### Nested Custom Variables

Because Icinga DB flattens nested dictionaries with dot notation, nested custom variables also work out of the box. For example:

```icinga2
vars.cmdb.appid = [ "erp-core", "reporting" ]
```

Simply set **App ID Host Variable** to `cmdb.appid` in the module settings.

---

## Step 2: How Clustering & Health Rollup Work

- **List Expansion**: Icinga DB flattens array custom variables into `customvar_flat` rows (`appid[0]`, `appid[1]`, …) and scalar strings into `appid`. App Clusters queries both forms in one indexed SQL lookup.
- **Deduplication**: Duplicate App IDs on the same host and empty/whitespace-only entries are automatically ignored.
- **Multi-App Hosts**: If a host has `N` distinct App IDs, it appears inside all `N` clusters, is marked with a multi-app badge (`+N-1`), and creates cross-cluster links between each pair of clusters it spans.
- **Cluster Health Rollup**:
  - **CRITICAL**: Any member host is `DOWN` or `OVERDUE`, or (when service rollup is enabled) any service on a member host is `CRITICAL` or `OVERDUE`.
  - **WARNING**: Otherwise, any member host is `UNREACHABLE` or any service is `WARNING` or `UNKNOWN`.
  - **PENDING**: All member hosts are `PENDING`.
  - **OK**: All member hosts are `UP` and all services are `OK`.

---

## Step 3: Module Settings Reference

Configure settings under **Configuration → Modules → appclusters → Configuration** (saved to `/etc/icingaweb2/modules/appclusters/config.ini`):

### `[variables]` Section

| Setting | Default | Description |
| --- | --- | --- |
| `appid_var` | `appid` | Host custom variable name containing the App ID list or string. Accepts `$appid$`, `vars.appid`, `host.vars.appid`, or nested `a.b`. |
| `case_sensitive` | `1` | When `1`, `"Billing-API"` and `"billing-api"` form separate clusters. Set to `0` to merge case variants automatically. |

### `[health]` Section

| Setting | Default | Description |
| --- | --- | --- |
| `include_services` | `1` | Include service `WARNING` / `CRITICAL` / `UNKNOWN` / `OVERDUE` states in host and cluster health rollups. |
| `use_hard_state` | `0` | Evaluate Icinga hard states instead of soft states (reduces transient soft-state flapping). |

### `[display]` Section

| Setting | Default | Description |
| --- | --- | --- |
| `default_sort` | `severity` | Default Cluster Overview sort order: `severity`, `name`, `hosts`, or `shared`. |
| `refresh_interval` | `30` | Auto-refresh interval in seconds (`0` disables auto-refresh; minimum `5`, maximum `3600`). |
| `clusters_per_page` | `60` | Maximum number of cluster summary cards rendered per Overview page (`12`–`500`). |
| `hosts_per_page` | `50` | Maximum number of member hosts loaded per page when drilling down into a cluster (`10`–`250`). |

### Complete Example `/etc/icingaweb2/modules/appclusters/config.ini`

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
