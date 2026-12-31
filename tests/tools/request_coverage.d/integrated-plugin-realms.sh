# dispatch: lib/plugins.php
# Removing an integrated plugin's realms first grants their holders the core realms that replaced them
run_pest_probe tests/Unit/Installer/Upgrade130AuditTest.php '^lib/plugins\.php$'
