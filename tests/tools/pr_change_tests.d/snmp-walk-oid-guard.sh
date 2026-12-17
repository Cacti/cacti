if [[ -f tests/Fixtures/Core/SnmpWalkOidGuard.php ]]; then
	run_probe SnmpWalkOidGuard.php snmp-walk-oid-guard > /dev/null
fi
