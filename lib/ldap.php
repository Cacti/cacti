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

/*
LDAP functions
*/

/* cacti_ldap_auth
  @arg $username - username of the user
  @arg $password - password of the user
  @arg $dn - LDAP DN for binding
  @arg $host - Hostname or IP of LDAP server, Default = Configured settings value
  @arg $port - Port of the LDAP server uses, Default = Configured settings value
  @arg $port_ssl - Port of the LDAP server uses for SSL, Default = Configured settings value
  @arg $version - '2' or '3', LDAP protocol version, Default = Configured settings value
  @arg $encryption - '0' None, '1' SSL, '2' TLS, Default = Configured settings value
  @arg $referrals - '0' Referrals from server are ignored, '1' Referrals from server are processed, Default = Configured setting value
  @arg $group_require - '0' Group membership is not required, '1' Group membership is required
  @arg $group_dn - LDAP Group DN
  @arg $group_attrib - Name of the LDAP Attrib that contains members
  @arg $group_require - '1' DN or '2' Username, user group member ship type

  @return - array of values
    'error_num' = error number returned
    'error_text' = error text

Error codes:

#	Text
==============================================================
0	Authentication Success
1	Authentication Failure
2	No username defined
3	Protocol error, unable to set version
4	Unable to set referrals option
5	Protocol error, unable to start TLS communications
6	Unable to create LDAP object
7	Protocol error
8	Insufficient access
9	Unable to connect to server
10	Timeout
11	General bind error
12	Group DN not found
99	PHP LDAP not enabled

*/
/**
 * Cacti_ldap_auth. Used as part of Cacti's lib functionality.
 *
 * @param string $username Username of the user.
 * @param string $password Password of the user.
 * @param string $dn LDAP DN for binding.
 * @param string $host Hostname or IP of LDAP server, Default = Configured settings value.
 * @param int $port Port of the LDAP server uses, Default = Configured settings value.
 * @param int $port_ssl Port of the LDAP server uses for SSL, Default = Configured settings value.
 * @param int $version '2' or '3', LDAP protocol version, Default = Configured settings value.
 * @param int $encryption '0' None, '1' SSL, '2' TLS, Default = Configured settings value.
 * @param int $referrals '0' Referrals from server are ignored, '1' Referrals from server are
 *   processed, Default = Configured setting value.
 * @param mixed $group_require '0' Group membership is not required, '1' Group membership is
 *   required '1' DN or '2' Username, user group member ship type.
 * @param string $group_dn LDAP Group DN.
 * @param string $group_attrib Name of the LDAP Attrib that contains members.
 * @param int $group_member_type The group member type.
 *
 * @return array Of values 'error_num' = error number returned 'error_text' = error text Error
 *   codes: # Text ============================================================== 0 Authentication
 *   Success 1 Authentication Failure 2 No username defined 3 Protocol error, unable to set version
 *   4 Unable to set referrals option 5 Protocol error, unable to start TLS communications 6 Unable
 *   to create LDAP object 7 Protocol error 8 Insufficient access 9 Unable to connect to server 10
 *   Timeout 11 General bind error 12 Group DN not found 99 PHP LDAP not enabled.
 *
 * @deprecated: 1.3
 */
function cacti_ldap_auth($username, $password = '', $dn = '', $host = '', $port = '', $port_ssl = '', $version = '',
	$encryption = '', $referrals = '', $group_require = '', $group_dn = '', $group_attrib = '', $group_member_type = '') {

	$ldap = new Ldap;

	if (!empty($username))          $ldap->username          = $username;
	if (!empty($password))          $ldap->password          = $password;
	if (!empty($dn))                $ldap->dn                = $dn;
	if (!empty($host))              $ldap->host              = $host;
	if (!empty($port))              $ldap->port              = $port;
	if (!empty($port_ssl))          $ldap->port_ssl          = $port_ssl;
	if (!empty($version))           $ldap->version           = $version;
	if (!empty($encryption))        $ldap->encryption        = $encryption;
	if (!empty($referrals))         $ldap->referrals         = $referrals;
	if (!empty($group_require))     $ldap->group_require     = $group_require;
	if (!empty($group_dn))          $ldap->group_dn          = $group_dn;
	if (!empty($group_attrib))      $ldap->group_attrib      = $group_attrib;
	if (!empty($group_member_type)) $ldap->group_member_type = $group_member_type;

	/* If the server list is a space delimited set of servers
	 * process each server until you get a bind, or fail
	 */
	$ldap_servers = preg_split('/\s+/', $ldap->host);
	$answer       = null;
	$accepted     = null;

	foreach($ldap_servers as $ldap_server) {
		/* an attempt decodes the credentials in place and keeps a connection
		 * that failed to start, so every server gets its own copy
		 */
		$server_ldap       = clone $ldap;
		$server_ldap->host = $ldap_server;

		$response = $server_ldap->Authenticate();

		if ($response['error_num'] == 0) {
			return $response;
		}

		/* a server that was reached accepted the password but the required
		 * group was not confirmed (8 or 12, marked 'bound'), or it refused
		 * the bind (1, or 8 for access): when no server signs the user in,
		 * an accepted password decides the login in any order of the list,
		 * then the last refused bind, and only then another server's failure
		 */
		if (!empty($response['bound'])) {
			$accepted = $response;
		} elseif (in_array((int) $response['error_num'], [1, 8], true)) {
			$answer = $response;
		}
	}

	return $accepted ?? $answer ?? $response;
}

/* cacti_ldap_search_dn
  @arg $username - username to search for in the LDAP directory
  @arg $dn - configured LDAP DN for binding, '<username>' will be replaced with $username
  @arg $host - Hostname or IP of LDAP server, Default = Configured settings value
  @arg $port - Port of the LDAP server uses, Default = Configured settings value
  @arg $port_ssl - Port of the LDAP server uses for SSL, Default = Configured settings value
  @arg $version - '2' or '3', LDAP protocol version, Default = Configured settings value
  @arg $encryption - '0' None, '1' SSL, '2' TLS, Default = Configured settings value
  @arg $referrals - '0' Referrals from server are ignored, '1' Referrals from server are processed, Default = Configured setting value
  @arg $mode - '0' No Searching, '1' Anonymous Searching, '2' Specific Searching, Default = Configured settings value
  @arg $search_base - Search base DN, Default = Configured settings value
  @arg $search_filter - Filter to find the user, Default = Configured settings value
  @arg $specific_dn - DN for binding to perform user search, Default = Configured settings value
  @arg $specific_password - Password for binding to perform user search, Default - Configured settings value

  @return - array of values
    'error_num' = error number returned
    'error_text' = error text
    'dn' = found dn of user

Error codes:

#	Text
==============================================================
0	Authentication Success
1	No username defined
2	Unable to create LDAP connection object
3	Unable to find users DN
4	Protocol error, unable to set version
5	Protocol error, unable to start TLS communications
6	Protocol error
7	Invalid credential
8	Insufficient access
9	Unable to connect to server
10	Timeout
11	General bind error
12	Unable to set referrals option
13	More than one matching user found
14	Specific DN and Password required
15	Unable to find user from DN
99	PHP LDAP not enabled

The numbers above predate the LdapError constants.  Ldap::Search() returns
an LdapError constant; auth_ldap_directory_failed() in lib/auth.php lists
each one and how a login treats it.  A search that could not run
(LdapError::SearchFailed) is a directory error, while a search that ran and
found nobody (LdapError::SearchFoundNoUserDN) is a per-username outcome.

*/
/**
 * Cacti_ldap_search_dn. Used as part of Cacti's lib functionality.
 *
 * @param string $username Username to search for in the LDAP directory.
 * @param string $dn Configured LDAP DN for binding, '<username>' will be replaced with $username.
 * @param string $host Hostname or IP of LDAP server, Default = Configured settings value.
 * @param int $port Port of the LDAP server uses, Default = Configured settings value.
 * @param int $port_ssl Port of the LDAP server uses for SSL, Default = Configured settings value.
 * @param int $version '2' or '3', LDAP protocol version, Default = Configured settings value.
 * @param int $encryption '0' None, '1' SSL, '2' TLS, Default = Configured settings value.
 * @param int $referrals '0' Referrals from server are ignored, '1' Referrals from server are
 *   processed, Default = Configured setting value.
 * @param int $mode '0' No Searching, '1' Anonymous Searching, '2' Specific Searching, Default =
 *   Configured settings value.
 * @param string $search_base Search base DN, Default = Configured settings value.
 * @param string $search_filter Filter to find the user, Default = Configured settings value.
 * @param string $specific_dn DN for binding to perform user search, Default = Configured settings
 *   value.
 * @param string $specific_password Password for binding to perform user search, Default -
 *   Configured settings value.
 *
 * @return array Of values 'error_num' = error number returned 'error_text' = error text 'dn' =
 *   found dn of user Error codes: # Text
 *   ============================================================== 0 Authentication Success 1 No
 *   username defined 2 Unable to create LDAP connection object 3 Unable to find users DN 4 Protocol
 *   error, unable to set version 5 Protocol error, unable to start TLS communications 6 Protocol
 *   error 7 Invalid credential 8 Insufficient access 9 Unable to connect to server 10 Timeout 11
 *   General bind error 12 Unable to set referrals option 13 More than one matching user found 14
 *   Specific DN and Password required 15 Unable to find user from DN 99 PHP LDAP not enabled.
 *
 * @deprecated: 1.3
 */
function cacti_ldap_search_dn($username, $dn = '', $host = '', $port = '', $port_ssl = '', $version = '', $encryption = '',
	$referrals = '', $mode = '', $search_base = '', $search_filter = '', $specific_dn = '', $specific_password = '') {

	$ldap = new Ldap;

	if (!empty($username))          $ldap->username          = $username;
	if (!empty($dn))                $ldap->dn                = $dn;
	if (!empty($host))              $ldap->host              = $host;
	if (!empty($port))              $ldap->port              = $port;
	if (!empty($port_ssl))          $ldap->port_ssl          = $port_ssl;
	if (!empty($version))           $ldap->version           = $version;
	if (!empty($encryption))        $ldap->encryption        = $encryption;
	if (!empty($referrals))         $ldap->referrals         = $referrals;
	if (!empty($mode))              $ldap->mode              = $mode;
	if (!empty($search_base))       $ldap->search_base       = $search_base;
	if (!empty($search_filter))     $ldap->search_filter     = $search_filter;
	if (!empty($specific_dn))       $ldap->specific_dn       = $specific_dn;
	if (!empty($specific_password)) $ldap->specific_password = $specific_password;

	/* If the server list is a space delimited set of servers
	 * process each server until you get a bind, or fail
	 */
	$ldap_servers = preg_split('/\s+/', $ldap->host);
	$answer       = null;

	foreach($ldap_servers as $ldap_server) {
		/* an attempt decodes the credentials in place and keeps a connection
		 * that failed to start, so every server gets its own copy
		 */
		$server_ldap       = clone $ldap;
		$server_ldap->host = $ldap_server;

		$response = $server_ldap->Search();

		if ($response['error_num'] == 0) {
			return $response;
		}

		/* a server that was reached found more than one entry (13) or none
		 * (15): when no server finds the user, the last such answer decides
		 * the login, not another server's failure
		 */
		if (in_array((int) $response['error_num'], [13, 15], true)) {
			$answer = $response;
		}
	}

	return $answer === null ? $response : $answer;
}

/* cacti_ldap_search_cn
  @arg $username - username to search for in the LDAP directory
  @arg $cn - array of CN to search on LDAP
  @arg $dn - configured LDAP DN for binding, '<username>' will be replaced with $username
  @arg $host - Hostname or IP of LDAP server, Default = Configured settings value
  @arg $port - Port of the LDAP server uses, Default = Configured settings value
  @arg $port_ssl - Port of the LDAP server uses for SSL, Default = Configured settings value
  @arg $version - '2' or '3', LDAP protocol version, Default = Configured settings value
  @arg $encryption - '0' None, '1' SSL, '2' TLS, Default = Configured settings value
  @arg $referrals - '0' Referrals from server are ignored, '1' Referrals from server are processed, Default = Configured setting value
  @arg $mode - '0' No Searching, '1' Anonymous Searching, '2' Specific Searching, Default = Configured settings value
  @arg $search_base - Search base DN, Default = Configured settings value
  @arg $search_filter - Filter to find the user, Default = Configured settings value
  @arg $specific_dn - DN for binding to perform user search, Default = Configured settings value
  @arg $specific_password - Password for binding to perform user search, Default - Configured settings value
  @return - array of values
    'cn' = array of values
    'error_num' = error number returned
    'error_text' = error text
    'dn' = found dn of user
Error codes:
#       Text
==============================================================
0       User found
1       No username defined
2       Unable to create LDAP connection object
3       Unable to find users DN
4       Protocol error, unable to set version
5       Protocol error, unable to start TLS communications
6       Protocol error
7       Invalid credential
8       Insufficient access
9       Unable to connect to server
10      Timeout
11      General bind error
12      Unable to set referrals option
13      More than one matching user found
14      Specific DN and Password required
15      CN unknown on LDAP
99      PHP LDAP not enabled
*/
/**
 * Cacti_ldap_search_cn. Used as part of Cacti's lib functionality.
 *
 * @param string $username Username to search for in the LDAP directory.
 * @param array $cn Array of CN to search on LDAP.
 * @param string $dn Configured LDAP DN for binding, '<username>' will be replaced with $username.
 * @param string $host Hostname or IP of LDAP server, Default = Configured settings value.
 * @param int $port Port of the LDAP server uses, Default = Configured settings value.
 * @param int $port_ssl Port of the LDAP server uses for SSL, Default = Configured settings value.
 * @param int $version '2' or '3', LDAP protocol version, Default = Configured settings value.
 * @param int $encryption '0' None, '1' SSL, '2' TLS, Default = Configured settings value.
 * @param int $referrals '0' Referrals from server are ignored, '1' Referrals from server are
 *   processed, Default = Configured setting value.
 * @param int $mode '0' No Searching, '1' Anonymous Searching, '2' Specific Searching, Default =
 *   Configured settings value.
 * @param string $search_base Search base DN, Default = Configured settings value.
 * @param string $search_filter Filter to find the user, Default = Configured settings value.
 * @param string $specific_dn DN for binding to perform user search, Default = Configured settings
 *   value.
 * @param string $specific_password Password for binding to perform user search, Default -
 *   Configured settings value.
 *
 * @return array Of values 'cn' = array of values 'error_num' = error number returned 'error_text'
 *   = error text 'dn' = found dn of user Error codes: # Text
 *   ============================================================== 0 User found 1 No username
 *   defined 2 Unable to create LDAP connection object 3 Unable to find users DN 4 Protocol error,
 *   unable to set version 5 Protocol error, unable to start TLS communications 6 Protocol error 7
 *   Invalid credential 8 Insufficient access 9 Unable to connect to server 10 Timeout 11 General
 *   bind error 12 Unable to set referrals option 13 More than one matching user found 14 Specific
 *   DN and Password required 15 CN unknown on LDAP 99 PHP LDAP not enabled.
 *
 * @deprecated: 1.3
 */
function cacti_ldap_search_cn($username, $cn = array(), $dn = '', $host = '', $port = '', $port_ssl = '', $version = '', $encryption = '',
	$referrals = '', $mode = '', $search_base = '', $search_filter = '', $specific_dn = '', $specific_password = '') {

	$ldap = new Ldap;

	if (!empty($username))          $ldap->username          = $username;
	if (!empty($cn))                $ldap->cn                = $cn;
	if (!empty($dn))                $ldap->dn                = $dn;
	if (!empty($host))              $ldap->host              = $host;
	if (!empty($port))              $ldap->port              = $port;
	if (!empty($port_ssl))          $ldap->port_ssl          = $port_ssl;
	if (!empty($version))           $ldap->version           = $version;
	if (!empty($encryption))        $ldap->encryption        = $encryption;
	if (!empty($referrals))         $ldap->referrals         = $referrals;
	if (!empty($mode))              $ldap->mode              = $mode;
	if (!empty($search_base))       $ldap->search_base       = $search_base;
	if (!empty($search_filter))     $ldap->search_filter     = $search_filter;
	if (!empty($specific_dn))       $ldap->specific_dn       = $specific_dn;
	if (!empty($specific_password)) $ldap->specific_password = $specific_password;

	return $ldap->Getcn();
}

abstract class LdapError {
	const None                  = 0;
	const Success               = 0;
	const Failure               = 1;
	const UndefinedUsername     = 2;
	const ProtocolErrorVersion  = 3;
	const ProtocolErrorReferral = 4;
	const ProtocolErrorTls      = 5;
	const MissingLdapObject     = 6;
	const ProtocolErrorGeneral  = 7;
	const InsufficientAccess    = 8;
	const ConnectionUnavailable = 9;
	const ConnectionTimeout     = 10;
	const ProtocolErrorBind     = 11;
	const SearchFoundNoGroup    = 12;
	const SearchFoundMultiUser  = 13;
	const SearchFoundNoUser     = 14;
	const SearchFoundNoUserDN   = 15;
	const UndefinedDnOrPassword = 16;
	const EmptyPassword         = 17;
	const SearchFailed          = 18;
	const Disabled              = 99;

	/**
	 * Handles the geterrordetails. Used as part of Cacti's lib functionality.
	 *
	 * @param int $returnError The returnerror.
	 * @param mixed $ldapConn The ldapconn.
	 * @param string $ldapServer The ldapserver.
	 * @param int $ldapError The ldaperror.
	 *
	 * @return array An array of results.
	 */
	public static function GetErrorDetails($returnError, $ldapConn = null, $ldapServer = '', $ldapError = 0) {
		$error_num  = $returnError;
		$error_text = '';

		if ($ldapConn && $ldapError == 0) {
			$ldapError = ldap_error($ldapConn);
		}

		switch ($returnError) {
			case LdapError::None:
			case LdapError::Success:
				$error_text = __('Authentication Success');
				break;

			case LdapError::Failure:
				$error_text = __('Authentication Failure');
				break;

			case LdapError::Disabled:
				$error_text = __('PHP LDAP not enabled');
				break;

			case LdapError::UndefinedUsername:
				$error_text = __('No username defined');
				break;

			case LdapError::ProtocolErrorVersion:
				$error_text = __('Protocol Error, Unable to set version (%s) on Server (%s)', $ldapError, $ldapServer);
				break;

			case LdapError::ProtocolErrorReferral:
				$error_text = __('Protocol Error, Unable to set referrals option (%s) on Server (%s)', $ldapError, $ldapServer);
				break;

			case LdapError::ProtocolErrorTls:
				$error_text = __('Protocol Error, unable to start TLS communications (%s) on Server (%s)', $ldapError, $ldapServer);
				break;

			case LdapError::ProtocolErrorGeneral:
				$error_text = __('Protocol Error, General failure (%s)', $ldapError, $ldapServer);
				break;

			case LdapError::ProtocolErrorBind:
				$error_text = __('Protocol Error, Unable to bind, LDAP result: (%s) on Server (%s)', $ldapError, $ldapServer);
				break;

			case LdapError::ConnectionUnavailable:
				$error_text = __('Unable to Connect to Server (%s)', $ldapServer);
				break;

			case LdapError::ConnectionTimeout:
				$error_text =  __('Connection Timeout to Server (%s)', $ldapServer);
				break;

			case LdapError::InsufficientAccess:
				$error_text = __('Insufficient Access to Server (%s)', $ldapServer);
				break;

			case LdapError::SearchFoundNoGroup:
				$error_text = __('Group DN could not be found to compare on Server (%s)', $ldapServer);
				break;

			case LdapError::SearchFoundMultiUser:
				$error_text = __('More than one matching user found');
				break;

			case LdapError::SearchFoundNoUserDN:
				$error_text = __('Unable to find user from DN');
				break;

			case LdapError::SearchFoundNoUser:
				$error_text = __('Unable to find users DN');
				break;

			case LdapError::MissingLdapObject:
				$error_text = __('Unable to create LDAP connection object to Server (%s)', $ldapServer);
				break;

			case LdapError::UndefinedDnOrPassword:
				$error_text = __('Specific DN and Password required');
				break;

			case LdapError::EmptyPassword:
				$error_text = __('Invalid Password provided.  Login failed.');
				break;

			case LdapError::SearchFailed:
				$error_text = __('Unable to search the directory (%s) on Server (%s)', $ldapError, $ldapServer);
				break;

			default:
				$error_text = __('Unexpected error %s (Ldap Error: %s) on Server (%s)', $returnError, $ldapError, $ldapServer);
				break;
		}

		return array(
			'error_num'  => $error_num,
			'error_text' => $error_text,
			'error_ldap' => $ldapError,
			'dn'         => '',
			'stack'      => cacti_debug_backtrace('', false, false)
		);
	}
}

class Ldap {
	public $dn;
	public $cn;
	public $host;
	public $username;
	public $password;
	public $port;
	public $port_ssl;
	public $version;
	public $encryption;
	public $referrals;
	public $debug;
	public $group_require;
	public $group_dn;
	public $group_attrib;
	public $group_member_type;
	public $mode;
	public $search_base;
	public $search_filter;
	public $specific_dn;
	public $specific_password;

	/**
	 * Handles the construct. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function __construct() {
		/* Initialize LDAP parameters for Authenticate */
		$this->dn         = read_config_option('ldap_dn');
		$this->host       = read_config_option('ldap_server');
		$this->port       = read_config_option('ldap_port');
		$this->port_ssl   = read_config_option('ldap_port_ssl');
		$this->version    = read_config_option('ldap_version');
		$this->encryption = read_config_option('ldap_encryption');
		$this->referrals  = read_config_option('ldap_referrals');
		$this->debug      = read_config_option('ldap_debug');

		if ($this->debug == 'on') {
			$this->debug = POLLER_VERBOSITY_LOW;
		} else {
			$this->debug = POLLER_VERBOSITY_HIGH;
		}

		if (read_config_option('ldap_group_require') == 'on') {
			$this->group_require = true;
		} else {
			$this->group_require = false;
		}

		$this->group_dn          = read_config_option('ldap_group_dn');
		$this->group_attrib      = read_config_option('ldap_group_attrib');
		$this->group_member_type = read_config_option('ldap_group_member_type');

		/* Initialize LDAP parameters for Search */
		$this->mode              = read_config_option('ldap_mode');
		$this->search_base       = read_config_option('ldap_search_base');
		$this->search_filter     = read_config_option('ldap_search_filter');
		$this->specific_dn       = read_config_option('ldap_specific_dn');
		$this->specific_password = read_config_option('ldap_specific_password');
	}

	/**
	 * Handles the destruct. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function __destruct() {
	}

	/**
	 * Handles the errorhandler. Used as part of Cacti's lib functionality.
	 *
	 * @param int $level The level.
	 * @param string $message The message.
	 * @param string $file The file.
	 * @param int $line The line.
	 * @param array $context The context.
	 *
	 * @return bool True on success, false otherwise.
	 */
	public function ErrorHandler($level, $message, $file, $line, $context = []) {
		return true;
	}

	/**
	 * Handles the setldaphandler. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function SetLdapHandler() {
		/* drop out of cactis error handler */
		restore_error_handler();

		/* set an error handler for ldap */
		set_error_handler(array($this, 'ErrorHandler'));

		cacti_session_close();
	}

	/**
	 * Handles the restorecactihandler. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function RestoreCactiHandler() {
		/* drop out of ldaps error handler */
		restore_error_handler();

		/* set an error handler for Cacti */
		set_error_handler('CactiErrorHandler');

		cacti_session_start();
	}

	/**
	 * Handles the recorderror. Used as part of Cacti's lib functionality.
	 *
	 * @param array $output The output.
	 * @param string $section The section.
	 *
	 * @return void No value is returned.
	 */
	public function RecordError($output, $section = 'LDAP') {
		$logDN = empty($output['dn']) ? '' : (', DN: ' . $output['dn']);
		cacti_log($section . ': ' . $output['error_text'] . $logDN, false, 'AUTH');
		cacti_log($section . ': ' . $output['stack'], false, 'AUTH', $this->debug);
	}

	/**
	 * Handles the connect. Used as part of Cacti's lib functionality.
	 *
	 * @return array An array of results.
	 */
	public function Connect() {
		$output    = array();
		$ldap_conn = null;

		/* function check */
		if (!function_exists('ldap_connect')) {
			return array(
				'ldap_conn' => $ldap_conn,
				'output' => LdapError::GetErrorDetails(LdapError::Disabled)
			);
		}

		/* validation */
		if (empty($this->username)) {
			return array(
				'ldap_conn' => $ldap_conn,
				'output' => LdapError::GetErrorDetails(LdapError::UndefinedUsername)
			);
		}

		/**
		 * NOTE: The next several settings must be made prior to initial LDAP connection
		 */

		/* Set debug if selective debug is enabled.  This places log data into the apache error_log */
		if (get_selective_log_level() == POLLER_VERBOSITY_DEBUG) {
			cacti_log('LDAP: Setting php-ldap into DEBUG mode.  Check your Web Server error_log for details', false, 'AUTH', $this->debug);
			ldap_set_option(null, LDAP_OPT_DEBUG_LEVEL, 7);
		}

		if (getenv('TLS_CERT') != '' && defined('LDAP_OPT_X_TLS_CERTFILE')) {
			cacti_log('NOTE: Settings TLS_CERT to ' . getenv('TLS_CERT'), false, 'AUTH', $this->debug);
			ldap_set_option(null, LDAP_OPT_X_TLS_CERTFILE, getenv('TLS_CERT'));
		}

		if (getenv('TLS_CACERT') != '' && defined('LDAP_OPT_X_TLS_CACERTFILE')) {
			cacti_log('NOTE: Settings TLS_CACERT to ' . getenv('TLS_CACERT'), false, 'AUTH', $this->debug);
			ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, getenv('TLS_CACERT'));
		}

		if (getenv('TLS_KEY') != '' && defined('LDAP_OPT_X_TLS_KEYFILE')) {
			cacti_log('NOTE: Settings TLS_KEY to ' . getenv('TLS_KEY'), false, 'AUTH', $this->debug);
			ldap_set_option(null, LDAP_OPT_X_TLS_KEYFILE, getenv('TLS_KEY'));
		}

		if (getenv('TLS_CACERTDIR') != '' && defined('LDAP_OPT_X_TLS_CACERTDIR')) {
			cacti_log('NOTE: Settings TLS_CACERTDIR to ' . getenv('TLS_CACERTDIR'), false, 'AUTH', $this->debug);
			ldap_set_option(null, LDAP_OPT_X_TLS_CACERTDIR, getenv('TLS_CACERTDIR'));
		}

		if ($this->encryption >= 1) {
			$cert = read_config_option('ldap_tls_certificate');
			if ($cert == '') {
				$cert = LDAP_OPT_X_TLS_NEVER;
			}

			// For good measure, we will use both the php function and set the environment
			switch($cert) {
				case LDAP_OPT_X_TLS_NEVER:
					cacti_log('NOTE: Setting TLS Certificate Requirement to \'never\'', false, 'AUTH', $this->debug);
					putenv('TLS_REQCERT=never');
					break;
				case LDAP_OPT_X_TLS_HARD:
					cacti_log('NOTE: Setting TLS Certificate Requirement to \'hard\'', false, 'AUTH', $this->debug);
					putenv('TLS_REQCERT=hard');
					break;
				case LDAP_OPT_X_TLS_DEMAND:
					cacti_log('NOTE: Setting TLS Certificate Requirement to \'demand\'', false, 'AUTH', $this->debug);
					putenv('TLS_REQCERT=demand');
					break;
				case LDAP_OPT_X_TLS_ALLOW:
					cacti_log('NOTE: Setting TLS Certificate Requirement to \'allow\'', false, 'AUTH', $this->debug);
					putenv('TLS_REQCERT=allow');
					break;
				case LDAP_OPT_X_TLS_TRY:
					cacti_log('NOTE: Setting TLS Certificate Requirement to \'try\'', false, 'AUTH', $this->debug);
					putenv('TLS_REQCERT=try');
					break;
			}

			ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, $cert);
		}

		// Walk through ldap servers for a valid connections
		$ldap_uri  = cacti_ldap_server_uri((string) $this->host, (int) $this->port, (int) $this->port_ssl, (int) $this->encryption);
		cacti_log('LDAP: Connect using ' . $ldap_uri, false, 'AUTH', $this->debug);
		$ldap_conn = ldap_connect($ldap_uri);

		if ($ldap_conn) {
			/* Set protocol version */
			cacti_log('LDAP: Setting protocol version to ' . $this->version, false, 'AUTH', POLLER_VERBOSITY_MEDIUM);

			if (!ldap_set_option($ldap_conn, LDAP_OPT_PROTOCOL_VERSION, $this->version)) {
				$output = LdapError::GetErrorDetails(LdapError::ProtocolErrorVersion, $ldap_conn, $this->host);
				Ldap::RecordError($output);
				ldap_close($ldap_conn);

				return array(
					'ldap_conn' => $ldap_conn,
					'output'    => $output
				);
			}

			/* set reasonable timeouts */
			$network_timeout = (int) read_config_option('ldap_network_timeout');
			if (defined('LDAP_OPT_NETWORK_TIMEOUT')) {
				cacti_log("NOTE: Setting Network Timeout to $network_timeout seconds", false, 'AUTH', $this->debug);
				ldap_set_option($ldap_conn, LDAP_OPT_NETWORK_TIMEOUT, $network_timeout);
			}

			$bind_timeout = (int) read_config_option('ldap_bind_timeout');
			if (defined('LDAP_OPT_TIMEOUT')) {
				cacti_log("NOTE: Setting Bind Timeout to $bind_timeout seconds", false, 'AUTH', $this->debug);
				ldap_set_option($ldap_conn, LDAP_OPT_TIMEOUT, $bind_timeout);
			}

			/* set referrals */
			if ($this->referrals == '0') {
				if (!ldap_set_option($ldap_conn, LDAP_OPT_REFERRALS, 0)) {
					$output = LdapError::GetErrorDetails(LdapError::ProtocolErrorReferral, $ldap_conn, $this->host);

					Ldap::RecordError($output);

					ldap_close($ldap_conn);

					return array(
						'ldap_conn' => $ldap_conn,
						'output'    => $output
					);
				}
			}

			/* start TLS if requested */
			if ($this->encryption == '2') {
				if (!ldap_start_tls($ldap_conn)) {
					$output = LdapError::GetErrorDetails(LdapError::ProtocolErrorTls, $ldap_conn, $this->host);

					Ldap::RecordError($output);

					ldap_close($ldap_conn);

					return array(
						'ldap_conn' => $ldap_conn,
						'output'    => $output
					);
				}
			}

			return array('ldap_conn' => $ldap_conn, 'output' => $output);
		} else {
			$output = LdapError::GetErrorDetails(LdapError::ConnectionUnavailable, $ldap_conn, $this->host);
			Ldap::RecordError($output);

			return array(
				'ldap_conn' => $ldap_conn,
				'output'    => $output
			);
		}
	}

	/**
	 * Handles the authenticate. Used as part of Cacti's lib functionality.
	 *
	 * @return array An array of results.
	 */
	public function Authenticate() {
		$output = array();

		/* Determine connection method and create LDAP Object */
		$this->SetLdapHandler();

		$connection = $this->Connect();

		if (cacti_sizeof($connection['output'])) {
			$this->RestoreCactiHandler();
			return $connection['output'];
		} elseif ($connection['ldap_conn'] === false) {
			$this->RestoreCactiHandler();
			return LdapError::GetErrorDetails(LdapError::MissingLdapObject, false, $this->host);
		}

		$ldap_conn = $connection['ldap_conn'];

		/* Decode username and DN-escape before substitution into template */
		$this->username = html_entity_decode($this->username, $this->GetMask(), 'UTF-8');
		$safe_username  = ldap_escape($this->username, '', LDAP_ESCAPE_DN);
		$this->password = html_entity_decode($this->password, $this->GetMask(), 'UTF-8');
		$this->dn = str_replace('<username>', $safe_username, $this->dn);

		if ($this->password == '') {
			ldap_close($ldap_conn);
			$this->RestoreCactiHandler();

			return LdapError::GetErrorDetails(LdapError::EmptyPassword);
		}

		/* Bind to the LDAP directory */
		cacti_log('LDAP: Binding with "' . $this->dn . '"', false, 'AUTH', $this->debug);
		$ldap_response = ldap_bind($ldap_conn, $this->dn, $this->password);
		if ($ldap_response) {
			if ($this->group_require == 1) {
				$ldap_group_response = false;

				/* Process group membership if required */
				if ($this->group_member_type == 1) {
					$ldap_group_response = ldap_compare($ldap_conn, $this->group_dn, $this->group_attrib, $this->dn);
					if (!$ldap_group_response) {
						$ldap_group_response = Ldap::isUserInLDAPGroup($ldap_conn, $this->search_base, $this->group_dn, $this->dn);
					}
				} elseif ($this->group_member_type == 2) {
					$ldap_group_response = $this->CompareGroupMember($ldap_conn);
				}

				if ($ldap_group_response === true) {
					/* Auth ok */
					$output = LdapError::GetErrorDetails(LdapError::Success);
				} elseif ($ldap_group_response === false) {
					$output = LdapError::GetErrorDetails(LdapError::InsufficientAccess, $ldap_conn, $this->host);

					// the password was accepted; a bind refused for access returns this error number as well
					$output['bound'] = true;

					Ldap::RecordError($output);
					ldap_close($ldap_conn);
					$this->RestoreCactiHandler();
					return $output;
				} else {
					$output          = LdapError::GetErrorDetails(LdapError::SearchFoundNoGroup, $ldap_conn, $this->host);
					$output['bound'] = true;

					Ldap::RecordError($output);
					ldap_close($ldap_conn);
					$this->RestoreCactiHandler();
					return $output;
				}
			} else {
				/* Auth ok - No group membership required */
				$output = LdapError::GetErrorDetails(LdapError::Success);
			}
		} else {
			/* unable to bind */
			$ldap_error = ldap_errno($ldap_conn);

			if ($ldap_error == 0x02) {
				/* protocol error */
				$output = LdapError::GetErrorDetails(LdapError::ProtocolErrorGeneral, $ldap_conn, $this->host);
			} elseif ($ldap_error == 0x31) {
				/* invalid credentials */
				$output = LdapError::GetErrorDetails(LdapError::Failure, $ldap_conn, $this->host);
			} elseif ($ldap_error == 0x32) {
				/* insufficient access */
				$output = LdapError::GetErrorDetails(LdapError::InsufficientAccess, $ldap_conn, $this->host);
			} elseif ($ldap_error == 0x51) {
				/* unable to connect to server */
				$output = LdapError::GetErrorDetails(LdapError::ConnectionUnavailable, $ldap_conn, $this->host);
			} elseif ($ldap_error == 0x55) {
				/* timeout */
				$output = LdapError::GetErrorDetails(LdapError::ConnectionTimeout, $ldap_conn, $this->host);
			} else {
				/* general bind error */
				$output = LdapError::GetErrorDetails(LdapError::ProtocolErrorBind, $ldap_conn, $this->host);
			}
		}

		/* Close LDAP connection */
		ldap_close($ldap_conn);

		if ($output['error_num'] > 0) {
			Ldap::RecordError($output);
		}

		$this->RestoreCactiHandler();

		return $output;
	}

	/**
	 * Check the required group, with members as user names, for the bound user.
	 *
	 * @param resource|LDAP\Connection $ldap_conn The LDAP connection the user is bound on.
	 *
	 * @return bool|int True for a member, false for anybody else, -1 on a directory error.
	 */
	protected function CompareGroupMember($ldap_conn) {
		$account   = '';
		$reason    = '';
		$member_dn = $this->ResolveGroupMemberDn($ldap_conn, $account, $reason);

		// The user name counts as well, for groups that list user names. When the entry
		// cannot be told, the server must have named the account.
		$named = $account === '' ? $reason === '' : strcasecmp($account, $this->username) === 0;

		// A server can accept a bare name that is no account name, such as a display name,
		// while Cacti signs in the account of that name. So it must name the bound entry.
		// The bind name holds the user name escaped, which can add a backslash.
		if ($account !== '' && !$named) {
			$template = str_replace(ldap_escape($this->username, '', LDAP_ESCAPE_DN), '', $this->dn);
			$named    = strpbrk($this->username . $template, '@\\') !== false;

			if (!$named && $member_dn !== '') {
				$named = $this->IsNameOfEntry($ldap_conn, $member_dn);

				if (!$named) {
					$member_dn = '';
					$reason    = 'the user name is not a name of the entry that signed in';
				}
			}
		}

		if ($member_dn !== '') {
			$response = ldap_compare($ldap_conn, $this->group_dn, $this->group_attrib, $member_dn);

			// An attribute that holds DNs can reject a plain user name as invalid syntax,
			// which is not a membership.
			if ($response === false && $named) {
				$response = ldap_compare($ldap_conn, $this->group_dn, $this->group_attrib, $this->username) === true;
			}

			return $response;
		}

		$response = $named ? ldap_compare($ldap_conn, $this->group_dn, $this->group_attrib, $this->username) : false;

		if ($response !== true) {
			cacti_log(sprintf("WARNING: LDAP group membership of user '%s' was refused on Server (%s): %s.  Bind with a full DN, for example with Specific Searching, to check the group without this search.", $this->username, $this->host, $reason !== '' ? $reason : 'no directory entry was found for the bind name'), false, 'AUTH');
		}

		return $response;
	}

	/**
	 * Check that the user name is a name of this entry: its account name, uid or cn.
	 *
	 * An account name wins: a uid or cn does not count when another entry has the
	 * user name as its account name.
	 *
	 * @param resource|LDAP\Connection $ldap_conn The LDAP connection the user is bound on.
	 * @param string $entry_dn The DN of the entry.
	 *
	 * @return bool True when the entry has that name and no other entry owns it.
	 */
	protected function IsNameOfEntry($ldap_conn, $entry_dn) {
		// the filter for the entry, and the one for another entry that owns the name
		$filters = array(
			'(sAMAccountName=<name>)' => '',
			'(uid=<name>)'            => '(sAMAccountName=<name>)',
			'(cn=<name>)'             => '(|(sAMAccountName=<name>)(uid=<name>))',
		);
		$name    = array('name' => $this->username);

		foreach ($filters as $own => $other) {
			$search = ldap_read($ldap_conn, $entry_dn, cacti_ldap_filter($own, $name), array('dn'));

			if ($search === false || ldap_count_entries($ldap_conn, $search) !== 1) {
				continue;
			}

			if ($other === '') {
				return true;
			}

			$search = ldap_search($ldap_conn, $this->search_base, cacti_ldap_filter($other, $name), array('dn'));

			return $search !== false && ldap_errno($ldap_conn) === 0 && ldap_count_entries($ldap_conn, $search) === 0;
		}

		return false;
	}

	/**
	 * Name the entry whose group membership decides the login of the bound user.
	 *
	 * A bind name that is a DN is that entry. For any other name the server is
	 * asked who is bound: it answers with a DN, or, as Active Directory does,
	 * with DOMAIN\account. Without a usable answer the bind name is looked up.
	 * A directory keeps userPrincipalName unique, so one entry with that name is
	 * the user even when the rest of the search was cut short. The uid and cn of
	 * an entry are not unique, so they count only when the search completed and
	 * found one entry.
	 *
	 * @param resource|LDAP\Connection $ldap_conn The LDAP connection the user is bound on.
	 * @param string $account Set to the account name or DN when the server names one.
	 * @param string $reason Set when the entry cannot be told.
	 *
	 * @return string The DN, or '' when no entry was found or it cannot be told.
	 */
	protected function ResolveGroupMemberDn($ldap_conn, &$account, &$reason) {
		$parts = ldap_explode_dn($this->dn, 0);

		if (is_array($parts) && $parts['count'] > 0) {
			return $this->dn;
		}

		// Servers without this operation answer false.
		$identity  = function_exists('ldap_exop_whoami') ? (string) ldap_exop_whoami($ldap_conn) : '';
		$templates = array('(userPrincipalName=<dn>)', '(|(uid=<dn>)(cn=<dn>))');

		if (strncasecmp($identity, 'dn:', 3) === 0 && strlen($identity) > 3) {
			$account = substr($identity, 3);

			return $account;
		}

		if (preg_match('/^u:([^\\\\]+)\\\\(.+)$/is', $identity, $matches)) {
			$account   = $matches[2];
			$domain_dn = $this->ResolveDomainDn($ldap_conn, $matches[1]);

			if ($domain_dn !== '') {
				return $this->ResolveAccountDn($ldap_conn, $account, $domain_dn, $reason);
			}

			// The same account name can exist in another domain, so it is not enough here.
			$templates = array('(&(userPrincipalName=<dn>)(sAMAccountName=<account>))');
		}

		foreach ($templates as $template) {
			$search  = ldap_search($ldap_conn, $this->search_base, cacti_ldap_filter($template, array('dn' => $this->dn, 'account' => $account)), array('dn'));
			$errno   = ldap_errno($ldap_conn);
			$matches = $search === false ? 0 : ldap_count_entries($ldap_conn, $search);
			$unique  = strpos($template, 'userPrincipalName') !== false;

			if ($matches === 1 && ($unique || $errno === 0)) {
				$entry = ldap_first_entry($ldap_conn, $search);
				$dn    = $entry !== false ? ldap_get_dn($ldap_conn, $entry) : false;

				if ($dn !== false) {
					return $dn;
				}

				$reason = 'the entry has no readable DN';
			} elseif ($matches > 1) {
				$reason = 'more than one directory entry matches';
			} elseif ($search === false || $errno !== 0) {
				$reason = sprintf('the search did not complete, LDAP error %d', $errno);
			}

			if ($reason !== '') {
				break;
			}
		}

		return '';
	}

	/**
	 * Find the DN of the Active Directory domain with this short name.
	 *
	 * @param resource|LDAP\Connection $ldap_conn The LDAP connection the user is bound on.
	 * @param string $domain The short (NetBIOS) domain name.
	 *
	 * @return string The DN, or '' when the directory does not name exactly one domain.
	 */
	protected function ResolveDomainDn($ldap_conn, $domain) {
		$search  = ldap_read($ldap_conn, '', '(objectClass=*)', array('configurationNamingContext'));
		$entries = $search !== false ? ldap_get_entries($ldap_conn, $search) : false;

		if (empty($entries[0]['configurationnamingcontext'][0])) {
			return '';
		}

		$filter  = cacti_ldap_filter('(&(objectClass=crossRef)(nETBIOSName=<domain>))', array('domain' => $domain));
		$search  = ldap_search($ldap_conn, 'CN=Partitions,' . $entries[0]['configurationnamingcontext'][0], $filter, array('nCName'));
		$entries = $search !== false ? ldap_get_entries($ldap_conn, $search) : false;

		if (!is_array($entries) || $entries['count'] !== 1 || empty($entries[0]['ncname'][0])) {
			return '';
		}

		return $this->GetDomainPart($entries[0]['ncname'][0]);
	}

	/**
	 * Find the entry of an account in one Active Directory domain.
	 *
	 * An account name is unique within its domain only. A search can also return
	 * entries of other domains, which are another person's and do not count.
	 *
	 * @param resource|LDAP\Connection $ldap_conn The LDAP connection the user is bound on.
	 * @param string $account The account name.
	 * @param string $domain_dn The DN of the domain, as GetDomainPart() returns it.
	 * @param string $reason Set when the entry cannot be told.
	 *
	 * @return string The DN, or '' when no entry was found or it cannot be told.
	 */
	protected function ResolveAccountDn($ldap_conn, $account, $domain_dn, &$reason) {
		$search  = ldap_search($ldap_conn, $this->search_base, cacti_ldap_filter('(sAMAccountName=<account>)', array('account' => $account)), array('dn'));
		$errno   = ldap_errno($ldap_conn);
		$entries = $search !== false ? ldap_get_entries($ldap_conn, $search) : false;
		$found   = array();

		if (is_array($entries)) {
			for ($i = 0; $i < $entries['count']; $i++) {
				if ($this->GetDomainPart($entries[$i]['dn']) === $domain_dn) {
					$found[] = $entries[$i]['dn'];
				}
			}
		}

		if (cacti_sizeof($found) === 1) {
			return $found[0];
		}

		if (cacti_sizeof($found) > 1) {
			$reason = 'more than one directory entry matches';
		} elseif ($entries === false || $errno !== 0) {
			$reason = sprintf('the search did not complete, LDAP error %d', $errno);
		}

		return '';
	}

	/**
	 * Get the domain components that end a DN, in lower case.
	 *
	 * @param string $dn The DN.
	 *
	 * @return string For example dc=example,dc=com, or '' when the DN has none.
	 */
	protected function GetDomainPart($dn) {
		$parts  = ldap_explode_dn($dn, 0);
		$domain = array();

		if (is_array($parts)) {
			unset($parts['count']);

			foreach (array_reverse($parts) as $part) {
				if (stripos($part, 'DC=') !== 0) {
					break;
				}

				array_unshift($domain, strtolower($part));
			}
		}

		return implode(',', $domain);
	}

	/**
	 * Handles the getmask. Used as part of Cacti's lib functionality.
	 *
	 * @return int The resulting integer value.
	 */
	public function GetMask() {
		if (!defined('ENT_HTML401')) {
			return ENT_COMPAT;
		} else {
			return ENT_COMPAT | ENT_HTML401;
		}
	}

	/**
	 * Handles the search. Used as part of Cacti's lib functionality.
	 *
	 * @return array An array of results.
	 */
	public function Search() {
		$output = array();

		/* Determine connection method and create LDAP Object */
		$this->SetLdapHandler();

		$connection = $this->Connect();

		if (cacti_sizeof($connection['output'])) {
			$this->RestoreCactiHandler();
			return $connection['output'];
		} elseif ($connection['ldap_conn'] === false) {
			$this->RestoreCactiHandler();
			return LdapError::GetErrorDetails(LdapError::MissingLdapObject, false, $this->host);
		}

		$ldap_conn = $connection['ldap_conn'];

		/* Decode username and escape for DN and filter contexts separately */
		$this->username       = html_entity_decode($this->username, $this->GetMask(), 'UTF-8');
		$safe_username_dn     = ldap_escape($this->username, '', LDAP_ESCAPE_DN);
		$safe_username_filter = ldap_escape($this->username, '', LDAP_ESCAPE_FILTER);
		$this->dn       = str_replace('<username>', $safe_username_dn, $this->dn);

		if ($this->mode == '0') {
			/* Just bind mode, make dn and return */
			$output = LdapError::GetErrorDetails(LdapError::Success);
			$output['dn'] = $this->dn;
			ldap_close($ldap_conn);
			$this->RestoreCactiHandler();
			return $output;
		} elseif ($this->mode == '2') {
			/* Specific */
			if (empty($this->specific_dn) || empty($this->specific_password)) {
				$output = LdapError::GetErrorDetails(LdapError::UndefinedDnOrPassword);
				$output['dn'] = $this->dn;
				Ldap::RecordError($output, 'LDAP_SEARCH');
				ldap_close($ldap_conn);
				$this->RestoreCactiHandler();
				return $output;
			}
		} elseif ($this->mode == '1'){
			/* assume anonymous */
			$this->specific_dn       = '';
			$this->specific_password = '';
		}

		$this->search_filter = str_replace('<username>', $safe_username_filter, $this->search_filter);

		/* Fix encoding on ldap specific search DN and password */
		$this->specific_password = html_entity_decode($this->specific_password, $this->GetMask(), 'UTF-8');
		$this->specific_dn       = html_entity_decode($this->specific_dn, $this->GetMask(), 'UTF-8');

		/* bind to the directory */
		if (ldap_bind($ldap_conn, $this->specific_dn, $this->specific_password)) {
			/* Search */
			$ldap_results = ldap_search($ldap_conn, $this->search_base, $this->search_filter, array('dn'));

			if ($ldap_results) {
				$ldap_entries = ldap_get_entries($ldap_conn, $ldap_results);

				if ($ldap_entries === false) {
					/* the results could not be read */
					$output = LdapError::GetErrorDetails(LdapError::SearchFailed, $ldap_conn, $this->host);
				} elseif (isset($ldap_entries['count']) && $ldap_entries['count'] == '1') {
					/* single response return user dn */
					$output = LdapError::GetErrorDetails(LdapError::Success);
					$output['dn'] = $ldap_entries['0']['dn'];
					Ldap::RecordError($output, 'LDAP_SEARCH');
				} elseif (isset($ldap_entries['count']) && $ldap_entries['count'] > 1) {
					/* more than 1 result */
					$output = LdapError::GetErrorDetails(LdapError::SearchFoundMultiUser);
				} else {
					/* the search ran and found nobody: a per-username outcome */
					$output = LdapError::GetErrorDetails(LdapError::SearchFoundNoUserDN);
				}
			} else {
				/* the search could not run: an invalid base or filter, denied access, or a server error */
				$output = LdapError::GetErrorDetails(LdapError::SearchFailed, $ldap_conn, $this->host);
			}
		} else {
			/* unable to bind */
			$ldap_error = ldap_errno($ldap_conn);
			if ($ldap_error == 0x02) {
				/* protocol error */
				$output = LdapError::GetErrorDetails(LdapError::ProtocolErrorGeneral, $ldap_conn, $this->host);
			} elseif ($ldap_error == 0x31) {
				/* invalid credentials */
				$output = LdapError::GetErrorDetails(LdapError::Failure, $ldap_conn, $this->host);
			} elseif ($ldap_error == 0x32) {
				/* insufficient access */
				$output = LdapError::GetErrorDetails(LdapError::InsufficientAccess, $ldap_conn, $this->host);
			} elseif ($ldap_error == 0x51) {
				/* unable to connect to server */
				$output = LdapError::GetErrorDetails(LdapError::ConnectionUnavailable, $ldap_conn, $this->host);
			} elseif ($ldap_error == 0x55) {
				/* timeout */
				$output = LdapError::GetErrorDetails(LdapError::ConnectionTimeout, $ldap_conn, $this->host);
			} else {
				/* general bind error */
				$output = LdapError::GetErrorDetails(LdapError::ProtocolErrorBind, $ldap_conn, $this->host);
			}
		}

		ldap_close($ldap_conn);

		if ($output['error_num'] > 0) {
			Ldap::RecordError($output, 'LDAP_SEARCH');
		}

		$this->RestoreCactiHandler();

		return $output;
	}

	/**
	 * Handles the getcn. Used as part of Cacti's lib functionality.
	 *
	 * @return array An array of results.
	 */
	public function Getcn() {
		$output = array();

		/* Determine connection method and create LDAP Object */
		$this->SetLdapHandler();

		$connection = $this->Connect();

		if (cacti_sizeof($connection['output'])) {
			$this->RestoreCactiHandler();
			return $connection['output'];
		} elseif ($connection['ldap_conn'] === false) {
			$this->RestoreCactiHandler();
			return LdapError::GetErrorDetails(LdapError::MissingLdapObject, false, $this->host);
		}

		$ldap_conn = $connection['ldap_conn'];

		/* Decode username and escape for DN and filter contexts separately */
		$this->username       = html_entity_decode($this->username, $this->GetMask(), 'UTF-8');
		$safe_username_dn     = ldap_escape($this->username, '', LDAP_ESCAPE_DN);
		$safe_username_filter = ldap_escape($this->username, '', LDAP_ESCAPE_FILTER);
		$this->dn       = str_replace('<username>', $safe_username_dn, $this->dn);

		if ($this->mode == '0') {
			/* Just bind mode, make dn and return */
			$output = LdapError::GetErrorDetails(LdapError::Success);
			$output['dn'] = $this->dn;
			ldap_close($ldap_conn);
			$this->RestoreCactiHandler();

			return $output;
		} elseif ($this->mode == '2') {
			/* Specific */
			if (empty($this->specific_dn) || empty($this->specific_password)) {
				$output = LdapError::GetErrorDetails(LdapError::UndefinedDnOrPassword);
				$output['dn'] = $this->dn;
				ldap_close($ldap_conn);
				$this->RestoreCactiHandler();

				return $output;
			}
		} elseif ($this->mode == '1'){
			/* assume anonymous */
			$this->specific_dn       = '';
			$this->specific_password = '';
		}

		$this->search_filter = str_replace('<username>', $safe_username_filter, $this->search_filter);

		/* Fix encoding on ldap specific search DN and password */
		$this->specific_password = html_entity_decode($this->specific_password, $this->GetMask(), 'UTF-8');
		$this->specific_dn       = html_entity_decode($this->specific_dn, $this->GetMask(), 'UTF-8');

		/* bind to the directory */
		if (ldap_bind($ldap_conn, $this->specific_dn, $this->specific_password)) {
			/* Search */
			$ldap_results = ldap_search($ldap_conn, $this->search_base, $this->search_filter, $this->cn);

			if ($ldap_results) {
				$ldap_entries =  ldap_get_entries($ldap_conn, $ldap_results);

				/* We find 1 entries */
				if ($ldap_entries !== false && isset($ldap_entries['count']) && $ldap_entries['count'] == 1) {
					$output = LdapError::GetErrorDetails(LdapError::Success);
					$output['cn'] = array();

					if (isset($this->cn[0]) && $this->cn[0] !== '') {
						$attr0 = strtolower($this->cn[0]);
						$output['cn'][$this->cn[0]] = isset($ldap_entries[0][$attr0][0]) ? $ldap_entries[0][$attr0][0] : '';
					}

					if (isset($this->cn[1]) && $this->cn[1] !== '') {
						$attr1 = strtolower($this->cn[1]);
						$output['cn'][$this->cn[1]] = isset($ldap_entries[0][$attr1][0]) ? $ldap_entries[0][$attr1][0] : '';
					}
				} elseif (is_array($ldap_entries) && isset($ldap_entries['count']) && $ldap_entries['count'] > 1) {
					$output = LdapError::GetErrorDetails(LdapError::SearchFoundMultiUser);
				} else {
					$output = LdapError::GetErrorDetails(LdapError::SearchFoundNoUser);
				}
			} else {
				/* no search results, user not found*/
				$output = LdapError::GetErrorDetails(LdapError::SearchFoundNoUserDN);
			}
		} else {
			/* unable to bind */
			$ldap_error = ldap_errno($ldap_conn);
			if ($ldap_error == 0x02) {
				/* protocol error */
				$output = LdapError::GetErrorDetails(LdapError::ProtocolErrorGeneral, $ldap_conn, $this->host);
			} elseif ($ldap_error == 0x31) {
				/* invalid credentials */
				$output = LdapError::GetErrorDetails(LdapError::Failure, $ldap_conn, $this->host);
			} elseif ($ldap_error == 0x32) {
				/* insufficient access */
				$output = LdapError::GetErrorDetails(LdapError::InsufficientAccess, $ldap_conn, $this->host);
			} elseif ($ldap_error == 0x51) {
				/* unable to connect to server */
				$output = LdapError::GetErrorDetails(LdapError::ConnectionUnavailable, $ldap_conn, $this->host);
			} elseif ($ldap_error == 0x55) {
				/* timeout */
				$output = LdapError::GetErrorDetails(LdapError::ConnectionTimeout, $ldap_conn, $this->host);
			} else {
				/* general bind error */
				$output = LdapError::GetErrorDetails(LdapError::ProtocolErrorBind, $ldap_conn, $this->host);
			}
		}

		ldap_close($ldap_conn);

		if ($output['error_num'] > 0) {
			Ldap::RecordError($output, 'LDAP_SEARCH_CN');
		}

		$this->RestoreCactiHandler();

		return $output;
	}

	/**
	 * Handles the isuserinldapgroup. Used as part of Cacti's lib functionality.
	 *
	 * @param object $ldapConn The ldapconn.
	 * @param string $ldapbasedn The ldapbasedn.
	 * @param string $groupDN The groupdn.
	 * @param string $ldapUser The ldapuser.
	 *
	 * @return bool True on success, false otherwise.
	 */
	public function isUserInLDAPGroup($ldapConn, $ldapbasedn, $groupDN, $ldapUser) {
		$query       = cacti_ldap_filter(
			'(&(distinguishedName=<user>)(memberOf:1.2.840.113556.1.4.1941:=<group>))',
			array('user' => $ldapUser, 'group' => $groupDN)
		);
		$ldapSearch  = ldap_search($ldapConn, $ldapbasedn, $query, array("dn"));

		if ($ldapSearch) {
			$ldapResults = ldap_get_entries($ldapConn, $ldapSearch);

			// user should only be returned once IF they're a member of the group
			return isset($ldapResults['count']) && $ldapResults['count'] == 1 ? true:false;
		} else {
			return false;
		}
	}
}

/**
 * Build the ldap_connect() URI for one Server(s) entry.
 *
 * - An entry that already holds a URI (ldap://, ldaps:// or ldapi://) is used
 *   as written, as the deprecated two-argument ldap_connect() form did, except
 *   that SSL turns an ldap:// entry into ldaps:// (keeping any port it names)
 *   so the SSL setting never connects in cleartext.
 * - A space-separated list of entries is handled entry by entry and passed on
 *   as a space-separated list of URIs, so SSL switches every ldap:// entry.
 * - A bare IPv6 address is bracketed (FILTER_VALIDATE_IP rejects one already
 *   in brackets).
 * - SSL uses ldaps:// and the SSL port; None and StartTLS use ldap:// and the
 *   LDAP port. An entry that names its own port (host:port or [IPv6]:port)
 *   keeps it, and a port setting that is not positive is left out so the
 *   library default applies.
 *
 * @param string $host       One Server(s) entry, or a space-separated list of them.
 * @param int    $port       The LDAP port.
 * @param int    $port_ssl   The LDAPS port.
 * @param int    $encryption 0 None, 1 SSL, 2 StartTLS.
 *
 * @return string The URI to pass to ldap_connect().
 */
function cacti_ldap_server_uri(string $host, int $port, int $port_ssl, int $encryption) : string {
	$entries = preg_split('/\s+/', trim($host), -1, PREG_SPLIT_NO_EMPTY);

	if (count($entries) > 1) {
		return implode(' ', array_map(static fn (string $entry) : string => cacti_ldap_server_uri($entry, $port, $port_ssl, $encryption), $entries));
	}

	$host = trim($host);

	if (strpos($host, '://') !== false) {
		if ($encryption === 1 && strncasecmp($host, 'ldap:', 5) === 0) {
			return 'ldaps' . substr($host, 4);
		}

		return $host;
	}

	$scheme = ($encryption === 1) ? 'ldaps://' : 'ldap://'; // NOSONAR plain ldap:// is the admin-selected None transport and StartTLS upgrades it
	$port   = ($encryption === 1) ? $port_ssl : $port;

	if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
		$host = '[' . $host . ']';
	} elseif (preg_match('/:[0-9]+$/', $host) === 1) {
		return $scheme . $host;
	}

	if ($port <= 0) {
		return $scheme . $host;
	}

	return $scheme . $host . ':' . $port;
}

/**
 * Build an LDAP filter string with safe variable substitution. Each placeholder in $template
 * (e.g. <username>) is replaced with the ldap_escape()'d value from $vars. This prevents LDAP
 * filter injection attacks. Used as part of Cacti's lib functionality.
 *
 * @param string $template Filter template with <key> placeholders.
 * @param array $vars Associative array of key => value pairs.
 *
 * @return string The assembled, injection-safe LDAP filter.
 */
function cacti_ldap_filter($template, $vars) {
	$map = array();

	foreach ($vars as $key => $value) {
		$map['<' . $key . '>'] = ldap_escape((string) $value, '', LDAP_ESCAPE_FILTER);
	}

	return strtr($template, $map);
}

