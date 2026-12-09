# Installation

This guide covers installing **App Clusters** on a production Icinga Web 2 server as well as running the included local Docker test stack.

## Prerequisites

| Component | Minimum Version | Notes |
| --- | --- | --- |
| **Icinga 2** | 2.13+ | With `api` and `icingadb` features enabled |
| **Icinga DB** | 1.0+ | Syncing live states into Redis + MySQL/MariaDB or PostgreSQL |
| **Icinga Web 2** | 2.10+ | PHP 7.4 / 8.0 / 8.1 / 8.2 / 8.3 |
| **Icinga DB Web (`icingadb`)** | 1.0+ | Enabled and connected to Icinga DB + Redis |
| **Icinga PHP Library (`icinga-php-library`)** | 0.10+ | Standard dependency of Icinga DB Web |

Verify Icinga DB is healthy under **System → Icinga DB Health** before installing this module.

---

## Production Installation (Linux)

### 1. Deploy the Module Files

Icinga Web 2 derives the module name from its directory name. The folder **must** be named `appclusters`:

```bash
# Option A: Clone directly into the modules directory
git clone <repository-url> /usr/share/icingaweb2/modules/appclusters

# Option B: Copy only the runtime module files
mkdir -p /usr/share/icingaweb2/modules/appclusters
cp -r module.info configuration.php application library public doc \
    /usr/share/icingaweb2/modules/appclusters/
```

Set read-only ownership and permissions for your web server user:

```bash
chown -R root:root /usr/share/icingaweb2/modules/appclusters
chmod -R u=rwX,go=rX /usr/share/icingaweb2/modules/appclusters
```

### 2. Verify PHP Syntax (Recommended)

```bash
find /usr/share/icingaweb2/modules/appclusters -name '*.php' -exec php -l {} +
```

Every file should report `No syntax errors detected`.

### 3. Enable the Module

```bash
icingacli module enable appclusters
```

Or via the web UI under **Configuration → Modules → appclusters → Enable**.

### 4. Configure Settings & Access Rights

1. Navigate to **Configuration → Modules → appclusters → Configuration** (see [Configuration](03-Configuration.md)).
2. Navigate to **Configuration → Authentication → Roles** to grant `appclusters/view` and optional `appclusters/filter/appids` restrictions to non-admin roles (see [Access Rights](04-Access-Rights.md)).
3. Hard-refresh your browser (`Ctrl+Shift+R`) so Icinga Web 2 compiles `public/css/module.less` and loads `public/js/module.js`.

---

## Upgrading

```bash
cd /usr/share/icingaweb2/modules/appclusters
git pull
```

Module settings are stored outside the module directory in `/etc/icingaweb2/modules/appclusters/config.ini` and are preserved across upgrades. Hard-refresh your browser (`Ctrl+Shift+R`) after updating.

---

## Local Test Environment (Docker Compose)

The repository includes a memory-optimized Docker Compose stack (~250–400 MB RAM total) running **Icinga 2 + Icinga DB + Redis + MariaDB + Icinga Web 2 + `appclusters`** with 15 pre-configured demo hosts across 6 clusters:

```bash
# Optional: customize port, custom variable name, or dev credentials
cp .env.example .env

# Build and start all services cleanly
docker compose down -v
docker compose up -d --build
```

Wait ~20–30 seconds for MariaDB schema import and initial Icinga 2 check execution, then open:

- **URL**: `http://localhost:8081` (or `AC_WEB_PORT`)
- **Username**: `admin` (or `AC_ADMIN_USER`)
- **Password**: `icinga` (or `AC_ADMIN_PASSWORD`)

> **Warning:** The Docker Compose stack is intended for local testing and development only. Never expose the default development credentials on a public network.
