# Host, NVMe, and container exporters

These collectors read Linux Node Exporter and cAdvisor endpoints through
Cacti's existing script server. They complement SNMP monitoring when host I/O
or container metrics are absent from the device's SNMP agent. They do not add
SNMP OIDs or install an agent on the monitored host.

The implementation targets capability-compatible hosts in the requested
2016–2026 hardware window. Its fixtures contain synthetic Linux CPU, NVMe, and
container samples. No physical server, disk, firmware, kernel, or exporter
daemon has been validated. The source revisions below define the checked
contracts, not a blanket hardware compatibility claim.

## Configuration

Run configuration on the data collector assigned to the Cacti device. Use its
existing **None** or appropriate **Ping** Up/Down Detection policy when no
SNMP agent exists. These manual exporter profiles must not implicitly attach
SNMP interface or uptime graphs.

```sh
php cli/configure_host_exporter.php --host-id=42 --profile=node_host \
  --url=https://node.example:9100/metrics
php cli/configure_host_exporter.php --host-id=42 --profile=node_disk \
  --url=https://node.example:9100/metrics
php cli/configure_host_exporter.php --host-id=42 --profile=cadvisor \
  --url=https://node.example:8080/metrics
```

The Node Exporter profiles intentionally share an endpoint but have separate
query settings and five-second snapshots. Each profile has one fetch and
setting lookup per snapshot, rather than one request per metric. Memory, CPU,
and disk collectors must be enabled in Node Exporter. The NVMe query also
requires `node_disk_info` with the namespace's udev WWN. When running Node
Exporter in a container, expose the necessary read-only host metadata using
the exporter's documented configuration.

For authenticated HTTPS proxies, pass `--bearer-env=EXPORTER_TOKEN` and provide
that variable to the poller/script-server service. Values are never stored in
Cacti settings. URLs cannot contain credentials, query strings, or fragments.
TLS verification cannot be disabled. An unauthenticated endpoint can use
`--allow-http` explicitly. Settings are collector-local; configure the target
collector when moving a device. `--remove` deletes one profile's endpoint
setting while retaining its graphs and historical data.

## Measurements

`resource/telemetry/host_profiles.json` records metric names, units, and data
source types.

| Profile | Metrics | Interpretation |
| --- | --- | --- |
| `node_host` | CPU idle/user/system cumulative seconds; current CPU count; total/available memory | CPU counters are averaged over the reported CPUs and use DDERIVE with a range of 0 to 1.05, so rates are a share of one CPU. Idle feeds the CPU utilization graph, which also shows the CPU count. Memory gauges are bytes. |
| `node_disk` | Completed reads/writes; read/write service time; read/written bytes; outstanding I/O | Cumulative counters use DERIVE with minimum zero. Throughput is bytes per second. Service-time rates alone are not latency. |
| `cadvisor` | User/system CPU time; CPU throttled duration; working-set/used/limit memory; OOM event count | CPU time rates are CPU cores. Memory gauges are bytes. A zero memory limit means unlimited, not zero capacity. OOM events are a counter, not a current OOM flag. |

The paired NVMe graphs divide the service-time rate by the completed-operation
rate and multiply by 1000 to report milliseconds per read or write. They bind
two native data sources. A helper line plots zero using its own CDEF while the
latency CDEF reads the original counter rates. This prevents IOPS from setting
the latency axis scale. A footer reports the actual operations per second.
Zero completed operations, missing samples, and counter resets produce unknown
latency. A recovery interval can produce valid data again.

The CPU utilization graph computes `100 * (1 - average_idle)`, where
`average_idle` is the idle time gained per CPU per second. A missing idle sample
on any represented CPU keeps the average unknown. The counters are averaged, not
added up, because a sum gains a CPU's whole history when that CPU comes back
online. The data source maximum of 1.05 then stores an unknown value for the
interval in which a CPU is added or removed. Multiply a share by the CPU count
to get CPU cores.

The paired graphs use the branch's existing CDEF mechanism. A two-source count
guard makes them unknown if a customization adds another plotted data source.
Existing RRD definitions are not rewritten. These graph behaviors require the
native acceptance check described below; successful parser tests alone are not
installed graph verification.

These profiles create no graphs automatically. The native graph UI applies
the existing `test_source` check, whose indexed-script policy accepts unknown
(`U`) samples. Administrators must select fields exposed by their provider;
an optional missing field can produce an unknown manual graph. The legacy
`cli/add_graphs.php` path also permits manual graph creation without this check.
Existing administrator controls and unknown-data behavior are preserved.

## Identity and freshness

NVMe history follows the namespace WWN rather than `nvme0n1`. A controller serial
can describe multiple namespaces, so it is not a fallback identity. Missing,
all-zero, conflicting, or duplicated WWNs omit the affected namespace. Replacing
or renumbering a namespace cannot silently bind another WWN to its history.
The initial query covers Linux NVMe namespaces, not partitions, device mapper,
RAID virtual disks, or every block device.

Container history uses a full container identifier and its start time. Reused
display names do not reuse an index. Parent cgroups without a container image
and full identifier are omitted. cAdvisor statistics must include their
published sample timestamp and be no more than 60 seconds old or five seconds
in the future. This requires clocks with suitable synchronization. Static start
time and limit metadata do not require a timestamp. Node Exporter samples with
explicit timestamps are rejected to avoid treating stale forwarded values as
current direct samples.

Missing and non-finite measurements are unknown. Zero memory usage, zero I/O,
and zero CPU throttled duration remain valid. Duplicate samples for one
component/field become unknown. Each table accepts at most 256 components and
uses the same response, line, label, TLS, and timeout bounds documented in
[gpu-exporter-monitoring.md](gpu-exporter-monitoring.md).

## Verification

The runner executes both collector suites and real local HTTP/TLS fixtures:

```sh
mise exec python@3.12 -- python tests/tools/run_gpu_exporter.py \
  --php="$(mise which php)"
```

`--native-probe` additionally requires an explicitly configured task-owned
`cacti_snmp_` test database and invokes Cacti's actual import, discovery,
script-server, graph creation, RRD update, xport, and graphv paths. It creates an
exporter-only fixture device and removes it afterward. It uses disposable local
HTTP/TLS servers and temporary RRD files. Do not point these tests at production.
The probe verifies nonzero assertion counts, numeric latency and CPU values,
unknown reset/idle-I/O intervals, recovery, the helper's plotted zero, and the
actual graph axis range.

## Remaining fabric gap

Node Exporter's InfiniBand collector exposes errors, drops, port states,
transfer rates, transmit-wait ticks, and some RoCE congestion counters. Its
`device` and `port` labels are enumeration names, and its information metric
adds a board model, firmware, and HCA type without a stable GUID or serial.
Those fields cannot safely bind history across adapter renumbering. No automatic
InfiniBand/RoCE query is activated from this contract. A verified GUID mapping
or a different provider is still required. Transmit-wait ticks are not seconds
or packet-loss counts, and HCA counters do not establish subnet-manager health
or complete switch-fabric coverage.

## Authoritative source revisions

- [Node Exporter disk identities and counters](https://github.com/prometheus/node_exporter/blob/b9e296a911c8beaf89177362e75cc80bfa89eb7e/collector/diskstats_linux.go)
- [Node Exporter disk metric units](https://github.com/prometheus/node_exporter/blob/b9e296a911c8beaf89177362e75cc80bfa89eb7e/collector/diskstats_common.go)
- [Node Exporter CPU counters](https://github.com/prometheus/node_exporter/blob/b9e296a911c8beaf89177362e75cc80bfa89eb7e/collector/cpu_linux.go)
- [Node Exporter InfiniBand labels and counters](https://github.com/prometheus/node_exporter/blob/b9e296a911c8beaf89177362e75cc80bfa89eb7e/collector/infiniband_linux.go)
- [cAdvisor metric production and timestamps](https://github.com/google/cadvisor/blob/c57813afc32715351dff34ab76a6164bcb0e5c9d/lib/metrics/prometheus.go)
- [RRDtool graph data and graphv output](https://oss.oetiker.ch/rrdtool/doc/rrdgraph.en.html)

Endpoint settings use `path_host_exporter_<host_id>_<profile>` in the existing collector-local
`path_*` namespace. Cacti excludes this namespace from primary-to-collector
settings replication, so an old endpoint on the primary cannot overwrite a
new endpoint configured after moving a device. These JSON values are not binary
paths; installer path checks iterate explicitly defined path controls.

See [poller verification and prototype RRD recovery](exporter-poller-validation.md)
for exact integer counter handling, corrected fractional counter identities,
and safe baseline recovery for earlier unpublished prototype RRDs.
