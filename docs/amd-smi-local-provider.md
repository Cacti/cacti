# AMD Instinct local collection

The `resource/script_server/amd_smi.xml` query reads an optional AMD-SMI executable on
the device's assigned Cacti collector. It does not use SNMP or SSH. A separate
collector must run on each monitored GPU node. Its Cacti device hostname must
exactly equal PHP's `gethostname()` on that node. Remote device records cannot
accidentally collect the poller's GPUs.

Provider settings use the existing collector-local `path_amd_smi_` namespace,
which Cacti excludes from settings replication. Configure each assigned
collector locally; configuring the primary does not configure other GPU nodes.

Configure the provider on that assigned collector, using its actual device ID:

```sh
php cli/configure_amd_smi.php --host-id=123 --binary=/opt/rocm/bin/amd-smi --node="$(hostname)" --schema=rocm-7.1.0
```

Run the data query, inspect its numeric samples, then select the supported
metrics through Cacti's existing graph creation controls. This profile installs
no automatic device identification or graph rules. Cacti's existing manual
creation path accepts `U` as valid poller protocol, so it can create a graph
for an unavailable metric. That behavior is preserved; these additions do not
hide or prevent such manual selections. Configuration alone does not create graphs. Remove the
provider with `php cli/configure_amd_smi.php --host-id=123 --remove`. Existing
graphs then receive unknown values after the resident cache expires.

The JSON contract is pinned to AMD-SMI's ROCm 7.1.0 source revision
[`5df6c765439141347853c4d576dd1bfd5353d88c`](https://github.com/ROCm/amdsmi/blob/5df6c765439141347853c4d576dd1bfd5353d88c/amdsmi_cli/amdsmi_commands.py).
The command interface is documented in the
[AMD-SMI 7.1 CLI guide](https://rocm.docs.amd.com/projects/amdsmi/en/docs-7.1.0/how-to/amdsmi-cli-tool.html).
AMD Instinct MI200 and MI300 are capability targets, not validated model claims.
No AMD hardware, driver, firmware, or installed AMD-SMI binary was tested.
Tests execute a sanitized CLI double with that pinned producer's JSON shape.
Other CLI revisions require an explicit contract review before support claims.

| Capability | Collection and limitations |
| --- | --- |
| Compute and memory activity | Percent GAUGE; zero remains zero. |
| Edge, hotspot and memory temperature | Celsius GAUGE; individual unsupported sensors remain unknown. |
| Socket power | Watts GAUGE. |
| VRAM total, used and free | MiB GAUGE. The pinned CLI labels these `MB` but divides bytes by 1024 squared and truncates. Graph labels use MiB. |
| Fan | RPM where the device supplies it; passive GPUs usually lack this reading. |
| PCIe link | Width in lanes and speed in GT/s. |
| PCIe replays and ECC | Cumulative counters stored as DERIVE with minimum zero; graphs show events per second. Resets produce unknown rather than a negative rate. |
| Throttling | Current flag: 1 only for `THROTTLED`, 0 only for `UNTHROTTLED`. It is not an event counter or a separate thermal/power reason. |

The provider deliberately omits PCIe bandwidth: the pinned CLI's `Mb/s` label
does not agree with its packet-bytes arithmetic. Bus reset counts and separate
thermal/power event counts lack a verified source contract. Partitioned GPU
collection is deferred because physical power/temperature and logical compute
metrics have different scopes. Duplicate UUIDs, duplicate BDFs and visible
multiple functions of one PCI package are rejected. Configure this provider
only for an unpartitioned node with complete GPU visibility, never a restricted
view hiding sibling partitions.

Discovery obtains UUID and BDF from `list --json`. Each metric command selects
the full UUID with `metric --gpu UUID`; output ordinals never bind samples to
history. Identity hashes include the configured node name and UUID. A UUID or
node-name change creates a new identity. This avoids ordinal renumbering and
the race in an ordinal-based list/metric/list comparison. Unsupported values,
`N/A`, malformed JSON, incorrect units, nonzero exits, stderr output and
timeouts produce unknown values. No previous successful sample is substituted
after a failed refresh.

Each command has a configurable 100–750 ms deadline, at most 1 MiB stdout and
64 KiB stderr, and fixed read-only argument lists. Discovery supports at most
eight GPUs. The optional CLI must already be installed and readable by the
poller user; Cacti adds no runtime package or driver dependency.

The resident PHP script server caches inventory and each requested UUID's
metric snapshot for five seconds, including failures, for at most eight host
records. Repeated fields for one GPU therefore share one metric command.
Indexed polling needs at most one inventory and one selected-GPU command
after cache expiry. Administrative data-query discovery starts separate PHP
processes for its fields, so that resident cache does not span those commands.
Its actual subprocess count and elapsed time must be reported separately from
resident polling. Fixture timings do not establish AMD hardware performance;
the 750 ms default may require a smaller supported device count if a real
node cannot finish within Cacti's configured script-server timeout.

No AMD source files or proprietary MIBs are redistributed with this provider.
Its profile records source paths and units; regression fixtures contain only
synthetic values.
