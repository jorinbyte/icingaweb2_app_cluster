/*
 * App Clusters — Local Docker Demo Hosts
 *
 * Demonstrates automatic clustering via host.vars.__APPID_VAR__ (list of one or more strings,
 * plus scalar string fallback and an unclustered host):
 *
 *   - billing-api      : 4 hosts (1 host DOWN + shared gateway & shared DB) -> CRITICAL
 *   - checkout-web     : 4 hosts (1 service WARNING + shared gateway, shared DB, shared auth) -> WARNING
 *   - shared-postgres  : 3 hosts (shared by billing-api, checkout-web, analytics-etl) -> CRITICAL (service)
 *   - auth-sso         : 3 hosts (all healthy, shares gateway with checkout-web) -> OK
 *   - analytics-etl    : 3 hosts (all healthy, shares DB with shared-postgres) -> OK
 *   - legacy-monitor   : 2 hosts (scalar string appid, standalone cluster) -> OK
 *   - bastion-01       : no appid variable (tests unclustered host counter)
 */

template Host "ac-demo-host" {
  check_command = "dummy"
  max_check_attempts = 1
  check_interval = 15s
  retry_interval = 10s
  vars.dummy_state = 0
  vars.dummy_text = "PING OK - Packet loss = 0%, RTA = 0.42 ms"
}

template Service "ac-demo-service" {
  check_command = "dummy"
  max_check_attempts = 1
  check_interval = 15s
  retry_interval = 10s
  vars.dummy_state = 0
  vars.dummy_text = "OK - service nominal"
}

// =========================================================================
// Single-App Hosts (list with 1 appid)
// =========================================================================

object Host "billing-app-01" {
  import "ac-demo-host"
  address = "10.10.1.11"
  vars["__APPID_VAR__"] = [ "billing-api" ]
}

object Host "billing-app-02" {
  import "ac-demo-host"
  address = "10.10.1.12"
  vars["__APPID_VAR__"] = [ "billing-api" ]
  vars.dummy_state = 2
  vars.dummy_text = "CRITICAL - Host unreachable (ICMP timeout)"
}

object Host "checkout-web-01" {
  import "ac-demo-host"
  address = "10.10.2.11"
  vars["__APPID_VAR__"] = [ "checkout-web" ]
}

object Host "checkout-web-02" {
  import "ac-demo-host"
  address = "10.10.2.12"
  vars["__APPID_VAR__"] = [ "checkout-web" ]
}

object Host "auth-idp-01" {
  import "ac-demo-host"
  address = "10.10.3.11"
  vars["__APPID_VAR__"] = [ "auth-sso" ]
}

object Host "auth-idp-02" {
  import "ac-demo-host"
  address = "10.10.3.12"
  vars["__APPID_VAR__"] = [ "auth-sso" ]
}

object Host "etl-worker-01" {
  import "ac-demo-host"
  address = "10.10.4.11"
  vars["__APPID_VAR__"] = [ "analytics-etl" ]
}

object Host "etl-worker-02" {
  import "ac-demo-host"
  address = "10.10.4.12"
  vars["__APPID_VAR__"] = [ "analytics-etl" ]
}

// =========================================================================
// Multi-App Hosts (list with 2 or 3 appids -> automatically appear in ALL
// matching clusters and create cross-cluster relationship links!)
// =========================================================================

object Host "edge-gateway-01" {
  import "ac-demo-host"
  address = "10.10.0.10"
  vars["__APPID_VAR__"] = [ "billing-api", "checkout-web", "auth-sso" ]
}

object Host "pg-primary-01" {
  import "ac-demo-host"
  address = "10.10.5.10"
  vars["__APPID_VAR__"] = [ "shared-postgres", "billing-api", "checkout-web" ]
}

object Host "pg-replica-01" {
  import "ac-demo-host"
  address = "10.10.5.11"
  vars["__APPID_VAR__"] = [ "shared-postgres", "analytics-etl" ]
}

object Host "pg-backup-01" {
  import "ac-demo-host"
  address = "10.10.5.12"
  vars["__APPID_VAR__"] = [ "shared-postgres" ]
}

// =========================================================================
// Scalar string appid (standalone isolated cluster without multi-app links)
// =========================================================================

object Host "legacy-poller-01" {
  import "ac-demo-host"
  address = "10.10.9.11"
  vars["__APPID_VAR__"] = "legacy-monitor"
}

object Host "legacy-poller-02" {
  import "ac-demo-host"
  address = "10.10.9.12"
  vars["__APPID_VAR__"] = [ "legacy-monitor" ]
}

// =========================================================================
// Unclustered host (no appid variable set)
// =========================================================================

object Host "bastion-01" {
  import "ac-demo-host"
  address = "10.10.99.5"
}

// =========================================================================
// Demo services showing per-host and per-cluster service health rollups
// =========================================================================

apply Service "http" {
  import "ac-demo-service"
  if (host.name == "checkout-web-02") {
    vars.dummy_state = 1
    vars.dummy_text = "HTTP WARNING: response time 1.84s (> 1.0s threshold)"
  } else {
    vars.dummy_state = 0
    vars.dummy_text = "HTTP OK: HTTP/1.1 200 OK - 142 bytes in 0.018s"
  }
  assign where host.name != "bastion-01"
}

apply Service "cpu-load" {
  import "ac-demo-service"
  if (host.name == "pg-primary-01") {
    vars.dummy_state = 2
    vars.dummy_text = "CRITICAL - load average: 14.82, 12.40, 10.15 (replication lag)"
  } else {
    vars.dummy_state = 0
    vars.dummy_text = "OK - load average: 0.28, 0.34, 0.31"
  }
  assign where host.name != "bastion-01"
}

apply Service "disk-root" {
  import "ac-demo-service"
  vars.dummy_state = 0
  vars.dummy_text = "DISK OK - free space: / 42810 MiB (78% free)"
  assign where host.name != "bastion-01"
}
