# GPU exporter collection

Cacti's GPU collector reads physical GPU samples from NVIDIA DCGM Exporter.
It uses a separate, explicitly configured exporter endpoint, not the SNMP agent
on a switch, BMC, or cloud controller. The collector requires no Cacti plugin
or new PHP package. NVIDIA's exporter, DCGM, and a compatible driver must run on
the monitored host.

The field contract is fixture-tested against NVIDIA's published field
identifiers and exporter format. The synthetic fixture includes A100 and H100
model labels within the requested 2016–2026 hardware window. No physical GPU, firmware, exporter daemon, SNMPv3 session, or
production cluster was tested. A model label does not establish that all
metrics are available on that GPU.

## Configure the assigned collector

Use a device availability policy that works for the exporter host. If it has
no SNMP agent, select the existing **None** or appropriate **Ping** Up/Down
Detection policy rather than requiring SNMP uptime. Attach only the GPU exporter
query; the exporter profile must not attach generic SNMP interface graphs.

Run the command on the Cacti data collector assigned to the device. Endpoint
settings are local to that collector. Cacti 1.3 exposes its collector ID through
`POLLER_ID`; Cacti 1.2 supplies `$config['poller_id']`. The collector uses the
branch's existing identity and refuses an absent or invalid assignment. Repeat configuration when moving a device
to another collector; exporter credentials are not copied from SNMP settings.

```sh
php cli/configure_gpu_exporter.php --host-id=42 --profile=nvidia \
  --url=https://gpu-node.example:9400/metrics
```

For an authenticated reverse proxy, use `--bearer-env=GPU_EXPORTER_TOKEN` and
provide that variable to the PHP poller and Spine script-server process through
the service manager. The setting stores only the environment variable's name.
Neither credentials in URLs nor query strings are accepted. HTTPS always
verifies the certificate and hostname using the collector's configured system
trust store. There is no option to disable TLS verification.

An unauthenticated endpoint on a protected network can explicitly use
`--allow-http`. Bearer authentication is rejected over cleartext HTTP.

```sh
php cli/configure_gpu_exporter.php --host-id=42 --profile=nvidia \
  --url=http://gpu-node.example:9400/metrics --allow-http
```

NVIDIA's default field selection does not expose every supported field. The
facts-only `resource/telemetry/nvidia-counters.csv` lists the fields expected by
Cacti. Configure DCGM Exporter's field selection using its documented CSV
mechanism. Unsupported fields may remain absent. Do not enable profiling fields
on a host already using an incompatible profiling session without checking
NVIDIA's operational restrictions.

Removing the endpoint retains existing graphs and data sources. Their next
samples become unknown after the current five-second snapshot expires.

```sh
php cli/configure_gpu_exporter.php --host-id=42 --profile=nvidia --remove
```

## Measurements and identity

`resource/telemetry/gpu_profiles.json` records the exact provider field, units,
and RRD type. No rate is calculated twice.

| Measurement | Collection semantics |
| --- | --- |
| GPU utilization; GPU and memory temperatures | Gauges, percent and Celsius |
| Used, free, total framebuffer memory | Separate gauges in MiB; total is not inferred from used plus free |
| Power draw | Gauge, Watts |
| Cumulative energy | DERIVE with minimum zero; milliJoules per second |
| Persistent corrected and uncorrected ECC errors | DERIVE with minimum zero; errors per second |
| PCIe replay counter | DERIVE with minimum zero; replays per second, not bus resets |
| PCIe transmit and receive throughput | Gauges already expressed in bytes per second |
| Current and maximum PCIe generation and link width | Gauges, generation and lanes; no inferred lane utilization percentage |
| Thermal and power violation duration | DERIVE with minimum zero; nanoseconds per second |
| Clock event reasons | Gauge containing NVIDIA's documented bitmask, not an event count |
| Fan speed | Gauge, percent; vendor permits values above 100 |

A reset in a cumulative value produces an unknown negative interval through
RRDtool's DERIVE minimum. No existing RRD meaning is changed. DCGM's finite
unsupported/error sentinel values for each actual scalar field type, non-finite numbers, missing metrics, HTTP
failures, partial bodies, and timeouts produce unknown values. Zero utilization,
zero power, and zero error counters remain valid.

Discovery hashes the source hostname and physical GPU UUID into a fixed
64-character index. Changing the enumerated GPU number preserves the index.
Conflicting ownership of a UUID is omitted; duplicated workload-labelled samples
for one field become unknown rather than being summed. Instance-number-only
MIG samples are omitted because those numbers can be reused after
reconfiguration. MIG partition monitoring requires a separately verified stable
identity contract and is deferred.

The script-server function is `ss_gpu_exporter`. Its fixed arguments are the
Cacti host ID and `nvidia`. It implements `index`, `num_indexes`, `query`, and
`get`. Input metadata fields are `index`, `name`, and `uuid`; numeric output
fields come from the catalog. Graph creation must check that its requested
field has a numeric sample. An idle GPU remains eligible; an unsupported fan
reading does not become a usable graph merely because another metric exists.

These profiles create no graphs automatically. The native graph UI applies
the existing `test_source` check, whose indexed-script policy accepts unknown
(`U`) samples. Administrators must select fields exposed by their provider;
an optional missing field can produce an unknown manual graph. The legacy
`cli/add_graphs.php` path also permits manual graph creation without this check.
Existing administrator controls and unknown-data behavior are preserved.

## Bounds and freshness

One snapshot serves all metrics and GPUs for five seconds within each
script-server process. Eight GPUs with 21 fields therefore need one fetch and
one endpoint-setting lookup per snapshot instead of 168 full-response requests.
The cache holds at most eight endpoint/profile entries and 256 physical GPUs
per response. Empty and failed snapshots are cached too; a failed renewal never
returns the preceding successful response. A configuration change is read at
the next snapshot renewal. There is no persistent cache or cross-process cache.

Each fetch accepts at most 4 MiB and uses a two-second stream timeout with a
three-second total read deadline. It rejects explicit sample timestamps rather than accepting stale forwarded
samples as current. It also rejects redirects, non-200 statuses,
compressed bodies, and short declared-length bodies. Parsing accepts at most
65,536 lines, 16 KiB per line, and 64 labels per sample. Unsupported formats
or malformed supported samples fail closed. OS DNS resolution remains subject
to the host resolver's own timeout behavior.

Run the isolated checks with a mise-selected absolute PHP binary:

```sh
mise exec python@3.12 -- python tests/tools/run_gpu_exporter.py \
  --php="$(mise which php)"
```

Select the branch's PHP version through mise first. The runner creates only
local disposable HTTP/TLS endpoints and a temporary self-signed certificate;
it does not contact hardware or modify Cacti databases or RRD files.

A synthetic positive parser benchmark on PHP 8.5.12 admitted 256 GPU identities
and all 5,376 field samples from a 727,802-byte response in 0.013516 seconds,
with 10,485,760 peak allocated bytes. The collector source SHA-256 was
`4ef9a7fd79f469eb8a49cf475077b7df6ff0cbd5516a06eca6496d81d5736589`.
This measures in-process parsing, without network, exporter, device, or RRD cost.
A separate 4,060,000-byte duplicate-sample workload took 0.0945 seconds and
75,366,400 peak allocated bytes; it correctly produced an unknown duplicate
field and is a negative case, not a throughput result.

## Deferred providers and measurements

| Provider or measurement | Missing evidence or implementation |
| --- | --- |
| AMD Instinct via Device Metrics Exporter v1.2.1 | The vendor's `normalizeUint64()` converts unsupported integer sentinels to zero before exposition. Cacti cannot recover the distinction from a legitimate zero. This pinned provider is not activated. Main revision `64d971e973f72a18cd76b298c73ac0998154edb4` checks applicability before normalization and resets gauges before every refill, including high-resolution mode. Those fixes remove these source-level blockers; a release-specific metric/identity fixture contract is still needed before adding an exporter profile. The separate AMD-SMI CLI profile provides the implemented AMD path. |
| AMD PCIe bandwidth | v1.2.1 exporter help text says Mb/s while its GPU protobuf says MB/s. No conversion is implemented from this conflicting contract. |
| AMD SMI Exporter | The old official exporter is no longer maintained. Its pinned `ad2e1b1d732e33bc5b459651550051eb4b685c57` source preserves unsupported readings as -1 but exposes only per-field GPU ordinals and product names, with no UUID/BDF/serial identity. It is not activated without a verified stable mapping. |
| GPU bus resets | PCIe replays, XID identifiers, and ECC counts are not bus-reset counts; no verified reset counter is provided. |
| InfiniBand/RoCE fabric and subnet manager | NVIDIA NVOS 25.02.7002 documents SNMPv1/v2c query support with RFC1213, IF, ENTITY, and ENTITY-SENSOR MIBs. That does not establish fabric congestion or subnet-manager metrics. A separate UFM or node-exporter collector requires stable port identity and fixture validation. |
| Host CPU, NVMe latency, containers | Separate Node Exporter and cAdvisor collectors are documented in [host-exporter-monitoring.md](host-exporter-monitoring.md). They use native paired-source graphs for latency rather than process-local sample deltas. Container CPU rates retain CPU-core units. |

## Authoritative sources

- [NVIDIA exporter field selection](https://github.com/NVIDIA/dcgm-exporter/blob/fafd151148052628061a80450b4ee037a5fa0c3c/etc/default-counters.csv)
- [NVIDIA DCGM 4.7.0 field semantics](https://github.com/NVIDIA/DCGM/blob/9fae2867e6e5264fa0fca22a07dc898d591baa21/dcgmlib/dcgm_fields.h)
- [NVIDIA DCGM scalar field types](https://github.com/NVIDIA/DCGM/blob/9fae2867e6e5264fa0fca22a07dc898d591baa21/dcgmlib/src/dcgm_fields.cpp)
- [NVIDIA DCGM unavailable-value constants](https://github.com/NVIDIA/DCGM/blob/9fae2867e6e5264fa0fca22a07dc898d591baa21/dcgmlib/dcgm_structs.h)
- [Prometheus text exposition](https://prometheus.io/docs/instrumenting/exposition_formats/)
- [AMD v1.2.1 source showing unavailable-to-zero conversion and emitted names](https://github.com/ROCm/device-metrics-exporter/blob/v1.2.1/pkg/amdgpu/gpuagent/gpuagent_metrics.go)
- [AMD v1.2.1 GPU protobuf units](https://github.com/ROCm/device-metrics-exporter/blob/v1.2.1/pkg/amdgpu/proto/gpu.proto)
- [AMD v1.2.1 metric list](https://instinct.docs.amd.com/projects/device-metrics-exporter/en/release-v1.2.1/configuration/metricslist.html)
- [NVOS 25.02.7002 SNMP scope](https://docs.nvidia.com/networking/display/nvidianvosusermanualforinfinibandswitchesv25027002/snmp)
- [Node Exporter InfiniBand metrics](https://github.com/prometheus/node_exporter/blob/master/collector/infiniband_linux.go)
- [Node Exporter disk counters](https://github.com/prometheus/node_exporter/blob/master/collector/diskstats_common.go)
- [cAdvisor metric types and units](https://github.com/google/cadvisor/blob/master/docs/storage/prometheus.md)

- [Old AMD SMI Exporter retirement notice](https://github.com/amd/amd_smi_exporter/blob/ad2e1b1d732e33bc5b459651550051eb4b685c57/README.md)
- [Old AMD SMI Exporter GPU labels](https://github.com/amd/amd_smi_exporter/blob/ad2e1b1d732e33bc5b459651550051eb4b685c57/src/cpu_data.go)

- [AMD main validity checks](https://github.com/ROCm/device-metrics-exporter/blob/64d971e973f72a18cd76b298c73ac0998154edb4/pkg/exporter/utils/utils.go)
- [AMD main gauge refresh lifecycle](https://github.com/ROCm/device-metrics-exporter/blob/64d971e973f72a18cd76b298c73ac0998154edb4/pkg/exporter/metricsutil/metrics.go)

Endpoint settings use `path_gpu_exporter_<host_id>_nvidia` in the existing collector-local
`path_*` namespace. Cacti excludes this namespace from primary-to-collector
settings replication, so an old endpoint on the primary cannot overwrite a
new endpoint configured after moving a device. These JSON values are not binary
paths; installer path checks iterate explicitly defined path controls.

See [poller verification and prototype RRD recovery](exporter-poller-validation.md)
for exact integer counter handling, corrected fractional counter identities,
and safe baseline recovery for earlier unpublished prototype RRDs.
