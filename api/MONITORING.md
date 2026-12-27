# Inventory and monitoring

Use `validateOnly=true` on POST and PATCH for devices and sites to check
permissions, references, field constraints, update masks and version guards.
The response lists proposed changes with before and after values. Write-only
fields show only their names and a redaction flag. Validation skips persistence,
plugin save hooks and uniqueness checks performed during a save. It leaves
the retry key available for the real write. Other mutations reject this option.

For inventory sync, POST an empty object to `/v1/devices:sync` or `/v1/sites:sync`.
Store each returned resource and its fingerprint. On the next scan, send
`known` as a map from decimal IDs to fingerprints, starting with the lowest
100 stored IDs. Send fewer only when no more remain. Pass `nextId` as
`afterId` and send the next known IDs above it until the cursor is null.
Start each new scan at zero. The API returns changed or new configuration
and lists removed names for the scanned range. Losing access looks like
deletion. The scan reflects current permissions and has no snapshot isolation.
Sync is read-only and uses the collection's normal key scope.

An unrestricted key with REST administration and device access can scrape
`GET /v1/metrics` in Prometheus text format. The endpoint counts visible
enabled devices by state and reports current polling errors where available.

On the main collector, an enabled MCP plugin with the monitoring tools adds
the following GET routes to `/v1`. They require an unrestricted REST key, the
MCP realm, tool exposure and the same Cacti permissions as the corresponding
tool. The caller's `/v1/openapi.json` lists available routes and arguments.

| Route | Result |
| --- | --- |
| `/events` | Latest device transitions and permitted threshold and service logs |
| `/devices/{id}:diagnose` | Recorded device health and polling errors |
| `/pollers/{id}/statistics` | Collection timing and slowest visible devices |
| `/graphs/{id}:compare` | Adjacent windows of graph averages |
| `/graphs/{id}:forecast` | Time to a positive `capacity` in graph units |
| `/changes` | Audit plugin activity without request payloads |
| `/interfaces` | Top hourly interface rates and utilization |
| `/maintenanceWindows` | Active and planned maintenance |
| `/diagnostics/coverage` | Missing monitoring as seen by this caller |
| `/topology` | Configured device, site and poller relationships |
