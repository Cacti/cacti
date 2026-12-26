<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

class Net_Ping
{
	var $socket;
	var $host;
	var $port;
	var $ping_status;
	var $ping_response;
	var $snmp_status;
	var $snmp_response;
	var $request;
	var $request_len;
	var $reply;
	var $timeout;
	var $retries;
	var $precision;
	var $time;
	var $timer_start_time;
	var $sqn;
	var $avail_method;
	var $ping_type;

	/**
	 * Handles the construct. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function __construct() {
		$this->port = 33439;
	}

	/**
	 * Handles the destruct. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function __destruct() {
	}

	/**
	 * Handles the close socket. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function close_socket() {
		@socket_shutdown($this->socket, 2);
		socket_close($this->socket);
	}

	/**
	 * Handles the start time. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function start_time() {
		$this->timer_start_time = microtime(true);
	}

	/**
	 * Retrieves the time. Used as part of Cacti's lib functionality.
	 *
	 * @param int $acc The acc.
	 *
	 * @return mixed The result of the operation, or false on failure.
	 */
	public function get_time($acc=2) {
		// format start time
		$start_time = $this->timer_start_time;
		// get and format end time
		$end_time = microtime(true);
		return number_format ($end_time - $start_time, $acc);
	}

	/**
	 * Builds the UDP packet. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function build_udp_packet() {
		$data  = 'cacti-monitoring-system'; // the actual test data

		// now lets build the actual UDP packet
		$this->request = chr(0) . chr(1) . chr(0) . $data . chr(0);
		$this->request_len = strlen($this->request);
	}

	/**
	 * Handles the ping error handler. Used as part of Cacti's lib functionality.
	 *
	 * @param int $errno The errno.
	 * @param string $errmsg The errmsg.
	 * @param string $filename The filename.
	 * @param int $linenum The linenum.
	 * @param array $vars The vars.
	 *
	 * @return bool True on success, false otherwise.
	 */
	public function ping_error_handler($errno, $errmsg, $filename, $linenum, $vars = []) {
		return true;
	}

	/**
	 * Sets the ping error handler. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function set_ping_error_handler() {
		set_error_handler(array($this, 'ping_error_handler'));
	}

	/**
	 * Handles the restore cacti error handler. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function restore_cacti_error_handler() {
		restore_error_handler();
	}

	/**
	 * Builds the icmp packet. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function build_icmp_packet() {
		$seq_low   = rand(0,255);
		$seq_high  = rand(0,255);

		$data      = 'cacti-monitoring-system'; // the actual test data
		$type      = "\x08";                    // 8 echo message; 0 echo reply message
		$code      = "\x00";                    // always 0 for this program
		$chksm     = "\x00\x00";                // generate checksum for icmp request
		$id        = chr($seq_high) . chr($seq_low);
		$sqn       = chr($seq_high) . chr($seq_low);
		$this->sqn = $sqn;

		// now lets build the actual icmp packet
		$this->request = $type.$code.$chksm.$id.$sqn.$data;
		$chksm         = $this->get_checksum($this->request);

		$this->request     = $type.$code.$chksm.$id.$sqn.$data;
		$this->request_len = strlen($this->request);
	}

	/**
	 * Retrieves the checksum. Used as part of Cacti's lib functionality.
	 *
	 * @param string $data The data.
	 *
	 * @return string The resulting string.
	 */
	public function get_checksum($data) {
		if (strlen($data)%2) {
			$data .= "\x00";
		}

		$bit = unpack('n*', $data);
		$sum = array_sum($bit);

		while ($sum>>16) {
			$sum = ($sum >> 16) + ($sum & 0xffff);
		}

		return pack('n*', ~$sum);
	}

	/**
	 * Handles the ping icmp. Used as part of Cacti's lib functionality.
	 *
	 * @return bool True on success, false otherwise.
	 */
	public function ping_icmp() {
		global $config;

		/* ping me */
		if ($this->host['hostname']) {
			/* initialize variables */
			$this->ping_status   = 'down';
			$this->ping_response = __('ICMP Ping timed out');

			/* establish timeout variables */
			$to_sec  = floor($this->timeout/1000);
			$to_usec = ($this->timeout%1000)*1000;

			/* clean up hostname if specifying snmp_transport */
			$this->host['hostname'] = $this->strip_ip_address($this->host['hostname']);

			/* the hostname is the ping target; refuse one ping could read as an option */
			if (substr($this->host['hostname'], 0, 1) === '-') {
				cacti_log('WARNING: ICMP Ping Error: invalid hostname ' . $this->host['hostname']);
				$this->ping_response = 'ICMP Ping Error: invalid hostname ' . html_escape($this->host['hostname']);
				return false;
			}

			/* determine the host's ip address
			 * this prevents from command injection as well*/
			if ($this->is_ipaddress($this->host['hostname'])) {
				$host_ip = $this->host['hostname'];
			} else {
				/* again, as a side effect, prevention from command injection */
				$host_ip = cacti_gethostbyname($this->host['hostname']);

				if (!$this->is_ipaddress($host_ip)) {
					cacti_log('WARNING: ICMP Ping Error: cacti_gethostbyname failed for ' . $this->host['hostname']);
					$this->ping_response = 'ICMP Ping Error: cacti_gethostbyname failed for ' . html_escape($this->host['hostname']);
					return false;
				}
			}

			/* we have to use the real ping, in cases where windows failed or while using UNIX/Linux */
			$pattern  = bin2hex('cacti-monitoring-system'); // the actual test data

			/* host timeout given in ms, recalculate to sec, but make it an integer
			 * we might consider to use escapeshellarg on hostname,
			 * but this field has already been verified.
			 * The other fields are numerical fields only and thus
			 * not vulnerable for command injection */
			if (substr_count(strtolower(PHP_OS), 'sun')) {
				$result = shell_exec('ping ' . cacti_escapeshellarg($this->host['hostname']));
			} elseif (substr_count(strtolower(PHP_OS), 'hpux')) {
				$result = shell_exec('ping -m ' . ceil($this->timeout/1000) . ' -n ' . $this->retries . ' ' . cacti_escapeshellarg($this->host['hostname']));
			} elseif (substr_count(strtolower(PHP_OS), 'mac')) {
				$result = shell_exec('ping -t ' . ceil($this->timeout/1000) . ' -c ' . $this->retries . ' ' . cacti_escapeshellarg($this->host['hostname']));
			} elseif (substr_count(strtolower(PHP_OS), 'freebsd')) {
				if (strpos($host_ip, ':') !== false) {
					$result = shell_exec('ping6 -t ' . ceil($this->timeout/1000) . ' -c ' . $this->retries . ' ' . cacti_escapeshellarg($this->host['hostname']));
				} else {
					$result = shell_exec('ping -t ' . ceil($this->timeout/1000) . ' -c ' . $this->retries . ' ' . cacti_escapeshellarg($this->host['hostname']));
				}
			} elseif (substr_count(strtolower(PHP_OS), 'darwin')) {
				$result = shell_exec('ping -t ' . ceil($this->timeout/1000) . ' -c ' . $this->retries . ' ' . cacti_escapeshellarg($this->host['hostname']));
			} elseif (substr_count(strtolower(PHP_OS), 'bsd')) {
				$result = shell_exec('ping -w ' . ceil($this->timeout/1000) . ' -c ' . $this->retries . ' ' . cacti_escapeshellarg($this->host['hostname']));
			} elseif (substr_count(strtolower(PHP_OS), 'aix')) {
				$result = shell_exec('ping -i ' . ceil($this->timeout/1000) . ' -c ' . $this->retries . ' ' . cacti_escapeshellarg($this->host['hostname']));
			} elseif (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
				$result = shell_exec('chcp 437 && ping -w ' . $this->timeout . ' -n ' . $this->retries . ' ' . cacti_escapeshellarg_cmd($this->host['hostname'], true, true));
			} else {
				/* please know, that when running SELinux, httpd will throw
				 * ping: cap_set_proc: Permission denied
				 * as it now tries to open an ICMP socket and fails
				 * $result will be empty, then. */
				if (strpos($host_ip, ':') !== false) {
					$result = shell_exec('ping -6 -W ' . ceil($this->timeout/1000) . ' -c ' . $this->retries . ' -p ' . $pattern . ' ' . cacti_escapeshellarg($this->host['hostname']));
				} else {
					$result = shell_exec('ping -W ' . ceil($this->timeout/1000) . ' -c ' . $this->retries . ' -p ' . $pattern . ' ' . cacti_escapeshellarg($this->host['hostname']) . ' 2>&1');

					if (strpos($result, 'unknown host') !== false || strpos($result, 'Address family') !== false) {
						if (file_exists('/usr/bin/ping6')) {
							$ping_path = '/usr/bin/ping6';
						} elseif (file_exists('/usr/sbin/ping6')) {
							$ping_path = '/usr/sbin/ping6';
						} else {
							$ping_path = '/bin/ping6';
						}

						$result = shell_exec($ping_path . ' -W ' . ceil($this->timeout/1000) . ' -c ' . $this->retries . ' -p ' . $pattern . ' ' . cacti_escapeshellarg($this->host['hostname']));
					}
				}
			}

			if (strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN') {
				$position = strpos($result, 'min/avg/max');

				if ($position > 0) {
					$output  = trim(str_replace(' ms', '', substr($result, $position)));
					$pieces  = explode('=', $output);
					$results = explode('/', $pieces[1]);

					$this->ping_status = $results[1];
					$this->ping_response = __('ICMP Ping Success (%s ms)', $results[1]);

					return true;
				} else {
					$this->ping_status = 'down';
					$this->ping_response = __('ICMP ping Timed out');

					return false;
				}
			} else {
				$position = strpos($result, 'Minimum');

				if ($position > 0) {
					$output  = trim(substr($result, $position));
					$pieces  = explode(',', $output);
					$results = explode('=', $pieces[2]);

					$this->ping_status = trim(str_replace('ms', '', $results[1]));
					$this->ping_response = __('ICMP Ping Success (%s ms)', $this->ping_status);

					return true;
				} else {
					$this->ping_status = 'down';
					$this->ping_response = __('ICMP ping Timed out');

					return false;
				}
			}
		} else {
			$this->ping_status   = 'down';
			$this->ping_response = __('Destination address not specified');

			return false;
		}
	}

	/**
	 * Handles the seteuid. Used as part of Cacti's lib functionality.
	 *
	 * @return int The resulting integer value.
	 */
	public function seteuid() {
		global $config;
		$cacti_user = '';

		/* if we are unix, set the effective userid to root and then create */
		if (($config['cacti_server_os'] == 'unix') &&
			(function_exists('posix_getuid'))) {
			$cacti_user = posix_getuid();
			posix_seteuid(0);
		}

		return $cacti_user;
	}

	/**
	 * Handles the setuid. Used as part of Cacti's lib functionality.
	 *
	 * @param int $cacti_poller_account The cacti poller account.
	 *
	 * @return void No value is returned.
	 */
	public function setuid($cacti_poller_account) {
		global $config;

		/* if we are unix, set the effective userid to root and then create */
		if (($config['cacti_server_os'] == 'unix') &&
			(function_exists('posix_getuid'))) {
			posix_seteuid($cacti_poller_account);
		}
	}

	/**
	 * Handles the ping SNMP. Used as part of Cacti's lib functionality.
	 *
	 * @return mixed The result of the operation, or false on failure.
	 */
	public function ping_snmp() {
		/* initialize variables */
		$this->snmp_status   = 'down';
		$this->snmp_response = 'Device did not respond to SNMP';
		$output              = '';

		/* get start time */
		$this->start_time();

		/* by default, we look at sysUptime */
		if ($this->avail_method == AVAIL_SNMP_GET_NEXT) {
			$oid = '.1.3.6.1.2.1.1.3.0';
		} elseif ($this->avail_method == AVAIL_SNMP_GET_SYSDESC) {
			$oid = '.1.3.6.1.2.1.1.1.0';
		} else {
			$oid = '.1.3.6.1.2.1.1.3.0';
		}

		/* Phase 1 (snmp3_get test): run the SNMPv3 availability check through the
		   procedural cacti_snmp_get()/getnext() path (snmp_get_method -> snmp3_get)
		   instead of the SNMP class session, so an unsupported privacy protocol is
		   caught and can fall back to the Net-SNMP binary rather than raising an
		   uncaught ValueError in SNMP::setSecurity(). */
		$result = $this->get_snmp_result($oid);
		if (!$result && $oid == '.1.3.6.1.2.1.1.3.0') {
			$result = $this->get_snmp_result('.1.3.6.1.6.3.10.2.1.3.0');
		}

		return $result;
	}

	/**
	 * Retrieves the SNMP result. Used as part of Cacti's lib functionality.
	 *
	 * @param string $oid The OID.
	 *
	 * @return bool True on success, false otherwise.
	 */
	public function get_snmp_result($oid) {
		$h = $this->host;

		/* getnext does not work in php versions less than 5 */
		if (($this->avail_method == AVAIL_SNMP_GET_NEXT) &&
			(version_compare('5', phpversion(), '<'))) {
			$output = cacti_snmp_getnext($h['hostname'], $h['snmp_community'], $oid,
				$h['snmp_version'], $h['snmp_username'], $h['snmp_password'],
				$h['snmp_auth_protocol'], $h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],
				$h['snmp_context'], $h['snmp_port'], $h['snmp_timeout'], $this->retries,
				'SNMP', $h['snmp_engine_id']);
		} else {
			$output = cacti_snmp_get($h['hostname'], $h['snmp_community'], $oid,
				$h['snmp_version'], $h['snmp_username'], $h['snmp_password'],
				$h['snmp_auth_protocol'], $h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],
				$h['snmp_context'], $h['snmp_port'], $h['snmp_timeout'], $this->retries,
				'SNMP', $h['snmp_engine_id']);
		}

		/* determine total time +- ~10% */
		$this->time = $this->get_time($this->precision);

		/* check result for uptime */
		if ($output !== false && $output != 'U' && strlen($output)) {
			/* calculate total time */
			$this->snmp_status   = $this->time*1000;
			$this->snmp_response = 'Device responded to SNMP';

			return true;
		} else {
			$this->snmp_status   = 'down';
			$this->snmp_response = 'Device did not respond to SNMP';

			return false;
		}
	} /* ping_snmp */

	/**
	 * Handles the ping UDP. Used as part of Cacti's lib functionality.
	 *
	 * @return bool True on success, false otherwise.
	 */
	public function ping_udp() {
		$this->set_ping_error_handler();

		/* hostname must be nonblank */
		if ($this->host['hostname'] != '') {
			/* initialize variables */
			$this->ping_status   = 'down';
			$this->ping_response = __('default');

			/* establish timeout variables */
			$to_sec  = floor($this->timeout/1000);
			$to_usec = ($this->timeout%1000)*1000;

			/* clean up hostname if specifying snmp_transport */
			$this->host['hostname'] = $this->strip_ip_address($this->host['hostname']);

			/* determine the host's ip address */
			if ($this->is_ipaddress($this->host['hostname'])) {
				$host_ip = $this->host['hostname'];
			} else {
				$host_ip = cacti_gethostbyname($this->host['hostname']);

				if (!$this->is_ipaddress($host_ip)) {
					cacti_log('WARNING: UDP Ping Error: cacti_gethostbyname failed for ' . $this->host['hostname']);
					$this->ping_response = 'UDP Ping Error: cacti_gethostbyname failed for ' . html_escape($this->host['hostname']);
					$this->restore_cacti_error_handler();

					return false;
				}
			}

 			/* initialize the socket */
			if (strpos($host_ip, ':') !== false) {
				if (defined('AF_INET6')) {
					if (version_compare(PHP_VERSION, '5.5.4', '<')) {
						$this->ping_response = __('Please upgrade to PHP 5.5.4+ for IPv6 support!');
						$this->ping_status   = 'down';
						$this->restore_cacti_error_handler();

						return false;
					} else {
						$this->socket = socket_create(AF_INET6, SOCK_DGRAM, SOL_UDP);
					}
				} else {
					$this->ping_response = __('Please upgrade to PHP 5.5.4+ for IPv6 support!');
					$this->ping_status   = 'down';
					$this->restore_cacti_error_handler();

					return false;
				}
			} else {
				$this->socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
			}

			socket_set_option($this->socket, SOL_SOCKET, SO_RCVTIMEO, array('sec' => $to_sec, 'usec' => $to_usec));
			socket_set_option($this->socket, SOL_SOCKET, SO_SNDTIMEO, array('sec' => $to_sec, 'usec' => $to_usec));

			if (!socket_connect($this->socket, $host_ip, $this->port)) {
				$this->ping_response = __('UDP ping error: %s', socket_strerror(socket_last_error($this->socket)));
				$this->ping_status   = 'down';
				$this->close_socket();
				$this->restore_cacti_error_handler();

				return false;
			}

			/* format packet */
			$this->build_udp_packet();

			$error = '';
			$retry_count = 0;
			while (true) {
				if ($retry_count >= $this->retries) {
					$this->ping_status = 'down';
					$this->ping_response = __('UDP ping error: %s', $error);
					$this->close_socket();
					$this->restore_cacti_error_handler();

					return false;
				}

				/* get start time */
				$this->start_time();

				/* write to the socket */
				socket_write($this->socket, $this->request, $this->request_len);

				/* get the socket response */
				$r = array($this->socket);
				$w = array($this->socket);
				$f = array($this->socket);

				$num_changed_sockets = socket_select($r, $w, $f, $to_sec, $to_usec);

				if ($num_changed_sockets === false) {
					$error = 'UDP ping: socket_select(), reason: ' . socket_strerror(socket_last_error($this->socket));
				} else {
					switch($num_changed_sockets) {
					case 2: /* response received, so host is available */
					case 1:
						/* get packet response */
						//$code = socket_recv($this->socket, $this->reply, 256, 0);
						$code = socket_recv($this->socket, $this->reply, 256, 0);

						/* get the end time after the packet was received */
						$this->time = $this->get_time($this->precision);

						$errno = socket_last_error($this->socket);
						socket_clear_error($this->socket);
						if (($code == -1 || empty($code)) &&
							($errno == EHOSTUNREACH || $errno == ECONNRESET || $errno == ECONNREFUSED)) {

							/* set the return message */
							$this->ping_status = $this->time * 1000;
							$this->ping_response = __('UDP Ping Success (%s ms)', $this->time*1000);

							$this->close_socket();
							$this->restore_cacti_error_handler();

							return true;
						} else {
							$error = socket_strerror($errno);
						}

						break;
					case 0:
						/* timeout */
						$error = 'timeout';

						break;
					}
				}

				$retry_count++;
			}
		} else {
			$this->ping_response = __('Destination address not specified');
			$this->ping_status   = 'down';
			$this->restore_cacti_error_handler();

			return false;
		}
	} /* end ping_udp */

	/**
	 * Handles the ping TCP. Used as part of Cacti's lib functionality.
	 *
	 * @return bool True on success, false otherwise.
	 */
	public function ping_tcp() {
		$this->set_ping_error_handler();

		/* hostname must be nonblank */
		if ($this->host['hostname'] != '') {
			/* initialize variables */
			$this->ping_status   = 'down';
			$this->ping_response = __('default');

			/* establish timeout variables */
			$to_sec  = floor($this->timeout/1000);
			$to_usec = ($this->timeout%1000)*1000;

			/* clean up hostname if specifying snmp_transport */
			$this->host['hostname'] = $this->strip_ip_address($this->host['hostname']);

			/* determine the host's ip address */
			if ($this->is_ipaddress($this->host['hostname'])) {
				$host_ip = $this->host['hostname'];
			} else {
				$host_ip = cacti_gethostbyname($this->host['hostname']);

				if (!$this->is_ipaddress($host_ip)) {
					cacti_log('WARNING: TCP Ping Error: cacti_gethostbyname failed for ' . $this->host['hostname']);
					$this->ping_response = 'TCP Ping Error: cacti_gethostbyname failed for ' . html_escape($this->host['hostname']);
					$this->restore_cacti_error_handler();

					return false;
				}
			}

			/* initialize the socket */
			if (strpos($host_ip, ':') !== false) {
				if (defined('AF_INET6')) {
					if (version_compare(PHP_VERSION, '5.5.4', '<')) {
						$this->ping_response = __('Please upgrade to PHP 5.5.4+ for IPv6 support!');
						$this->ping_status   = 'down';
						$this->restore_cacti_error_handler();

						return false;
					} else {
						$this->socket = socket_create(AF_INET6, SOCK_STREAM, SOL_TCP);
					}
				} else {
					$this->ping_response = __('Please upgrade to PHP 5.5.4+ for IPv6 support!');
					$this->ping_status   = 'down';
					$this->restore_cacti_error_handler();

					return false;
				}
			} else {
				$this->socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
			}

			while (1) {
				/* set start time */
				$this->start_time();

				socket_set_block($this->socket);
				socket_set_option($this->socket, SOL_SOCKET, SO_RCVTIMEO, array('sec' => $to_sec, 'usec' => $to_usec));
				socket_set_option($this->socket, SOL_SOCKET, SO_SNDTIMEO, array('sec' => $to_sec, 'usec' => $to_usec));

				socket_connect($this->socket, $host_ip, $this->port);

				$errno = socket_last_error($this->socket);

				/* a failed address lookup leaves a negative error number */
				if ($errno != 0) {
					if ($errno == 111 && $this->ping_type == PING_TCP_CLOSED) {
						$this->time = $this->get_time($this->precision);
						$this->ping_status   = 'up';
						$this->ping_response = __('TCP Ping Success Connection Refused (%s ms)', $this->time*1000);
						$this->ping_status   = $this->time*1000;
					} else {
						$this->ping_response = __('TCP Ping Failed: socket_connect(), reason: %s', socket_strerror($errno));
						$this->ping_status   = 'down';
					}

					socket_clear_error($this->socket);

					$this->close_socket();
					$this->restore_cacti_error_handler();

					if ($this->ping_status == 'down') {
						return false;
					} else {
						return true;
					}
				}

				$r = array($this->socket);
				$w = array($this->socket);
				$f = array($this->socket);

				$num_changed_sockets = socket_select($r, $w, $f, $to_sec, $to_usec);

				if ($num_changed_sockets === false) {
					$this->ping_response = __('TCP Ping Failed: socket_select() failed, reason: %s', socket_strerror(socket_last_error()));
					$this->ping_status   = 'down';

					$this->close_socket();
					$this->restore_cacti_error_handler();

					return false;
				} else {
					switch($num_changed_sockets) {
					case 2: /* response received, so host is available */
					case 1:
						/* connected, so calculate the total time and return */
						$this->time = $this->get_time($this->precision);

						if (($this->time*1000) <= $this->timeout) {
							$this->ping_response = __('TCP Ping Success (%s ms)', $this->time*1000);
							$this->ping_status   = $this->time*1000;
						}

						$this->close_socket();
						$this->restore_cacti_error_handler();

						return true;
					case 0:
						/* timeout */
						$this->ping_response = __('TCP ping timed out');
						$this->ping_status   = 'down';

						$this->close_socket();
						$this->restore_cacti_error_handler();

						return false;
					}
				}
			}
		} else {
			$this->ping_response = __('Destination address not specified');
			$this->ping_status   = 'down';
			$this->restore_cacti_error_handler();

			return false;
		}
	} /* end ping_tcp */

	/**
	 * Handles the ping. Used as part of Cacti's lib functionality.
	 *
	 * @param int $avail_method The avail method.
	 * @param int $ping_type The ping type.
	 * @param int $timeout The timeout.
	 * @param int $retries The retries.
	 *
	 * @return bool True on success, false otherwise.
	 */
	public function ping($avail_method = AVAIL_SNMP_AND_PING, $ping_type = PING_ICMP, $timeout=500, $retries=3) {
		$this->set_ping_error_handler();

		/* initialize variables */
		$ping_ping = true;
		$ping_snmp = true;

		$this->ping_status   = 'down';
		$this->ping_response = __('Ping not performed due to setting.');
		$this->ping_type     = $ping_type;
		$this->snmp_status   = 'down';
		$this->snmp_response = 'SNMP not performed due to setting or ping result.';
		$this->avail_method  = $avail_method;

		/* short circuit for availability none */
		if ($avail_method == AVAIL_NONE) {
			$this->ping_status = '0.00';
			$this->restore_cacti_error_handler();

			return true;
		}

		$sockets_fallback = false;
		if ((!function_exists('socket_create')) && ($avail_method != AVAIL_NONE)) {
			$sockets_fallback = true;
			$avail_method = AVAIL_SNMP;
			cacti_log('WARNING: sockets support not enabled in PHP, falling back to SNMP ping');
		}

		/* SECURITY: Enforce strict integer casting to prevent string-to-int
		 * loose comparison bypasses leading to OS command injection */
		$retries = (int)$retries;
		$timeout = (int)$timeout;

		if (($retries <= 0) || ($retries > 5)) {
			$this->retries = 2;
		} else {
			$this->retries = $retries;
		}

		if ($timeout <= 0) {
			$this->timeout = 500;
		} else {
			$this->timeout = $timeout;
		}

		/* decimal precision is 0.0000 */
		$this->precision = 5;

		/* snmp pinging has been selected at a minimum */
		$ping_result = false;
		$snmp_result = false;

		/* icmp/udp ping test */
		if (($avail_method == AVAIL_SNMP_AND_PING) ||
			($avail_method == AVAIL_SNMP_OR_PING) ||
			($avail_method == AVAIL_PING)) {
			/* the network pings take the transport and port off the hostname, which SNMP needs */
			$hostname = $this->host['hostname'] ?? '';

			if ($ping_type == PING_ICMP) {
				$ping_result = $this->ping_icmp();
			} elseif ($ping_type == PING_UDP) {
				$ping_result = $this->ping_udp();
			} elseif ($ping_type == PING_TCP || $ping_type == PING_TCP_CLOSED) {
				$ping_result = $this->ping_tcp();
			}

			$this->host['hostname'] = $hostname;
		}

		/* snmp test */
		if (($avail_method == AVAIL_SNMP) ||
		   ($avail_method == AVAIL_SNMP_GET_SYSDESC) ||
		   ($avail_method == AVAIL_SNMP_GET_NEXT) ||
		   ($avail_method == AVAIL_SNMP_AND_PING) ||
		   ($avail_method == AVAIL_SNMP_OR_PING)) {

			/* If we are in AND mode and already have a failed ping result, we don't need SNMP */
			if (!$ping_result && $avail_method == AVAIL_SNMP_AND_PING) {
				$snmp_result = $ping_result;
			} else {
				$have_snmp = (strlen($this->host['snmp_community'] ?? '') > 0 || ($this->host['snmp_version'] ?? 0) >= 3);

				if ($have_snmp && !($avail_method == AVAIL_SNMP_OR_PING && $ping_result)) {
					/* Run the real SNMP test whenever a community (or v3) is configured. In OR
					 * mode this includes the case where the ping failed, so an unreachable host
					 * is only reported up if SNMP actually responds. */
					$snmp_result = $this->ping_snmp();
				} elseif ($sockets_fallback && !$have_snmp) {
					/* SNMP was forced by the missing-socket fallback and no community is
					 * configured: there is nothing to test, so do not report the host up. */
					$snmp_result = false;
				} else {
					/* Nothing to test against (a v1/v2 host with no snmp_community, or an OR-mode
					 * host already proven up by a successful ping): assume up as before. */
					$snmp_result = true;
					$this->snmp_status = 0.000;
				}
			}
		}

		$this->restore_cacti_error_handler();

		switch ($avail_method) {
			case AVAIL_SNMP_OR_PING:
				return ($snmp_result || $ping_result);
			case AVAIL_SNMP_AND_PING:
				return ($snmp_result && $ping_result);
			case AVAIL_SNMP:
			case AVAIL_SNMP_GET_NEXT:
			case AVAIL_SNMP_GET_SYSDESC:
				return $snmp_result;
			case AVAIL_PING:
				return $ping_result;
			default:
				return false;
		}
	} /* end_ping */

	/**
	 * Determines whether ipaddress. Used as part of Cacti's lib functionality.
	 *
	 * @param string $ip_address The IP address.
	 *
	 * @return bool True on success, false otherwise.
	 */
	public function is_ipaddress($ip_address = '') {
		if (!is_string($ip_address) || $ip_address === '') {
			return false;
		}

		/* Strip IPv6 Scope ID (Zone Index) for validation, as
		   filter_var rejects valid link-local addresses like fe80::1%eth0 */
		$clean_ip = $ip_address;
		$has_zone = false;
		if (strpos($clean_ip, '%') !== false) {
			$parts = explode('%', $clean_ip, 2);
			$clean_ip = $parts[0];
			$zone_id  = $parts[1];
			if (preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $zone_id) !== 1) {
				return false;
			}
			$has_zone = true;
		}

		/* check for ipv4/v6 */
		if (function_exists('filter_var')) {
			$flags = $has_zone ? FILTER_FLAG_IPV6 : 0;
			if (filter_var($clean_ip, FILTER_VALIDATE_IP, $flags) !== false) {
				return true;
			} else {
				return false;
			}
		} elseif (@inet_pton($clean_ip) !== false) {
			if ($has_zone && strpos($clean_ip, ':') === false) {
				return false;
			}
			return true;
		} else {
			return false;
		}
	}

	/**
	 * Handles the strip IP address. Used as part of Cacti's lib functionality.
	 *
	 * @param string $ip_address The IP address.
	 *
	 * @return string The resulting string.
	 */
	public function strip_ip_address($ip_address) {
		/* clean up hostname if specifying snmp_transport, in any letter case, as the SNMP
		   functions accept it */
		if (preg_match('/^(udp6?|tcp6?):(.*)$/i', trim((string) $ip_address), $matches)) {
			$ip_address = $matches[2];

			/* the SNMP port a target such as tcp:192.0.2.1:1161 carries is no part of the address */
			if (strpos($ip_address, '[') === false && substr_count($ip_address, ':') == 1) {
				$ip_address = explode(':', $ip_address)[0];
			}
		}

		if (strpos($ip_address, '[') !== false) {
			$parts = explode(']', $ip_address);
			$ip_address = trim($parts[0], '[');
		}

		return $ip_address;
	}
}

