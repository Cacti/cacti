# Cisco HSRP state query

The updated Cisco HSRP State query discovers
rows exposed by CISCO-HSRP-MIB, using the complete `ifIndex.group` index. For
example, `15.1` and `17.1` are separate groups even though both use group number 1.

The query polls the state column and displays the virtual IPv4 address, priority
and learned hold time in milliseconds. State values are initial (1), learn (2),
listen (3), speak (4), standby (5) and active (6). The learned hold-time column is
used rather than the configured hello-time column previously labelled as hold time.

## Check the package before upgrading

The query and graph title need to be updated together. Check that the installed
`resource/snmp_queries/cisco_hsrp.xml` uses `hsrpIndex` and that the graph title
ends in `|query_hsrpIndex|`. A package with the old query can overwrite a manual
update. Check both settings again after importing Cisco Router.

## Existing installations

Before updating, record each existing HSRP graph's interface, group and poller
OID. Disable its old data source before rediscovery. The old query stored the
group number alone. When two interfaces report the same state, re-indexing can
silently bind the data source to the wrong interface and mix its samples into
the original graph's history.

Use the signed Cisco Router package once it includes both updates. To test
from source with Cisco Router already installed, copy the updated
`resource/snmp_queries/cisco_hsrp.xml` into the same path under Cacti. In
**Import Templates**, preview `install/templates/Cisco_HSRP.xml`. It updates
the existing **Cisco - HSRP State** graph template and uses its installed
data source. Check for local customisations before applying the update.

Re-run **Cisco - HSRP State** on the device. Check the interface and group
indexes under **Create Graphs**. A device with group 1 on interfaces 15 and 17
should show separate rows for `15.1` and `17.1`.

Re-point each old data source to the verified `ifIndex.group` or create a
replacement graph from the correct row. For example, if the original state OID
ended in `.15.3.1`, the replacement must poll interface 3, group 1 (`3.1`).
With collection paused for the device, verify the selected index, enable the
corrected data source, and rebuild the device's poller cache. Confirm that its
state OID has the expected suffix before resuming collection. If the original
interface is unknown, leave that data source disabled and start a new graph.
Retain the old RRD files for history.

A router that exposes no rows in this MIB has no HSRP rows to select. This change
does not add IPv6 discovery or promise coverage of every Cisco model. It has been
checked against IPv4 groups on two IOS XE routers; no forced failover was performed.

MIB reference: [Cisco CISCO-HSRP-MIB](https://github.com/cisco/cisco-mibs/blob/main/v2/CISCO-HSRP-MIB.my).
