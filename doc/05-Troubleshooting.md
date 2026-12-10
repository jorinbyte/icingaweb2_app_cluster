# Troubleshooting & Performance

## Common Issues

### 1. "No hosts with host.vars.appid found"

- Verify your Icinga 2 hosts actually define `vars.appid` (either as a list `[ "my-app" ]` or string `"my-app"`) and that Icinga 2 config has been reloaded.
- Check **System → Icinga DB Health** in Icinga Web 2 to confirm Icinga DB is syncing objects into the database.
- Inspect the custom variable in Icinga DB directly:

  ```sql
  SELECT h.name, cf.flatname, cf.flatvalue
  FROM host h
  JOIN host_customvar hc ON hc.host_id = h.id
  JOIN customvar_flat cf ON cf.customvar_id = hc.customvar_id
  WHERE cf.flatname = 'appid' OR cf.flatname LIKE 'appid[%'
  LIMIT 20;
  ```

- If your custom variable uses another name (e.g. `app_id` or `cmdb.appid`), update **App ID Host Variable** under **Configuration → Modules → appclusters → Configuration**.

### 2. Module Does Not Appear in the Sidebar

- Confirm the module directory is named **exactly** `appclusters` (e.g. `/usr/share/icingaweb2/modules/appclusters`).
- Confirm the module is enabled: `icingacli module list`.
- For non-admin users, ensure their role has both `module/appclusters` and `appclusters/view` permissions.

### 3. Styles or Cluster Map Look Unstyled After Upgrade

Icinga Web 2 compiles LESS and caches JS per theme. Perform a hard refresh (`Ctrl+Shift+R`) in your browser.

---

## Performance & Tuning for Large Environments

- **Zero-ORM Summary Streaming**: Overview (`appclusters`), Map (`appclusters/map`), and `/appclusters/data` stream `PDO::FETCH_NUM` rows with integer-interned cluster IDs and compact per-host bitmasks — individual host names, check outputs, and ORM object graphs are never loaded for summary views.
- **SQL-Aggregated Service Rollups**: Service health counts are computed directly in SQL (`GROUP BY host_id`) while honoring Icinga DB role restrictions, so tens or hundreds of thousands of services never hydrate into PHP memory.
- **Scoped & Paginated Drilldowns**: Drilling into a single cluster (`appclusters/cluster?id=<appid>`) or clicking a node/link on the Cluster Map (`/appclusters/data/cluster`, `/appclusters/data/link`) scopes SQL queries strictly to that cluster's host IDs, paginates member hosts (`hosts_per_page`), and loads live Redis check outputs and problem services only for hosts on the active page.
- **Disable Service Rollup (Optional)**: In environments where only host-level cluster availability is needed, disable **Include Service Health in Cluster Status** under module settings to skip the service aggregation query entirely.
- **Pagination & Refresh Interval**: Tune `clusters_per_page`, `hosts_per_page`, and `refresh_interval` (or set `refresh_interval = 0` to disable background polling) under **Configuration → Modules → appclusters → Configuration**.
