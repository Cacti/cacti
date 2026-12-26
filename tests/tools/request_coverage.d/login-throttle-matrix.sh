# dispatch: auth_login.php auth_resetpassword.php poller_maintenance.php lib/auth.php install/upgrades/1_3_0.php
login_throttle_files='^((auth_login|auth_resetpassword|poller_maintenance)\.php|lib/auth\.php|install/upgrades/1_3_0\.php|tests/Fixtures/(Core/LoginThrottleMatrix|LoginThrottleProbe|LoginThrottleFunctionsProbe)\.php)$'
run_php_probe tests/Fixtures/Core/LoginThrottleMatrix.php "$login_throttle_files"
