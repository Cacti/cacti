if [[ -f tests/fixtures/Core/ScriptQueryPath.php ]]; then
	run_probe ScriptQueryPath.php script-path-win32 win32 'C:\x\ss.php & calc.exe' ''
	run_probe ScriptQueryPath.php script-path-win32-split win32 '/cacti/scripts/."."/x.php' ''
	run_probe ScriptQueryPath.php script-path-unix unix '/srv/cacti/scripts/ss.php ss' 'get total'
fi
