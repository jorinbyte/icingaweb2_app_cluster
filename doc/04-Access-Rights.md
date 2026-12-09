# Access Rights & Role Restrictions

**App Clusters** integrates directly with Icinga Web 2's native role system under **Configuration → Authentication → Roles**.

---

## Available Permissions

Under **Configuration → Authentication → Roles → [Role] → App Clusters**:

| Permission | Scope |
| --- | --- |
| `appclusters/view` | Grants access to **Cluster Overview**, **Cluster Detail**, **Cluster Map**, and the JSON data endpoint (`/appclusters/data`). Required for all non-admin users. |
| `appclusters/config` | Allows viewing and editing module settings under **Configuration → Modules → appclusters**. Users with core `config/modules` or `*` also have access. |

---

## Available Role Restrictions

Under **Configuration → Authentication → Roles → [Role] → App Clusters → Restrictions**:

| Restriction | Format | Effect |
| --- | --- | --- |
| `appclusters/filter/appids` | Comma-separated list, supports `*` wildcards (case-insensitive) | Restricts the user to only matching App ID clusters (e.g. `billing-*, checkout-web`). |

---

## Security & Multi-Tenant Guarantees

App Clusters enforces defense-in-depth across every controller, widget, and JSON endpoint:

1. **Stacked with Icinga DB Restrictions**:
   Every host and service query passes through `Icinga\Module\Icingadb\Common\Auth::applyRestrictions()`. A user can **never** see hosts or services in App Clusters that they are forbidden from seeing in Icinga DB (`icingadb/filter/objects`, `icingadb/filter/hosts`, `icingadb/filter/services`).
2. **Fail-Closed Default**:
   Unauthenticated requests or users lacking `appclusters/view` are rejected (`403 Forbidden`). If no granting role is unrestricted, only App IDs explicitly matching a granting role's `appclusters/filter/appids` patterns are returned.
3. **No Cross-Cluster Enumeration or Leakage**:
   - Accessing `/appclusters/cluster?id=RestrictedApp` directly returns `404 Not Found` (avoiding existence disclosure).
   - For restricted roles, out-of-scope clusters are never shown in `other_appids`, `related_clusters`, or `unclustered_hosts` counts.
   - Submitting `/appclusters/config` without `appclusters/config` or `config/modules` is blocked in both `ConfigController::init()` and `ConfigForm::onSuccess()` (with Icinga Web 2 CSRF token enforcement).

---

## Example Role Recipes (`/etc/icingaweb2/roles.ini`)

### 1. Application Team (Scoped to Specific App IDs)

```ini
[billing-team]
groups = "team-billing"
permissions = "module/icingadb, module/appclusters, appclusters/view"
appclusters/filter/appids = "billing-*, checkout-web"
icingadb/filter/objects = "host.vars.appid=billing-*|host.vars.appid=checkout-web"
```

> **Best Practice:** Pair `appclusters/filter/appids` with matching `icingadb/filter/objects` restrictions so clicking a host in the Cluster Detail view enforces the same boundary inside Icinga DB Web.

### 2. Read-Only Operations Viewer (All App Clusters)

```ini
[ops-viewers]
groups = "operations"
permissions = "module/icingadb, module/appclusters, appclusters/view"
```

### 3. Module Administrator (Can Configure Settings Without Global Admin)

```ini
[appclusters-admins]
users = "carol"
permissions = "module/appclusters, appclusters/view, appclusters/config, config/modules"
```
