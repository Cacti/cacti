<!-- SPDX-License-Identifier: GPL-2.0-or-later -->

# Local InfiniBand HCA monitoring

The collector reads local Linux channel-adapter ports and serves their counters through an existing Prometheus textfile endpoint. This provides stable per-port history without treating changing Linux device names as hardware identity. It does not discover remote InfiniBand switches or monitor subnet-manager health.

The collector, parser, setup CLI, script-server adapter and optional built-in template are integrated on both branches. No physical HCA, switch, firmware or Linux driver release has been tested.

## Measurements and identity

The source contract is Linux v6.12's [stable InfiniBand sysfs ABI](https://github.com/torvalds/linux/blob/v6.12/Documentation/ABI/stable/sysfs-class-infiniband), checked against the [kernel producer](https://github.com/torvalds/linux/blob/v6.12/drivers/infiniband/core/sysfs.c). Use Linux 4.5 or newer; older separate extended-counter layouts are not supported.

The index binds node GUID and physical port number. Device names are labels. Collection includes only `1: CA` nodes with `InfiniBand` link layers and rejects zero or duplicate GUID mappings. Identity is reread after collecting counters to discard a replacement during collection. Ethernet/RoCE and switch nodes are excluded.

| Measurements | Source and stored meaning |
| --- | --- |
| Logical and physical port state | `state` and `phys_state`, gauges. Logical states 1–5 and physical states 1–7; unavailable state is unknown. |
| Transmit/receive traffic | `port_xmit_data` and `port_rcv_data`, cumulative four-octet units multiplied by four once to bytes using decimal integer arithmetic. |
| Transmit/receive packets | `port_xmit_packets`, `port_rcv_packets`, cumulative packet counts. |
| Receive errors, transmit discards and symbol errors | `port_rcv_errors`, `port_xmit_discards`, `symbol_error`, cumulative counts. |
| Link-down and recovery events | `link_downed`, `link_error_recovery`, cumulative events. |
| Transmit wait | `port_xmit_wait`, cumulative ticks with pending data but no transmission. The period is device-specific; no microsecond or utilization claim is made. |

Counters use DERIVE with minimum zero. A reset produces unknown rather than a negative rate or artificial counter wrap. Hardware can saturate narrow error counters; a constant saturated counter does not establish that errors stopped. Missing files and failed samples remain unknown, including legitimate zero traffic or errors. Strings remain metadata.

## Deployment

On each monitored Linux node, install `cli/collect_infiniband.php` and `lib/infiniband_sysfs.php` with their relative directory layout. They require PHP and no Cacti database. Run the helper as an account with read access to the relevant sysfs attributes:

```sh
php cli/collect_infiniband.php
```

Publish successful stdout as one atomic `.prom` file in the existing node_exporter textfile directory. Run at least every 30 seconds, synchronize clocks and replace the file only after a successful exit. Use a temporary file in that directory and rename it after success; do not redirect directly onto the working `.prom` file. The textfile endpoint must serve this custom snapshot unchanged. Standard node_exporter InfiniBand metrics alone are insufficient: its [v1.9.1 collector](https://github.com/prometheus/node_exporter/blob/v1.9.1/collector/infiniband_linux.go) labels samples with device and port but omits GUID identity. No join to those separately collected counters is performed.

For an existing textfile directory owned by the collector account, this shell wrapper preserves the previous snapshot on a failed collection and publishes successful output atomically. Run it every 30 seconds; keep both path variables under administrator control.

```sh
#!/bin/sh
set -eu
ib_textfile_dir=/var/lib/node_exporter/textfile_collector
ib_collector_root=/opt/cacti-ib
ib_snapshot=$(mktemp "$ib_textfile_dir/.cacti-infiniband.XXXXXX")
trap 'rm -f -- "$ib_snapshot"' EXIT
trap 'exit 1' HUP INT TERM
php "$ib_collector_root/cli/collect_infiniband.php" > "$ib_snapshot"
chmod 0644 "$ib_snapshot"
mv -f -- "$ib_snapshot" "$ib_textfile_dir/cacti-infiniband.prom"
```

A failed run leaves the old file in place, but its embedded timestamp expires after 60 seconds and Cacti returns unknown samples. A successful empty snapshot represents no eligible ports. The temporary filename does not end in `.prom`, so node_exporter does not scrape a partial file. The watched directory must not be writable by untrusted users.

Select the built-in `Linux InfiniBand Exporter Host` template for the collector-owned Cacti device, synchronize its query and choose the graphs explicitly. No vendor identification or automatic graph-creation rule is added. Missing metrics remain unknown in explicitly selected graphs. Configure its endpoint through the shared setup mechanism:

```sh
php cli/configure_infiniband_exporter.php --host-id=42 --profile=local_ib --url=https://node.example/metrics
```

TLS verification, bounded HTTP reads, collector ownership, endpoint settings and resident snapshot caching reuse the existing exporter helpers. Endpoints use the collector-local `path_ib_exporter_<host>_local_ib` settings namespace, which existing remote-poller settings synchronization excludes. Configure the assigned collector directly; primary synchronization must not replace its endpoint. Explicit plaintext endpoints require `--allow-http`; credentials are not graph arguments. Collection timestamps older than 60 seconds or more than five seconds ahead are rejected. Removed ports disappear on discovery; they do not inherit another port's history. Disable/remove the endpoint setting to stop collection; retained RRDs follow Cacti's normal lifecycle.

## Networking platforms and gaps

| Platform | Evidence and remaining requirement |
| --- | --- |
| NVIDIA Quantum and other MLNX-OS InfiniBand switches | NVIDIA's [MLNX-OS 3.12.6300 LTS entity-index documentation](https://networking-docs.nvidia.com/mlnxosum/3.12.6300lts/management-information-bases-mibs) describes inventory and sensor indices. Use existing ENTITY/ENTITY-SENSOR support conditionally. Remote fabric counter MIBs, counter units, switch GUID mapping and sanitized per-release walks remain unverified. A local HCA snapshot does not cover switch ports. |
| NVIDIA NVOS InfiniBand switches | [NVOS 25.02.7002 documentation](https://docs.nvidia.com/networking/display/NVIDIANVOSUserManualforInfiniBandSwitchesv25027002/SNMP) lists RFC1213, IF-MIB, ENTITY-MIB and ENTITY-SENSOR-MIB, read-only SNMP v1/v2c. It does not establish remote congestion, subnet-manager or SNMPv3 support in that release. Existing standard queries remain conditional on accessible tables. |
| SONiC on NVIDIA, Edgecore AIS and other hardware | The [upstream agent](https://github.com/sonic-net/sonic-snmpagent) implements standard interface, physical inventory and sensor MIBs. Installed NOS release, platform support, physical-index stability and sanitized walks are still required. The [PFC/queue design](https://github.com/sonic-net/SONiC/wiki/PFC-and-Queue-SNMP-counters-High-Level-Design) alone does not prove availability or semantics on a particular AIS image. No vendor-wide identification rule is added. |
| Subnet managers, UFM and remote fabric telemetry | Local `sm_lid` is a routing address, not a stable manager GUID or health check. Manager identity, master/standby state and remote fabric congestion need a documented versioned provider plus fixtures. They remain deferred. |

## Reproduction evidence

Eight focused tests (52 assertions on develop) passed on PHP 8.5.12 and PHP 8.2.31. They exercise real temporary sysfs trees, integer limits, zero/missing data, GUID and device-name changes, two ports, duplicate identities, stale snapshots and replacement during collection. The replacement regression failed before the injectable read path was implemented. These are synthetic filesystem/parser checks, not hardware validation. Native installed acceptance now verifies imports, two GUID-port indices, stable reindex counts, zero and unknown samples, explicit graph deduplication and resident script-server reads. The actual imported tx_bytes DERIVE source is created, updated and fetched; its graph preserves zero, shows 2 Bytes/second after a 600-byte increase over 300 seconds, becomes unknown at a reset and recovers. The rendered graph retains the Bytes/second label and has no additional scaling CDEF.

A temporary-file benchmark with eight HCAs and 16 ports ran 100 snapshots with 256 scalar reads and a 16,688-byte response per snapshot. PHP 8.5.12 averaged 3.63 milliseconds on macOS. This measures fixture file I/O, not Linux sysfs latency, remote HTTP cost or hardware throughput. Collection walks at most 1,024 entries per directory and permits at most 256 ports.

Final integrated fixture results, 22 October 2026:

| Branch | Existing-schema full suite | Fresh-schema full suite | Fresh exporter native checks |
| --- | --- | --- | --- |
| Develop, PHP 8.5.12 | 191 passed, one legacy-only skip; 2,794 assertions; 178.67 s | 191 passed, the same skip; 2,794 assertions; 179.09 s | 60 assertions, including 27 InfiniBand assertions; 22.77 s |
| Cacti 1.2, PHP 8.2.31 | 192 passed; 145.48 s | 192 passed; 154.87 s | 60 assertions, including 27 InfiniBand assertions; 18.99 s |

The develop skip concerns an immutable native poller-ID constant; the legacy configuration fallback executes on LTS. One concurrent develop fresh run hit the unchanged AMD fixture's 500 ms subprocess limit; its failure log was retained. The focused AMD test and complete quiet develop fresh rerun passed without changing source, timeouts or assertions.

Each full existing-schema suite made 1,649 SNMP requests; each fresh full suite made 1,696. Each fresh exporter run made 132 HTTP requests across all provider and transport scenarios, including 27 requests to the InfiniBand endpoint. These are acceptance workload totals, not per-cycle production budgets. The environment used MariaDB 13.0.2, Net-SNMP 5.9.5.2 and RRDtool 1.11.0. LTS loaded its matching task-local OpenSSL module for verified TLS checks. Both temporary schemas were removed and configurations restored. All 11 native catalog artifacts reproduced identically under two Python hash seeds on each branch. Configured level-8 PHPStan passed the five InfiniBand runtime files; the final formatter dry-run found no changes in eight runtime/test files.

Source checksums, SHA-256:

- Linux v6.12 ABI file: `04e19b90171502f140496137f1be0a6c0ec5c34195d673fccfaeae4155dc4512`.
- Linux v6.12 `drivers/infiniband/core/sysfs.c`: `9f71ea16e3c761d3fa7c1044bfb22162fb787031abdc7e02624831a4b94e85e8`.
- [Prometheus procfs commit 1754b780536bb81082baa913e04cc4fff4d2baea, class_infiniband.go](https://github.com/prometheus/procfs/blob/1754b780536bb81082baa913e04cc4fff4d2baea/sysfs/class_infiniband.go), used to cross-check legacy counter layouts and octet scaling: `c7037c260fe5cd621ce8ffcc2e993baefa7f39d13f453da51b67b2bf7ad2cc88`.
