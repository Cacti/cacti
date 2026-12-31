# SNMP device queries

These data queries read vendor and standard MIB tables through Cacti's existing SNMP settings, poller and script server.
The XML files are in `resource/snmp_queries/`, `resource/script_server/` and `resource/script_queries/`. A device needs only the queries for the
tables its agent exposes.

| Devices | Queries |
| --- | --- |
| Cisco | `cisco_cpu`, `cisco_memory`, `cisco_sensor` |
| F5 BIG-IP | `f5_system`, `f5_cpu_windows`, `f5_host_memory`, `f5_multi_host_memory`, `f5_failover`, `f5_sync`, `f5_virtual`, `f5_virtual_health`, `f5_pool`, `f5_pool_health`, `f5_member`, `f5_member_health`, `f5_fan`, `f5_power`, `f5_temperature` |
| Palo Alto | `pan_sessions`, `pan_vsys`, `pan_globalprotect` |
| Arista | `arista_fan_state` (state, not speed) |
| Aruba | `aruba_controller_cpu`, `aruba_controller_wslx_apinfo`, `aruba_instant_ap_radio`, `aruba_instant_ap_stats`, `aruba_instant_wlan_client`, `aruba_oscx_6x00_*` |
| UniFi | `unifi_vap` |
| HPE iLO, Dell iDRAC | `hpe_temperature`, `dell_temperature` |
| NetApp, Pure, HPE Nimble/Alletra | `netapp_capacity`, `purestorage_performance`, `nimble_capacity`, `nimble_total_io` |
| UPS with UPS-MIB (RFC 1628) | `ups_battery_health`, `ups_output_source`, `snmp_ups_input`, `snmp_ups_output` |
| Any agent with the standard MIBs | `host_processor`, `entity_inventory`, `poe_port`, `poe_pse` |

## Reading the values

- The script queries store a missing, malformed or out-of-range reading as unknown, not as zero.
- `entity_sensor` and `cisco_sensor` return a value only while the device reports the sensor as working. The HPE and Dell
  queries return the temperature whatever the sensor's status, and report the status separately.
- A sensor that reports its type as "other" or "unknown" has a value only in the plain value field, with no unit.
- HPE sensors without a location name are called `Sensor <chassis>.<index>`.
- Nimble capacity is always in bytes. Arrays report configured size and logical usage in MiB, and the script converts them.
  The older `ss_nimble_alletra_volumes.php` multiplies those two values by 1,000,000 instead, so its graphs read about
  5% lower. Do not mix the two in one graph.
- F5 pool, member and virtual server rows whose names are too long for Cacti's index column get a short index that starts
  with `x`. The name shown on the graph is unchanged.
- NetApp capacity needs clustered ONTAP. Filers that run 7-Mode do not report the columns it relies on, so they get no rows.
- The Aruba controller query reads 5 GHz from radio 1 and 2.4 GHz from radio 2. An access point with a single 2.4 GHz radio
  appears under 5 GHz.
- Some vendors report PoE consumption in a unit other than Watts.
- Pure bandwidth is a 32-bit gauge and stops at 2,147,483,647 bytes per second.

## When a row moves

The HPE, Dell, NetApp and Nimble capacity queries include the component's name in the index. If a device reuses a row number
for another component, the old graph stores unknown values instead of the wrong component's data. Select **Reload Query** on the device
page after such a change.

## Testing

The scripts have unit tests. The queries were also run through Cacti against recorded device output, but not every
recording contains every table. No query has been
validated on physical hardware.
