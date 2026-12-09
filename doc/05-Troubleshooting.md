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

### 4. Local Docker Stack Shows Empty Hosts Immediately After Startup

Wait 20–30 seconds after `docker compose up -d --build` for MariaDB schema import, Icinga 2 initial dummy check execution, and Icinga DB synchronization. You can inspect container status with:

```bash
docker compose ps
docker compose logs --tail=50 icinga2 icingadb icingaweb2
```

---

## Performance & Tuning for Large Environments

- **Indexed Customvar Lookup**: Query 1 filters `customvar_flat` on `flatname` before hydrating host models.
- **Scoped Detail Queries**: Opening a single cluster (`appclusters/cluster?id=<appid>`) scopes host & service loading strictly to member hosts of that cluster.
- **Disable Service Rollup (Optional)**: In environments with tens of thousands of services where only host-level cluster availability is needed, disable **Include Service Health in Cluster Status** under module settings to skip the service query entirely.
- **Refresh Interval**: Increase `refresh_interval` (e.g. `60` seconds) or set it to `0` to disable background polling in very large installations.
