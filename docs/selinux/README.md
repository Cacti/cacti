# SELinux policy for Cacti

This directory contains an SELinux policy module for Cacti installed from
source in `/var/www/html/cacti` on an enforcing RHEL 10 family system (Rocky
Linux, AlmaLinux or RHEL). It was tested on Rocky Linux 10.3 with Apache,
php-fpm and PHP 8.3 from the distribution, and MariaDB 13.1 from MariaDB's own
repository.

| File | Purpose |
|---|---|
| `cacti.te` | Policy module: the `httpd_cacti_ping` boolean and its rule |
| `cacti.fc` | File contexts for Cacti's writable directories and `mariadbd` |

## What the module fixes

**Writable directories.** Apache and php-fpm run in the `httpd_t` domain,
which can only read files labeled `httpd_sys_content_t`, the default under
`/var/www/html`. The module labels the directories the web UI writes to
`httpd_sys_rw_content_t`:

| Directory | Written by the web UI for |
|---|---|
| `rra/` | RRD files |
| `log/` | `cacti.log` and the other Cacti logs |
| `cache/` | Boost, realtime graph and MIB caches |
| `resource/` | Data query XML installed by package import |
| `scripts/` | Data input scripts installed by package import |

**MariaDB from MariaDB's repository.** MariaDB's own packages install the
server as `/usr/sbin/mariadbd`. The stock policy has a rule that labels that
path `mysqld_exec_t`, but on EL10 `/usr/sbin` is an equivalence of `/usr/bin`,
so the rule never matches. The server binary stays `bin_t`, `mariadbd` runs as
`unconfined_service_t`, and `httpd_t` is not allowed to connect to its socket.
The Cacti web UI then shows:

```text
FATAL: Connection to Cacti database failed.
```

while the CLI and the poller keep working. The audit log shows:

```text
avc:  denied  { connectto } for  comm="php-fpm" path="/var/lib/mysql/mysql.sock"
scontext=system_u:system_r:httpd_t:s0 tcontext=system_u:system_r:unconfined_service_t:s0
```

The module labels `/usr/bin/mariadbd`, which also covers `/usr/sbin/mariadbd`,
so MariaDB runs confined as `mysqld_t`. The MariaDB packages that ship with the
distribution install the server as `/usr/libexec/mariadbd`, which the stock
policy already labels, so this rule has no effect on them.

**ICMP ping from the web UI.** Cacti runs the `ping` binary to check a device's
ICMP availability, for example when a device is saved. Under `httpd_t` that
`ping` is not allowed to create an ICMP socket, so the check times out. The
module allows it while the `httpd_cacti_ping` boolean is on, which is the
default.

## Install

Build and load the module, then relabel the files and restart MariaDB so it
starts in its own domain:

```shell
dnf install selinux-policy-devel
builddir=$(mktemp -d)
cp /var/www/html/cacti/docs/selinux/cacti.te /var/www/html/cacti/docs/selinux/cacti.fc "$builddir"
cd "$builddir"
make -f /usr/share/selinux/devel/Makefile cacti.pp
semodule -i cacti.pp
cd / && rm -rf "$builddir"
restorecon -RF /var/www/html/cacti /usr/sbin/mariadbd
systemctl restart mariadb
```

Check the result:

```shell
semodule -l | grep -w cacti
ps -eZ | grep mariadbd                # system_u:system_r:mysqld_t:s0
ls -Zd /var/www/html/cacti/rra        # httpd_sys_rw_content_t
getsebool httpd_cacti_ping            # on
```

If Cacti lives somewhere other than `/var/www/html/cacti`, change the paths in
`cacti.fc` before you build the module.

## Booleans

Set these with `setsebool -P` for the features you use. A single server with a
local database needs none of them for polling, graphing or SNMP.

| Boolean | Default | Needed for |
|---|---|---|
| `httpd_cacti_ping` | on | ICMP availability checks from the web UI (this module) |
| `httpd_can_network_connect` | off | TCP ping, HTTP to Remote Data Collectors, any other outbound TCP |
| `httpd_can_network_connect_db` | off | A database reached over TCP, including Remote Data Collectors |
| `httpd_can_sendmail` | off | Mail, through the sendmail binary or an SMTP server |
| `httpd_can_connect_ldap` | off | LDAP and Active Directory authentication |

For example, on a main server with Remote Data Collectors:

```shell
setsebool -P httpd_can_network_connect=1 httpd_can_network_connect_db=1
```

## cactid

The `cactid` service in `service/cactid.service` runs as `ExecStart=/usr/bin/php
/var/www/html/cacti/cactid.php`. systemd (`init_t`) is not allowed to execute a
file labeled `httpd_sys_content_t`, so a unit that runs `cactid.php` directly
fails with:

```text
cactid.service: Failed at step EXEC spawning /var/www/html/cacti/cactid.php: Permission denied
```

Starting it through the PHP binary avoids that without relabeling Cacti's
source. If you installed an older copy of the unit file, change its
`ExecStart` line, then run `systemctl daemon-reload`.

The poller, spine and the scripts they run are started by `cactid` or cron, not
by the web server, so they are not confined by `httpd_t`.

## Troubleshooting

List recent denials:

```shell
ausearch -m avc -ts recent -i
```

Denials from `httpd_t` with `tclass=tcp_socket` and `name_connect` usually mean
one of the booleans above needs to be on. Put SELinux in permissive mode only to
confirm that it is the cause, then return it to enforcing:

```shell
setenforce 0
setenforce 1
```

## Remove

```shell
semodule -r cacti
restorecon -RF /var/www/html/cacti /usr/sbin/mariadbd
systemctl restart mariadb
```

-----------------------------------------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
